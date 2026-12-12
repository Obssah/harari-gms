<?php

use App\Database\OwnerMigration;

/*
| The breach register (screen C21; issue #305; DPIA §9; LEG-08 to LEG-10;
| Q113).
|
| - audit.breaches: one personal-data breach as the DPO records it: when
|   the controller became aware of it (the 72-hour clock to the ECA starts
|   then), a summary, the kinds of data it touched, an estimate of the
|   records affected, and whether all of that data was unintelligible to
|   whoever got it. Case data (P1, disk encryption only) is never counted
|   as unintelligible (DPIA §9). Then, once each: when the ECA was told and
|   its reference; when the data subjects were told, or the exemption
|   relied on instead (⚠ LQ-07); and when the DPO closed it. Nothing is
|   deleted, and a closed entry never changes.
| - audit.record_breach, audit.record_breach_notice, audit.close_breach:
|   the DPO in force only; each on the audit chain without the summary.
| - Auditors and the DPO read the register; other staff see nothing.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE audit.breaches (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                aware_at timestamptz NOT NULL,
                summary text NOT NULL CHECK (char_length(btrim(summary)) BETWEEN 10 AND 2000),
                data_classes text[] NOT NULL CHECK (cardinality(data_classes) >= 1
                    AND data_classes <@ ARRAY['case_data', 'identity_contact', 'vault', 'vault_contact', 'evidence', 'backups']),
                records_affected integer CHECK (records_affected >= 0),
                unintelligible boolean NOT NULL,
                recorded_by uuid NOT NULL REFERENCES access.staff_users (id),
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                regulator_notified_at timestamptz,
                regulator_reference text CHECK (char_length(btrim(regulator_reference)) BETWEEN 1 AND 200),
                subjects_notified_at timestamptz,
                subjects_exemption text CHECK (char_length(btrim(subjects_exemption)) BETWEEN 10 AND 2000),
                closed_by uuid REFERENCES access.staff_users (id),
                closed_at timestamptz,
                CONSTRAINT breaches_aware_before_recorded CHECK (aware_at <= recorded_at),
                CONSTRAINT breaches_case_data_readable CHECK (NOT (unintelligible AND 'case_data' = ANY (data_classes))),
                CONSTRAINT breaches_regulator_whole CHECK ((regulator_notified_at IS NULL) = (regulator_reference IS NULL)),
                CONSTRAINT breaches_regulator_after_aware CHECK (regulator_notified_at >= aware_at),
                CONSTRAINT breaches_subjects_after_aware CHECK (subjects_notified_at >= aware_at),
                CONSTRAINT breaches_subjects_one_way CHECK (subjects_notified_at IS NULL OR subjects_exemption IS NULL),
                CONSTRAINT breaches_close_whole CHECK ((closed_at IS NULL) = (closed_by IS NULL)),
                CONSTRAINT breaches_closed_when_answered CHECK (closed_at IS NULL
                    OR (regulator_notified_at IS NOT NULL AND (subjects_notified_at IS NOT NULL OR subjects_exemption IS NOT NULL)))
            )
            SQL,
            "COMMENT ON TABLE audit.breaches IS 'C21 breach register (DPIA §9; LEG-08 to LEG-10; Q113). The ECA is due within 72 hours of aware_at. Never deleted; a closed entry never changes.'",
            'CREATE INDEX breaches_open_idx ON audit.breaches (aware_at) WHERE closed_at IS NULL',

            // The recorded facts never change; each notice and the closing
            // are filled once, from empty; nothing changes once closed.
            <<<'SQL'
            CREATE FUNCTION audit.guard_breach() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' OR OLD.closed_at IS NOT NULL
                 OR (NEW.id, NEW.aware_at, NEW.summary, NEW.data_classes, NEW.records_affected, NEW.unintelligible,
                     NEW.recorded_by, NEW.recorded_at)
                    IS DISTINCT FROM
                    (OLD.id, OLD.aware_at, OLD.summary, OLD.data_classes, OLD.records_affected, OLD.unintelligible,
                     OLD.recorded_by, OLD.recorded_at)
                 OR (OLD.regulator_notified_at IS NOT NULL
                     AND (NEW.regulator_notified_at, NEW.regulator_reference) IS DISTINCT FROM (OLD.regulator_notified_at, OLD.regulator_reference))
                 OR (OLD.subjects_notified_at IS NOT NULL OR OLD.subjects_exemption IS NOT NULL)
                     AND (NEW.subjects_notified_at, NEW.subjects_exemption) IS DISTINCT FROM (OLD.subjects_notified_at, OLD.subjects_exemption) THEN
                RAISE EXCEPTION 'a breach entry is only ever completed, once' USING ERRCODE = '55000';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION audit.guard_breach() FROM PUBLIC',
            'CREATE TRIGGER guard BEFORE UPDATE OR DELETE ON audit.breaches FOR EACH ROW EXECUTE FUNCTION audit.guard_breach()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON audit.breaches FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            'ALTER TABLE audit.breaches ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.breaches FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.breaches FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.breaches TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.record_breach(
                p_aware_at timestamptz, p_summary text, p_data_classes text[], p_records_affected integer,
                p_unintelligible boolean, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              breach uuid;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO records a breach' USING ERRCODE = '42501';
              END IF;
              IF p_aware_at > clock_timestamp() THEN
                RAISE EXCEPTION 'a breach is not known of before it is known' USING ERRCODE = '22023';
              END IF;

              INSERT INTO audit.breaches (aware_at, summary, data_classes, records_affected, unintelligible, recorded_by)
              VALUES (p_aware_at, btrim(p_summary), p_data_classes, p_records_affected, p_unintelligible, actor)
              RETURNING id INTO breach;

              PERFORM audit.append('staff', actor, 'dpo', 'breach.recorded', NULL, 'audit.breaches:' || breach::text,
                jsonb_strip_nulls(jsonb_build_object('data_classes', to_jsonb(p_data_classes),
                  'records_affected', p_records_affected, 'unintelligible', p_unintelligible)), p_source_ip);

              RETURN breach;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.record_breach(timestamptz, text, text[], integer, boolean, inet) IS 'C21: the DPO records a personal-data breach (Q113).'",
            'REVOKE EXECUTE ON FUNCTION audit.record_breach(timestamptz, text, text[], integer, boolean, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.record_breach(timestamptz, text, text[], integer, boolean, inet) TO gms_staff',

            // p_to: regulator (p_detail is the ECA's reference), subjects
            // (p_detail unused), or subjects_exempt (p_detail is the
            // exemption relied on; p_at unused).
            <<<'SQL'
            CREATE FUNCTION audit.record_breach_notice(p_breach uuid, p_to text, p_at timestamptz, p_detail text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              b audit.breaches;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO records a breach notice' USING ERRCODE = '42501';
              END IF;
              IF p_to IS NULL OR p_to NOT IN ('regulator', 'subjects', 'subjects_exempt') THEN
                RAISE EXCEPTION 'a notice goes to the regulator or the data subjects' USING ERRCODE = '22023';
              END IF;
              IF p_to <> 'subjects_exempt' AND (p_at IS NULL OR p_at > clock_timestamp()) THEN
                RAISE EXCEPTION 'a notice is recorded once it was given' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO b FROM audit.breaches WHERE id = p_breach FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such breach' USING ERRCODE = 'P0002';
              END IF;
              IF b.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'the breach is closed' USING ERRCODE = '55000';
              END IF;

              IF p_to = 'regulator' THEN
                IF b.regulator_notified_at IS NOT NULL THEN
                  RAISE EXCEPTION 'the regulator notice is already recorded' USING ERRCODE = '55000';
                END IF;
                UPDATE audit.breaches SET regulator_notified_at = p_at, regulator_reference = btrim(p_detail) WHERE id = p_breach;
              ELSE
                IF b.subjects_notified_at IS NOT NULL OR b.subjects_exemption IS NOT NULL THEN
                  RAISE EXCEPTION 'the data subjects are already dealt with' USING ERRCODE = '55000';
                END IF;
                IF p_to = 'subjects' THEN
                  UPDATE audit.breaches SET subjects_notified_at = p_at WHERE id = p_breach;
                ELSE
                  UPDATE audit.breaches SET subjects_exemption = btrim(p_detail) WHERE id = p_breach;
                END IF;
              END IF;

              PERFORM audit.append('staff', actor, 'dpo', 'breach.notice_recorded', NULL, 'audit.breaches:' || p_breach::text,
                jsonb_build_object('to', p_to, 'late', p_to <> 'subjects_exempt' AND p_at > b.aware_at + interval '72 hours'),
                p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.record_breach_notice(uuid, text, timestamptz, text, inet) IS 'C21: the DPO records the notice to the ECA, to the data subjects, or the exemption relied on instead (Q113).'",
            'REVOKE EXECUTE ON FUNCTION audit.record_breach_notice(uuid, text, timestamptz, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.record_breach_notice(uuid, text, timestamptz, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.close_breach(p_breach uuid, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              b audit.breaches;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO closes a breach' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO b FROM audit.breaches WHERE id = p_breach FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such breach' USING ERRCODE = 'P0002';
              END IF;
              IF b.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'the breach is closed' USING ERRCODE = '55000';
              END IF;
              IF b.regulator_notified_at IS NULL OR (b.subjects_notified_at IS NULL AND b.subjects_exemption IS NULL) THEN
                RAISE EXCEPTION 'the regulator and the data subjects come first' USING ERRCODE = '55000';
              END IF;

              UPDATE audit.breaches SET closed_by = actor, closed_at = clock_timestamp() WHERE id = p_breach;

              PERFORM audit.append('staff', actor, 'dpo', 'breach.closed', NULL, 'audit.breaches:' || p_breach::text,
                '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.close_breach(uuid, inet) IS 'C21: the DPO closes a breach once the ECA and the data subjects are dealt with (Q113).'",
            'REVOKE EXECUTE ON FUNCTION audit.close_breach(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.close_breach(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.close_breach(uuid, inet)',
            'DROP FUNCTION audit.record_breach_notice(uuid, text, timestamptz, text, inet)',
            'DROP FUNCTION audit.record_breach(timestamptz, text, text[], integer, boolean, inet)',
            'DROP TABLE audit.breaches',
            'DROP FUNCTION audit.guard_breach()',
        ]);
    }
};
