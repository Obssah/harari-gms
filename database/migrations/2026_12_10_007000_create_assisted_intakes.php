<?php

use App\Database\OwnerMigration;

/*
| Assisted and walk-in filing at a desk (issue #230; staff-console-map.md
| C14; domain-model.md §6 M1 AssistedIntake; threat-model.md TM-5.7;
| FM-003; Q83). Module M1, Lane 1.
|
| - Schema intake, for gms_staff, with intake.assisted_intakes: who filed
|   the case for the citizen (an intake clerk), at which office's desk,
|   and that the citizen was told the service is free. One per case;
|   never changed or deleted.
| - intake.create_case(...): the body of T1, moved out of
|   citizen.register_case unchanged except that the channels allowed and
|   the actor of the audit event are arguments. For the owner's functions
|   only.
| - citizen.register_case(...) now calls it with the citizen channels
|   (web, app, sms, telegram) and a citizen actor, as before.
| - intake.register_assisted_case(submission, lookup, pin, vault, office,
|   free notice, ip), for gms_staff: an intake clerk in force, whose
|   scope covers the office, after telling the citizen the service is
|   free, files on the assisted or paper channel. The T1 audit event
|   names the clerk. Like the citizen site, it returns no receipt: the
|   receipt is made, and shown to the citizen only, by the site
|   (RegisterAssistedCase), and the database keeps its HMAC.
| - Staff read the record of a desk filing through RLS when they see the
|   case.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE SCHEMA intake AUTHORIZATION gms_owner',
            'REVOKE ALL ON SCHEMA intake FROM PUBLIC',
            'GRANT USAGE ON SCHEMA intake TO gms_staff',

            <<<'SQL'
            CREATE TABLE intake.assisted_intakes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL UNIQUE REFERENCES cases.cases (id),
                clerk_id uuid NOT NULL REFERENCES access.staff_users (id),
                clerk_role text NOT NULL,
                office_id uuid NOT NULL REFERENCES directory.offices (id),
                free_notice_given boolean NOT NULL CHECK (free_notice_given),
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE intake.assisted_intakes IS 'Who filed a case for the citizen at a desk, where, and that the citizen was told the service is free (C14; FM-003; Q83). Never changed or deleted.'",
            'CREATE INDEX assisted_intakes_clerk_idx ON intake.assisted_intakes (clerk_id)',

            <<<'SQL'
            CREATE FUNCTION intake.guard_assisted_intake() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'a desk filing record is never changed or deleted' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER guard_assisted_intake BEFORE UPDATE OR DELETE ON intake.assisted_intakes FOR EACH ROW EXECUTE FUNCTION intake.guard_assisted_intake()',

            <<<'SQL'
            CREATE FUNCTION intake.create_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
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
            "COMMENT ON FUNCTION intake.create_case(jsonb, text, text, jsonb, text[], text, uuid, text, inet) IS 'T1 in one transaction: the case, its vault entry, answers, receipt and audit event (#66, #74). For the owner''s functions only (Q83).'",
            'REVOKE EXECUTE ON FUNCTION intake.create_case(jsonb, text, text, jsonb, text[], text, uuid, text, inet) FROM PUBLIC',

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
            CREATE FUNCTION intake.register_assisted_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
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
            "COMMENT ON FUNCTION intake.register_assisted_case(jsonb, text, text, jsonb, uuid, boolean, inet) IS 'T1 at a desk, by an intake clerk whose scope covers the office, on the assisted or paper channel, after the free-of-charge notice (C14; FM-003; Q83).'",
            'REVOKE EXECUTE ON FUNCTION intake.register_assisted_case(jsonb, text, text, jsonb, uuid, boolean, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.register_assisted_case(jsonb, text, text, jsonb, uuid, boolean, inet) TO gms_staff',

            'ALTER TABLE intake.assisted_intakes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE intake.assisted_intakes FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY case_visible ON intake.assisted_intakes FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = assisted_intakes.case_id))
            SQL,
            'GRANT SELECT ON intake.assisted_intakes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION intake.register_assisted_case(jsonb, text, text, jsonb, uuid, boolean, inet)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb DEFAULT NULL)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s jsonb := p_submission;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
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
              IF s->>'channel' NOT IN ('web', 'app', 'sms', 'telegram') OR s->>'channel' IS NULL THEN
                RAISE EXCEPTION 'not a citizen channel' USING ERRCODE = 'invalid_parameter_value';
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

              PERFORM audit.append('citizen', NULL, NULL, 'case.state_changed', new_case,
                'cases.cases:' || new_case::text,
                jsonb_build_object('transition', 't1', 'action', 'register_case', 'to', 'registered',
                  'channel', s->>'channel', 'identity_mode', mode, 'filed_by', coalesce(s->>'filed_by', 'self')),
                NULL);

              RETURN QUERY SELECT new_case, new_reference, tag, identity.make_proof(receipt, new_case, expiry), expiry;
            END
            $$
            SQL,
            'DROP TABLE intake.assisted_intakes',
            'DROP FUNCTION intake.guard_assisted_intake()',
            'DROP FUNCTION intake.create_case(jsonb, text, text, jsonb, text[], text, uuid, text, inet)',
            'DROP SCHEMA intake',
        ]);
    }
};
