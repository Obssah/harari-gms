<?php

use App\Database\OwnerMigration;

/*
| Identified filing and "My grievances", part d of the citizen accounts
| (issue #378; domain-model.md §4.1 identity modes; screen A25;
| data-model.md §5.3; Q148).
|
| - citizen.register_identified_case(session hash, submission, receipt
|   lookup, PIN hash), for gms_citizen: T1 for the account of a live
|   sign-in, on the web or app channel. The case is `identified` and its
|   filer_ref points at the account. It still gets a receipt and PIN, so
|   the filer can open it without signing in.
| - intake.create_case takes an identified filing only with an existing
|   account; citizen.register_case and intake.register_assisted_case still
|   refuse one (0A000), so no site names an account it has not signed in.
| - Account proofs: identity.make_account_proof makes "a." proofs, an HMAC
|   of (account, case, expiry) under the same rotating secret as the "r."
|   receipt proofs. identity.check_proof takes both; an account proof
|   opens a case only while the case is identified and points at that
|   account. Every citizen.* case function takes either.
| - citizen.account_cases(session hash): the account's cases, newest first,
|   each with a 15-minute account proof (A25).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "CREATE INDEX cases_identified_filer_idx ON cases.cases (filer_ref) WHERE identity_mode = 'identified'",

            <<<'SQL'
            CREATE FUNCTION identity.make_account_proof(p_account_id uuid, p_case_id uuid, p_expires_at timestamptz) RETURNS text
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT format('a.%s.%s.%s.%s.%s', s.id, p_account_id, p_case_id, extract(epoch FROM p_expires_at)::bigint,
                encode(identity.hmac_sha256(s.secret, convert_to(
                  format('a|%s|%s|%s', p_account_id, p_case_id, extract(epoch FROM p_expires_at)::bigint), 'UTF8')), 'hex'))
              FROM identity.proof_secrets s
              ORDER BY s.id DESC
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.make_account_proof(uuid, uuid, timestamptz) FROM PUBLIC',

            // The receipt or the account a proof was made for, if the proof is
            // genuine, unexpired, for this case, and its holder still opens it.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.check_proof(p_proof text, p_case_id uuid) RETURNS uuid
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              parts text[];
              secret bytea;
              holder uuid;
              expires bigint;
              expected text;
            BEGIN
              IF p_proof IS NULL OR p_proof !~ '^[ra]\.[0-9]{1,5}\.[0-9a-f-]{36}\.[0-9a-f-]{36}\.[0-9]{1,12}\.[0-9a-f]{64}$' THEN
                RETURN NULL;
              END IF;
              parts := string_to_array(p_proof, '.');
              holder := parts[3]::uuid;
              expires := parts[5]::bigint;

              IF parts[4]::uuid IS DISTINCT FROM p_case_id OR expires < extract(epoch FROM clock_timestamp()) THEN
                RETURN NULL;
              END IF;

              SELECT s.secret INTO secret FROM identity.proof_secrets s WHERE s.id = parts[2]::smallint;
              IF secret IS NULL THEN
                RETURN NULL;
              END IF;

              expected := encode(identity.hmac_sha256(secret, convert_to(
                format('%s|%s|%s|%s', parts[1], holder, p_case_id, expires), 'UTF8')), 'hex');
              IF expected <> parts[6] THEN
                RETURN NULL;
              END IF;

              IF parts[1] = 'r' THEN
                IF NOT EXISTS (SELECT 1 FROM identity.receipt_cases rc WHERE rc.receipt_id = holder AND rc.case_id = p_case_id) THEN
                  RETURN NULL;
                END IF;
              ELSIF NOT EXISTS (SELECT 1 FROM cases.cases c
                                WHERE c.id = p_case_id AND c.identity_mode = 'identified' AND c.filer_ref = holder) THEN
                RETURN NULL;
              END IF;

              RETURN holder;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION intake.create_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
                p_channels text[], p_actor_kind text, p_actor_ref uuid, p_actor_role text, p_source_ip inet)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, receipt_id uuid)
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s jsonb := p_submission;
              moment timestamptz := clock_timestamp();
              new_case uuid;
              new_reference text;
              tag text := cases.new_notice_tag();
              receipt uuid;
              answer jsonb;
              incident date;
              mode text := s->>'identity_mode';
              filer uuid;
              contact jsonb;
            BEGIN
              IF jsonb_typeof(s) IS DISTINCT FROM 'object' THEN
                RAISE EXCEPTION 'the submission must be an object' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF mode = 'identified' THEN
                -- Only citizen.register_identified_case files these, for the
                -- account of a live sign-in (#378). The case points at it.
                IF jsonb_typeof(p_vault) IS DISTINCT FROM 'object'
                   OR NOT EXISTS (SELECT 1 FROM identity.citizen_accounts a WHERE a.id::text = p_vault->>'account_id') THEN
                  RAISE EXCEPTION 'an identified filing needs a signed-in account' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                filer := (p_vault->>'account_id')::uuid;
              ELSIF mode = 'anonymous' THEN
                IF p_vault IS NOT NULL THEN
                  RAISE EXCEPTION 'an anonymous filing has no vault entry' USING ERRCODE = 'invalid_parameter_value';
                END IF;
              ELSIF mode = 'confidential' THEN
                -- The name (and the represented person) under vault-kek;
                -- the contact, if any, under contact-kek (data-model.md §3.2).
                IF jsonb_typeof(p_vault) IS DISTINCT FROM 'object'
                   OR coalesce(p_vault->>'name_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                   OR coalesce(p_vault->>'wrapped_dek', '') = '' THEN
                  RAISE EXCEPTION 'a confidential filing needs the sealed name' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF coalesce(s->>'filed_by', 'self') = 'representative' AND p_vault->'represented_person_enc' IS NULL THEN
                  RAISE EXCEPTION 'a representative names the person they file for' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                contact := p_vault->'contact';
                IF contact IS NOT NULL AND (jsonb_typeof(contact) <> 'object'
                   OR coalesce(contact->>'channel', '') NOT IN ('sms', 'email')
                   OR coalesce(contact->>'contact_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                   OR coalesce(contact->>'wrapped_dek', '') = '') THEN
                  RAISE EXCEPTION 'the sealed contact is malformed' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                -- Random (v4), not time-ordered: the pointer reveals nothing.
                filer := gen_random_uuid();
              ELSE
                RAISE EXCEPTION 'unknown identity mode' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- The citizen site files on its own channels; assisted and
              -- paper intake go through the staff site (C14).
              IF s->>'channel' IS NULL OR NOT (s->>'channel' = ANY (p_channels)) THEN
                RAISE EXCEPTION 'not a channel of this site' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF coalesce(s->>'description', '') = '' OR s->>'description_language' IS NULL THEN
                RAISE EXCEPTION 'a description and its language are needed' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              incident := (s->>'incident_date')::date;
              IF incident > (moment AT TIME ZONE 'Africa/Addis_Ababa')::date THEN
                RAISE EXCEPTION 'the incident date is in the future' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF s->'map_point' IS NOT NULL AND mode = 'identified' THEN
                RAISE EXCEPTION 'a map point is not taken yet' USING ERRCODE = 'feature_not_supported';
              END IF;
              IF s->'map_point' IS NOT NULL THEN
                RAISE EXCEPTION 'only an identified filing has a map point' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              new_reference := cases.next_reference(moment);

              INSERT INTO cases.cases (
                reference, notice_tag, channel, filed_by, identity_mode, filer_ref, locale, category_id,
                questionnaire_version_id, description, description_language, incident_date,
                woreda_id, kebele_id, is_urgent, created_at, updated_at)
              VALUES (
                new_reference, tag, s->>'channel', coalesce(s->>'filed_by', 'self'), mode, filer, s->>'locale',
                (s->>'category_id')::uuid, (s->>'questionnaire_version_id')::uuid,
                s->>'description', s->>'description_language', incident,
                (s->>'woreda_id')::uuid, (s->>'kebele_id')::uuid, coalesce((s->>'is_urgent')::boolean, false),
                moment, moment)
              RETURNING id INTO new_case;

              IF mode = 'confidential' THEN
                INSERT INTO identity.vault_entries (id, case_id, name_enc, represented_person_enc, key_id, wrapped_dek)
                VALUES (filer, new_case, p_vault->>'name_enc', p_vault->>'represented_person_enc', 'vault-kek', p_vault->>'wrapped_dek');
                IF contact IS NOT NULL THEN
                  INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek)
                  VALUES (new_case, contact->>'channel', contact->>'contact_enc', 'contact-kek', contact->>'wrapped_dek');
                END IF;
              END IF;

              IF s->'answers' IS NOT NULL THEN
                IF jsonb_typeof(s->'answers') <> 'array' THEN
                  RAISE EXCEPTION 'answers must be a list' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                FOR answer IN SELECT * FROM jsonb_array_elements(s->'answers') LOOP
                  INSERT INTO cases.case_answers (case_id, question_key, value, language)
                  VALUES (new_case, answer->>'key', answer->'value', answer->>'language');
                END LOOP;
              END IF;

              INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (p_lookup_hash, p_pin_hash)
              RETURNING id INTO receipt;
              INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (receipt, new_case);

              PERFORM audit.append(p_actor_kind, p_actor_ref, p_actor_role, 'case.state_changed', new_case,
                'cases.cases:' || new_case::text,
                jsonb_build_object('transition', 't1', 'action', 'register_case', 'to', 'registered',
                  'channel', s->>'channel', 'identity_mode', mode, 'filed_by', coalesce(s->>'filed_by', 'self')),
                p_source_ip);

              RETURN QUERY SELECT new_case, new_reference, tag, receipt;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb DEFAULT NULL)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
              made record;
            BEGIN
              -- An identified filing names its account only through a live sign-in (#378).
              IF p_submission->>'identity_mode' = 'identified' THEN
                RAISE EXCEPTION 'identified filing needs a signed-in account' USING ERRCODE = 'feature_not_supported';
              END IF;
              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['web', 'app', 'sms', 'telegram'], 'citizen', NULL, NULL, NULL);
              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag,
                identity.make_proof(made.receipt_id, made.case_id, expiry), expiry;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE OR REPLACE FUNCTION intake.register_assisted_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
                p_office_id uuid, p_free_notice_given boolean, p_source_ip inet)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              clerk_role text := sla.staff_acts_as(ARRAY['intake_clerk']);
              made record;
            BEGIN
              IF staff IS NULL OR clerk_role IS NULL THEN
                RAISE EXCEPTION 'only an intake clerk files at a desk' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_office_id IS NULL OR NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office_id) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = staff AND (s.office_id IS NULL OR s.office_id = p_office_id)) THEN
                RAISE EXCEPTION 'this desk is outside your scope' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_free_notice_given IS NOT TRUE THEN
                RAISE EXCEPTION 'the citizen is first told that the service is free' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- A desk files for no account (#378).
              IF p_submission->>'identity_mode' = 'identified' THEN
                RAISE EXCEPTION 'identified filing comes with citizen accounts' USING ERRCODE = 'feature_not_supported';
              END IF;
              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['assisted', 'paper'], 'staff', staff, clerk_role, p_source_ip);
              INSERT INTO intake.assisted_intakes (case_id, clerk_id, clerk_role, office_id, free_notice_given)
              VALUES (made.case_id, staff, clerk_role, p_office_id, p_free_notice_given);

              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION citizen.register_identified_case(p_session_hash text, p_submission jsonb, p_lookup_hash text, p_pin_hash text)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s identity.citizen_sign_ins;
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
              made record;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RAISE EXCEPTION 'sign in first' USING ERRCODE = 'invalid_authorization_specification';
              END IF;
              IF p_submission->>'identity_mode' IS DISTINCT FROM 'identified' THEN
                RAISE EXCEPTION 'a signed-in filing is identified' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash,
                jsonb_build_object('account_id', s.account_id), ARRAY['web', 'app'], 'citizen', NULL, NULL, NULL);
              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag,
                identity.make_account_proof(s.account_id, made.case_id, expiry), expiry;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.register_identified_case(text, jsonb, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.register_identified_case(text, jsonb, text, text) TO gms_citizen',

            // A25: the signed-in account's cases, newest first, each with a proof.
            <<<'SQL'
            CREATE FUNCTION citizen.account_cases(p_session_hash text)
            RETURNS TABLE (case_id uuid, reference text, public_stage text, filed_at timestamptz, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              s identity.citizen_sign_ins;
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN;
              END IF;
              RETURN QUERY
                SELECT c.id, c.reference, cases.public_stage(c.state), c.created_at,
                       identity.make_account_proof(s.account_id, c.id, expiry), expiry
                FROM cases.cases c
                WHERE c.identity_mode = 'identified' AND c.filer_ref = s.account_id
                ORDER BY c.created_at DESC, c.id DESC;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.account_cases(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.account_cases(text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.account_cases(text)',
            'DROP FUNCTION citizen.register_identified_case(text, jsonb, text, text)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION intake.register_assisted_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
                p_office_id uuid, p_free_notice_given boolean, p_source_ip inet)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              clerk_role text := sla.staff_acts_as(ARRAY['intake_clerk']);
              made record;
            BEGIN
              IF staff IS NULL OR clerk_role IS NULL THEN
                RAISE EXCEPTION 'only an intake clerk files at a desk' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_office_id IS NULL OR NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office_id) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = staff AND (s.office_id IS NULL OR s.office_id = p_office_id)) THEN
                RAISE EXCEPTION 'this desk is outside your scope' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_free_notice_given IS NOT TRUE THEN
                RAISE EXCEPTION 'the citizen is first told that the service is free' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['assisted', 'paper'], 'staff', staff, clerk_role, p_source_ip);
              INSERT INTO intake.assisted_intakes (case_id, clerk_id, clerk_role, office_id, free_notice_given)
              VALUES (made.case_id, staff, clerk_role, p_office_id, p_free_notice_given);

              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb DEFAULT NULL)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
              made record;
            BEGIN
              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['web', 'app', 'sms', 'telegram'], 'citizen', NULL, NULL, NULL);
              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag,
                identity.make_proof(made.receipt_id, made.case_id, expiry), expiry;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION intake.create_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
                p_channels text[], p_actor_kind text, p_actor_ref uuid, p_actor_role text, p_source_ip inet)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, receipt_id uuid)
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s jsonb := p_submission;
              moment timestamptz := clock_timestamp();
              new_case uuid;
              new_reference text;
              tag text := cases.new_notice_tag();
              receipt uuid;
              answer jsonb;
              incident date;
              mode text := s->>'identity_mode';
              filer uuid;
              contact jsonb;
            BEGIN
              IF jsonb_typeof(s) IS DISTINCT FROM 'object' THEN
                RAISE EXCEPTION 'the submission must be an object' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF mode = 'identified' THEN
                RAISE EXCEPTION 'identified filing comes with citizen accounts' USING ERRCODE = 'feature_not_supported';
              ELSIF mode = 'anonymous' THEN
                IF p_vault IS NOT NULL THEN
                  RAISE EXCEPTION 'an anonymous filing has no vault entry' USING ERRCODE = 'invalid_parameter_value';
                END IF;
              ELSIF mode = 'confidential' THEN
                -- The name (and the represented person) under vault-kek;
                -- the contact, if any, under contact-kek (data-model.md §3.2).
                IF jsonb_typeof(p_vault) IS DISTINCT FROM 'object'
                   OR coalesce(p_vault->>'name_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                   OR coalesce(p_vault->>'wrapped_dek', '') = '' THEN
                  RAISE EXCEPTION 'a confidential filing needs the sealed name' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                IF coalesce(s->>'filed_by', 'self') = 'representative' AND p_vault->'represented_person_enc' IS NULL THEN
                  RAISE EXCEPTION 'a representative names the person they file for' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                contact := p_vault->'contact';
                IF contact IS NOT NULL AND (jsonb_typeof(contact) <> 'object'
                   OR coalesce(contact->>'channel', '') NOT IN ('sms', 'email')
                   OR coalesce(contact->>'contact_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                   OR coalesce(contact->>'wrapped_dek', '') = '') THEN
                  RAISE EXCEPTION 'the sealed contact is malformed' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                -- Random (v4), not time-ordered: the pointer reveals nothing.
                filer := gen_random_uuid();
              ELSE
                RAISE EXCEPTION 'unknown identity mode' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- The citizen site files on its own channels; assisted and
              -- paper intake go through the staff site (C14).
              IF s->>'channel' IS NULL OR NOT (s->>'channel' = ANY (p_channels)) THEN
                RAISE EXCEPTION 'not a channel of this site' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF coalesce(s->>'description', '') = '' OR s->>'description_language' IS NULL THEN
                RAISE EXCEPTION 'a description and its language are needed' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              incident := (s->>'incident_date')::date;
              IF incident > (moment AT TIME ZONE 'Africa/Addis_Ababa')::date THEN
                RAISE EXCEPTION 'the incident date is in the future' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF s->'map_point' IS NOT NULL THEN
                RAISE EXCEPTION 'only an identified filing has a map point' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              new_reference := cases.next_reference(moment);

              INSERT INTO cases.cases (
                reference, notice_tag, channel, filed_by, identity_mode, filer_ref, locale, category_id,
                questionnaire_version_id, description, description_language, incident_date,
                woreda_id, kebele_id, is_urgent, created_at, updated_at)
              VALUES (
                new_reference, tag, s->>'channel', coalesce(s->>'filed_by', 'self'), mode, filer, s->>'locale',
                (s->>'category_id')::uuid, (s->>'questionnaire_version_id')::uuid,
                s->>'description', s->>'description_language', incident,
                (s->>'woreda_id')::uuid, (s->>'kebele_id')::uuid, coalesce((s->>'is_urgent')::boolean, false),
                moment, moment)
              RETURNING id INTO new_case;

              IF mode = 'confidential' THEN
                INSERT INTO identity.vault_entries (id, case_id, name_enc, represented_person_enc, key_id, wrapped_dek)
                VALUES (filer, new_case, p_vault->>'name_enc', p_vault->>'represented_person_enc', 'vault-kek', p_vault->>'wrapped_dek');
                IF contact IS NOT NULL THEN
                  INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek)
                  VALUES (new_case, contact->>'channel', contact->>'contact_enc', 'contact-kek', contact->>'wrapped_dek');
                END IF;
              END IF;

              IF s->'answers' IS NOT NULL THEN
                IF jsonb_typeof(s->'answers') <> 'array' THEN
                  RAISE EXCEPTION 'answers must be a list' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                FOR answer IN SELECT * FROM jsonb_array_elements(s->'answers') LOOP
                  INSERT INTO cases.case_answers (case_id, question_key, value, language)
                  VALUES (new_case, answer->>'key', answer->'value', answer->>'language');
                END LOOP;
              END IF;

              INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (p_lookup_hash, p_pin_hash)
              RETURNING id INTO receipt;
              INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (receipt, new_case);

              PERFORM audit.append(p_actor_kind, p_actor_ref, p_actor_role, 'case.state_changed', new_case,
                'cases.cases:' || new_case::text,
                jsonb_build_object('transition', 't1', 'action', 'register_case', 'to', 'registered',
                  'channel', s->>'channel', 'identity_mode', mode, 'filed_by', coalesce(s->>'filed_by', 'self')),
                p_source_ip);

              RETURN QUERY SELECT new_case, new_reference, tag, receipt;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.check_proof(p_proof text, p_case_id uuid) RETURNS uuid
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              parts text[];
              secret bytea;
              receipt uuid;
              expires bigint;
              expected text;
            BEGIN
              IF p_proof IS NULL OR p_proof !~ '^r\.[0-9]{1,5}\.[0-9a-f-]{36}\.[0-9a-f-]{36}\.[0-9]{1,12}\.[0-9a-f]{64}$' THEN
                RETURN NULL;
              END IF;
              parts := string_to_array(p_proof, '.');
              receipt := parts[3]::uuid;
              expires := parts[5]::bigint;

              IF parts[4]::uuid IS DISTINCT FROM p_case_id OR expires < extract(epoch FROM clock_timestamp()) THEN
                RETURN NULL;
              END IF;

              SELECT s.secret INTO secret FROM identity.proof_secrets s WHERE s.id = parts[2]::smallint;
              IF secret IS NULL THEN
                RETURN NULL;
              END IF;

              expected := encode(identity.hmac_sha256(secret, convert_to(
                format('r|%s|%s|%s', receipt, p_case_id, expires), 'UTF8')), 'hex');
              IF expected <> parts[6] THEN
                RETURN NULL;
              END IF;

              IF NOT EXISTS (SELECT 1 FROM identity.receipt_cases rc WHERE rc.receipt_id = receipt AND rc.case_id = p_case_id) THEN
                RETURN NULL;
              END IF;

              RETURN receipt;
            END
            $$
            SQL,
            'DROP FUNCTION identity.make_account_proof(uuid, uuid, timestamptz)',
            'DROP INDEX cases.cases_identified_filer_idx',
        ]);
    }
};
