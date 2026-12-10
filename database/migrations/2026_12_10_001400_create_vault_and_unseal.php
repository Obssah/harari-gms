<?php

use App\Database\OwnerMigration;

/*
| Confidential filing and break-glass unseal (domain-model.md §4.2;
| data-model.md §3.2, §5.4; threat-model.md §6.4; issue #74).
|
| - identity.vault_entries holds a confidential filer's name (and the
|   represented person, for a representative) under vault-kek, and
|   identity.vault_contacts their contact under contact-kek. The values
|   are sealed in the application: the citizen site may wrap with these
|   keys but never unwrap. The case holds only filer_ref. Nobody reads the
|   vault tables directly.
| - citizen.register_case now takes the sealed values for a confidential
|   filing (its fourth argument). Identified filing still waits for
|   citizen accounts.
| - An unseal is a request with a reason code, free text and a legal basis
|   (LQ-12, ⚠ needs legal confirmation), decided by a supervisor and the
|   DPO, neither of them the requester, each spending a step-up grant
|   (ADR-0023). identity.unseal_read then returns the sealed name once, to
|   the requester only, within 24 hours of the second approval. Every step
|   writes an audit event. The unseal does not change the case's state.
| - The contact is not returned by an unseal (Q46): it is read only to
|   send notices, through identity.notification_contact, which comes with
|   the outbox (Lane 2).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.vault_entries (
                id uuid PRIMARY KEY,
                case_id uuid NOT NULL UNIQUE REFERENCES cases.cases (id),
                name_enc text NOT NULL CHECK (name_enc ~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'),
                represented_person_enc text CHECK (represented_person_enc ~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'),
                key_id text NOT NULL CHECK (key_id = 'vault-kek'),
                wrapped_dek text NOT NULL CHECK (wrapped_dek <> ''),
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            <<<'SQL'
            CREATE TABLE identity.vault_contacts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                channel text NOT NULL CHECK (channel IN ('sms', 'email')),
                contact_enc text NOT NULL CHECK (contact_enc ~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'),
                key_id text NOT NULL CHECK (key_id = 'contact-kek'),
                wrapped_dek text NOT NULL CHECK (wrapped_dek <> ''),
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (case_id, channel)
            )
            SQL,
            'ALTER TABLE identity.vault_entries ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.vault_entries FORCE ROW LEVEL SECURITY',
            'ALTER TABLE identity.vault_contacts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.vault_contacts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE TABLE identity.unseal_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                reason_code text NOT NULL CHECK (reason_code ~ '^[a-z][a-z0-9_]*$'),
                reason text NOT NULL CHECK (char_length(reason) BETWEEN 10 AND 2000),
                legal_basis text NOT NULL CHECK (char_length(legal_basis) BETWEEN 3 AND 500),
                status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'used', 'expired')),
                approved_at timestamptz,
                used_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT unseal_approved_at CHECK ((status IN ('approved', 'used', 'expired')) = (approved_at IS NOT NULL)),
                CONSTRAINT unseal_used_at CHECK ((status = 'used') = (used_at IS NOT NULL))
            )
            SQL,
            "CREATE UNIQUE INDEX unseal_requests_one_open_per_case ON identity.unseal_requests (case_id) WHERE status IN ('pending', 'approved')",
            <<<'SQL'
            CREATE TABLE identity.unseal_approvals (
                request_id uuid NOT NULL REFERENCES identity.unseal_requests (id),
                role text NOT NULL CHECK (role IN ('supervisor', 'dpo')),
                approver_staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                decision text NOT NULL CHECK (decision IN ('approved', 'rejected')),
                step_up_grant_id uuid NOT NULL REFERENCES access.step_up_grants (id),
                decided_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (request_id, role),
                UNIQUE (request_id, approver_staff_id)
            )
            SQL,
            'ALTER TABLE identity.unseal_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.unseal_requests FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON identity.unseal_requests FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = unseal_requests.case_id))
            SQL,
            'ALTER TABLE identity.unseal_approvals ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.unseal_approvals FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON identity.unseal_approvals FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM identity.unseal_requests r WHERE r.id = unseal_approvals.request_id))
            SQL,
            'GRANT SELECT ON identity.unseal_requests, identity.unseal_approvals TO gms_staff',

            "CREATE FUNCTION identity.unseal_window() RETURNS interval LANGUAGE sql IMMUTABLE AS \$\$ SELECT interval '24 hours' \$\$",
            "COMMENT ON FUNCTION identity.unseal_window() IS 'threat-model.md §6.4: an approved request expires 24 hours after the second approval.'",

            'DROP FUNCTION citizen.register_case(jsonb, text, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb DEFAULT NULL)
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
            "COMMENT ON FUNCTION citizen.register_case(jsonb, text, text, jsonb) IS 'T1 from the citizen site (data-model.md §5.3): anonymous or confidential (#74). Identified filing comes with citizen accounts.'",
            'GRANT EXECUTE ON FUNCTION citizen.register_case(jsonb, text, text, jsonb) TO gms_citizen',
            <<<'SQL'
            CREATE FUNCTION identity.request_unseal(p_case_id uuid, p_reason_code text, p_reason text, p_legal_basis text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              request uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'confidential' THEN
                RAISE EXCEPTION 'only a confidential filer can be unsealed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
              VALUES (c.id, staff, p_reason_code, p_reason, p_legal_basis)
              RETURNING id INTO request;

              PERFORM audit.append('staff', staff, NULL, 'identity.unseal_requested', c.id, 'identity.unseal_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION identity.request_unseal(uuid, text, text, text, inet) TO gms_staff',

            // A supervisor or the DPO decides, with a step-up grant for the
            // case. Returns the request's new status.
            <<<'SQL'
            CREATE FUNCTION identity.decide_unseal(p_request_id uuid, p_role text, p_approve boolean, p_source_ip inet)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              r identity.unseal_requests;
              c cases.cases;
              grant_id uuid;
              new_status text;
            BEGIN
              SELECT * INTO r FROM identity.unseal_requests WHERE id = p_request_id FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = r.case_id;
              IF r.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such unseal request' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_role IS NULL OR p_role NOT IN ('supervisor', 'dpo') THEN
                RAISE EXCEPTION 'a supervisor or the DPO decides an unseal' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF r.status <> 'pending' THEN
                RAISE EXCEPTION 'this request is %', r.status USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF staff = r.requested_by THEN
                RAISE EXCEPTION 'the requester cannot decide their own request' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF EXISTS (SELECT 1 FROM identity.unseal_approvals WHERE request_id = r.id AND approver_staff_id = staff) THEN
                RAISE EXCEPTION 'one person decides once' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NOT EXISTS (
                SELECT 1 FROM access.role_assignments a
                WHERE a.staff_user_id = staff AND a.role = p_role
                  AND now() <@ tstzrange(a.valid_from, a.valid_to)) THEN
                RAISE EXCEPTION 'role % is not held', p_role USING ERRCODE = 'insufficient_privilege';
              END IF;

              grant_id := access.use_step_up('identity.unseal', c.id);

              INSERT INTO identity.unseal_approvals (request_id, role, approver_staff_id, decision, step_up_grant_id)
              VALUES (r.id, p_role, staff, CASE WHEN p_approve THEN 'approved' ELSE 'rejected' END, grant_id);

              IF NOT p_approve THEN
                new_status := 'rejected';
              ELSIF (SELECT count(*) FROM identity.unseal_approvals WHERE request_id = r.id AND decision = 'approved') = 2 THEN
                new_status := 'approved';
              ELSE
                new_status := 'pending';
              END IF;

              UPDATE identity.unseal_requests
              SET status = new_status,
                  approved_at = CASE WHEN new_status = 'approved' THEN clock_timestamp() END
              WHERE id = r.id;

              PERFORM audit.append('staff', staff, p_role, 'identity.unseal_decided', c.id, 'identity.unseal_requests:' || r.id::text,
                jsonb_build_object('decision', CASE WHEN p_approve THEN 'approved' ELSE 'rejected' END, 'status', new_status,
                  'step_up_grant_id', grant_id::text), p_source_ip);

              RETURN new_status;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION identity.decide_unseal(uuid, text, boolean, inet) TO gms_staff',

            // The only function that returns vault material (data-model.md
            // §5.4): once, to the requester, within the window.
            <<<'SQL'
            CREATE FUNCTION identity.unseal_read(p_request_id uuid, p_source_ip inet)
            RETURNS TABLE (name_enc text, represented_person_enc text, wrapped_dek text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              r identity.unseal_requests;
              c cases.cases;
              v identity.vault_entries;
            BEGIN
              SELECT * INTO r FROM identity.unseal_requests WHERE id = p_request_id FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = r.case_id;
              IF r.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such unseal request' USING ERRCODE = 'no_data_found';
              END IF;
              IF staff <> r.requested_by THEN
                RAISE EXCEPTION 'only the requester reads an unseal' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF r.status <> 'approved' THEN
                RAISE EXCEPTION 'this request is %', r.status USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF r.approved_at + identity.unseal_window() < clock_timestamp() THEN
                RAISE EXCEPTION 'this approval has expired' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              -- Checked again here, whatever the status says.
              IF (SELECT count(DISTINCT a.role) FROM identity.unseal_approvals a
                  WHERE a.request_id = r.id AND a.decision = 'approved' AND a.approver_staff_id <> r.requested_by) <> 2 THEN
                RAISE EXCEPTION 'two approvals are needed' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO v FROM identity.vault_entries WHERE case_id = c.id;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no vault entry for this case' USING ERRCODE = 'no_data_found';
              END IF;

              UPDATE identity.unseal_requests SET status = 'used', used_at = clock_timestamp() WHERE id = r.id;

              PERFORM audit.append('staff', staff, NULL, 'identity.unsealed', c.id, 'identity.unseal_requests:' || r.id::text,
                '{}'::jsonb, p_source_ip);

              RETURN QUERY SELECT v.name_enc, v.represented_person_enc, v.wrapped_dek;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION identity.unseal_read(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION identity.unseal_read(uuid, inet)',
            'DROP FUNCTION identity.decide_unseal(uuid, text, boolean, inet)',
            'DROP FUNCTION identity.request_unseal(uuid, text, text, text, inet)',
            'DROP FUNCTION citizen.register_case(jsonb, text, text, jsonb)',
            <<<'SQL'
            CREATE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text)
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
            BEGIN
              IF jsonb_typeof(s) IS DISTINCT FROM 'object' THEN
                RAISE EXCEPTION 'the submission must be an object' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF s->>'identity_mode' IN ('confidential', 'identified') THEN
                RAISE EXCEPTION '% filing comes with its own module', s->>'identity_mode' USING ERRCODE = 'feature_not_supported';
              ELSIF s->>'identity_mode' IS DISTINCT FROM 'anonymous' THEN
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
                RAISE EXCEPTION 'an anonymous filing has no map point' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              new_reference := cases.next_reference(moment);

              INSERT INTO cases.cases (
                reference, notice_tag, channel, filed_by, identity_mode, locale, category_id,
                questionnaire_version_id, description, description_language, incident_date,
                woreda_id, kebele_id, is_urgent, created_at, updated_at)
              VALUES (
                new_reference, tag, s->>'channel', coalesce(s->>'filed_by', 'self'), 'anonymous', s->>'locale',
                (s->>'category_id')::uuid, (s->>'questionnaire_version_id')::uuid,
                s->>'description', s->>'description_language', incident,
                (s->>'woreda_id')::uuid, (s->>'kebele_id')::uuid, coalesce((s->>'is_urgent')::boolean, false),
                moment, moment)
              RETURNING id INTO new_case;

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
                  'channel', s->>'channel', 'identity_mode', 'anonymous', 'filed_by', coalesce(s->>'filed_by', 'self')),
                NULL);

              RETURN QUERY SELECT new_case, new_reference, tag, identity.make_proof(receipt, new_case, expiry), expiry;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.register_case(jsonb, text, text) IS 'T1 from the citizen site (data-model.md §5.3). Anonymous filing only until the vault and citizen accounts land (#66).'",
            'GRANT EXECUTE ON FUNCTION citizen.register_case(jsonb, text, text) TO gms_citizen',
            'DROP FUNCTION identity.unseal_window()',
            'REVOKE SELECT ON identity.unseal_requests, identity.unseal_approvals FROM gms_staff',
            'DROP TABLE identity.unseal_approvals',
            'DROP TABLE identity.unseal_requests',
            'DROP TABLE identity.vault_contacts',
            'DROP TABLE identity.vault_entries',
        ]);
    }
};
