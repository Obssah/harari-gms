<?php

use App\Database\OwnerMigration;

/*
| Registering a case from the citizen site: T1 (domain-model.md §1.3;
| data-model.md §3.1 and §5.3; issue #66).
|
| - cases.cases gets the rest of its columns. Directory and configuration
|   ids (category, questionnaire version, woreda, kebele, SLA policy) carry
|   no foreign key yet: those tables are Lane 2's and do not exist.
| - The reference is GMS-<Ethiopian year>-<6 digits>, from one counter per
|   Ethiopian year. The counter row is locked until the registration
|   commits, so the numbers have no gaps.
| - citizen.register_case does T1 in one transaction: the case, its
|   answers, the receipt with its PIN hash, and the case.state_changed
|   audit event. It returns the reference, the notice tag and a proof.
| - Anonymous filing only, for now. Confidential filing needs the vault and
|   identified filing needs citizen accounts; both are refused until they
|   land.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE cases.cases
                ADD COLUMN notice_tag char(4) CHECK (notice_tag ~ '^[0-9A-HJKMNP-TV-Z]{4}$'),
                ADD COLUMN channel text CHECK (channel IN ('web', 'app', 'sms', 'telegram', 'assisted', 'paper')),
                ADD COLUMN filed_by text NOT NULL DEFAULT 'self' CHECK (filed_by IN ('self', 'representative', 'group')),
                ADD COLUMN identity_mode text CHECK (identity_mode IN ('anonymous', 'confidential', 'identified')),
                ADD COLUMN filer_ref uuid,
                ADD COLUMN locale text CHECK (locale IN ('har', 'om', 'am', 'en')),
                ADD COLUMN category_id uuid,
                ADD COLUMN questionnaire_version_id uuid,
                ADD COLUMN description text CHECK (char_length(description) BETWEEN 1 AND 20000),
                ADD COLUMN description_language text CHECK (description_language IN ('har', 'om', 'am', 'en', 'und')),
                ADD COLUMN incident_date date,
                ADD COLUMN woreda_id uuid,
                ADD COLUMN kebele_id uuid,
                ADD COLUMN map_point point,
                ADD COLUMN is_urgent boolean NOT NULL DEFAULT false,
                ADD COLUMN escalation_level smallint NOT NULL DEFAULT 0 CHECK (escalation_level BETWEEN 0 AND 3),
                ADD COLUMN flags text[] NOT NULL DEFAULT '{}',
                ADD COLUMN sla_policy_version_id uuid,
                ADD COLUMN retention_class text,
                ADD CONSTRAINT cases_map_point_only_when_identified
                    CHECK (map_point IS NULL OR identity_mode = 'identified'),
                ADD CONSTRAINT cases_anonymous_has_no_filer
                    CHECK (identity_mode IS DISTINCT FROM 'anonymous' OR filer_ref IS NULL),
                ADD CONSTRAINT cases_description_has_language
                    CHECK ((description IS NULL) = (description_language IS NULL))
            SQL,
            "COMMENT ON COLUMN cases.cases.notice_tag IS 'Random, made at T1 and shown with the receipt; the only case marker in external notices, never derived from the receipt or the reference (notifications.md §1.3).'",
            "COMMENT ON COLUMN cases.cases.filer_ref IS 'Opaque pointer into identity (vault entry or account). No foreign key across schemas.'",

            <<<'SQL'
            CREATE TABLE cases.case_answers (
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                question_key text NOT NULL CHECK (question_key ~ '^[a-z][a-z0-9_.]*$'),
                value jsonb NOT NULL,
                language text CHECK (language IN ('har', 'om', 'am', 'en', 'und')),
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (case_id, question_key)
            )
            SQL,
            "COMMENT ON COLUMN cases.case_answers.language IS 'Set when the answer is free text written by the citizen.'",
            'ALTER TABLE cases.case_answers ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.case_answers FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON cases.case_answers FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_answers.case_id))
            SQL,
            'GRANT SELECT ON cases.case_answers TO gms_staff',

            <<<'SQL'
            CREATE TABLE cases.reference_counters (
                ethiopian_year integer PRIMARY KEY CHECK (ethiopian_year BETWEEN 2000 AND 2100),
                last_number integer NOT NULL CHECK (last_number BETWEEN 1 AND 999999)
            )
            SQL,
            'ALTER TABLE cases.reference_counters ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.reference_counters FORCE ROW LEVEL SECURITY',

            // The Ethiopian year of an instant, taken in the local day
            // (i18n.md §6.1). Meskerem 1 falls on 11 September, or on
            // 12 September in the Gregorian year before a Gregorian leap
            // year. Right for 1901–2099, where the two leap rules agree.
            <<<'SQL'
            CREATE FUNCTION cases.ethiopian_year(p_at timestamptz) RETURNS integer
            LANGUAGE sql STABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE
                WHEN d.day >= make_date(g.y, 9, CASE WHEN (g.y + 1) % 4 = 0 THEN 12 ELSE 11 END) THEN g.y - 7
                ELSE g.y - 8
              END
              FROM (SELECT (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date AS day) d,
                   LATERAL (SELECT extract(year FROM d.day)::integer AS y) g
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.next_reference(p_at timestamptz) RETURNS text
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              year integer := cases.ethiopian_year(p_at);
              number integer;
            BEGIN
              INSERT INTO cases.reference_counters AS rc (ethiopian_year, last_number) VALUES (year, 1)
              ON CONFLICT (ethiopian_year) DO UPDATE SET last_number = rc.last_number + 1
              RETURNING rc.last_number INTO number;

              RETURN format('GMS-%s-%s', year, lpad(number::text, 6, '0'));
            END
            $$
            SQL,

            // Four random Crockford characters, from pg_strong_random.
            <<<'SQL'
            CREATE FUNCTION cases.new_notice_tag() RETURNS text
            LANGUAGE sql VOLATILE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT string_agg(substr('0123456789ABCDEFGHJKMNPQRSTVWXYZ', get_byte(b, i) % 32 + 1, 1), '' ORDER BY i)
              FROM (SELECT uuid_send(gen_random_uuid()) AS b) r, generate_series(0, 3) AS i
            $$
            SQL,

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
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.register_case(jsonb, text, text)',
            'DROP FUNCTION cases.new_notice_tag()',
            'DROP FUNCTION cases.next_reference(timestamptz)',
            'DROP FUNCTION cases.ethiopian_year(timestamptz)',
            'DROP TABLE cases.reference_counters',
            'DROP TABLE cases.case_answers',
            <<<'SQL'
            ALTER TABLE cases.cases
                DROP CONSTRAINT cases_description_has_language,
                DROP CONSTRAINT cases_anonymous_has_no_filer,
                DROP CONSTRAINT cases_map_point_only_when_identified,
                DROP COLUMN retention_class,
                DROP COLUMN sla_policy_version_id,
                DROP COLUMN flags,
                DROP COLUMN escalation_level,
                DROP COLUMN is_urgent,
                DROP COLUMN map_point,
                DROP COLUMN kebele_id,
                DROP COLUMN woreda_id,
                DROP COLUMN incident_date,
                DROP COLUMN description_language,
                DROP COLUMN description,
                DROP COLUMN questionnaire_version_id,
                DROP COLUMN category_id,
                DROP COLUMN locale,
                DROP COLUMN filer_ref,
                DROP COLUMN identity_mode,
                DROP COLUMN filed_by,
                DROP COLUMN channel,
                DROP COLUMN notice_tag
            SQL,
        ]);
    }
};
