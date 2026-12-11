<?php

use App\Database\OwnerMigration;

/*
| A supervisor confirms a clock change (issue #198; sla-escalation.md
| §2.3, §2.4; Q67). Module M3, Lane 2.
|
| - Changing a case's category (T3) or its urgent flag (#192) leaves its
|   SLA policy version and clocks as they were. A supervisor, office head
|   or Grievance Office head who can see the case confirms the change with
|   a reason: sla.confirm_clock_change(case, reason, ip).
| - The case then takes the policy of its current category and urgent
|   flag, as that policy stood when the case was registered
|   (sla.policy_version_at), so a policy published later never applies
|   (§2.3). The transfer cap and the rating and appeal windows follow the
|   new version too (#131).
| - Each running clock is recomputed from its own start with the new
|   numbers and its closed pauses; an approved extension keeps its length.
|   The deadline may move earlier: this is the one path where a running
|   clock does. Stopped clocks never change. The escalation ladder follows
|   at its next run.
| - sla.policy_changes keeps who confirmed which change and why. The
|   reason is cleared when the case is tombstoned (#84).
| - The trigger that keeps a case's policy version, and the guard on the
|   clocks, allow the change only while app.clock_change is on, which only
|   this function sets; no runtime role updates either table directly.
*/

return new class extends OwnerMigration
{
    /** The roles that confirm a clock change, most specific first (§2.3; Q67). */
    private const CONFIRMERS = "ARRAY['supervisor', 'office_head', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $confirmers = self::CONFIRMERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE sla.policy_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                from_version_id uuid NOT NULL REFERENCES sla.sla_policy_versions (id),
                to_version_id uuid NOT NULL REFERENCES sla.sla_policy_versions (id),
                reason text CHECK (reason IS NULL OR char_length(btrim(reason, E' \t\r\n')) BETWEEN 10 AND 2000),
                confirmed_by uuid NOT NULL REFERENCES access.staff_users (id),
                confirmed_role text NOT NULL,
                confirmed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT policy_changes_differ CHECK (to_version_id <> from_version_id)
            )
            SQL,
            "COMMENT ON TABLE sla.policy_changes IS 'Each confirmed clock change after a category or urgent change (sla-escalation.md §2.3). Append-only. The reason is cleared when the case is tombstoned.'",
            'CREATE INDEX policy_changes_case_idx ON sla.policy_changes (case_id, confirmed_at)',

            <<<'SQL'
            CREATE FUNCTION sla.guard_policy_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'clock changes are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.from_version_id, NEW.to_version_id, NEW.confirmed_by, NEW.confirmed_role, NEW.confirmed_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.from_version_id, OLD.to_version_id, OLD.confirmed_by, OLD.confirmed_role, OLD.confirmed_at)
                 OR (NEW.reason IS NOT NULL AND NEW.reason IS DISTINCT FROM OLD.reason) THEN
                RAISE EXCEPTION 'clock changes are never changed' USING ERRCODE = '55000';
              END IF;
              IF NEW.reason IS NULL AND OLD.reason IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a reason goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_policy_change BEFORE UPDATE OR DELETE ON sla.policy_changes FOR EACH ROW EXECUTE FUNCTION sla.guard_policy_change()',

            <<<'SQL'
            CREATE FUNCTION sla.policy_changes_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE sla.policy_changes SET reason = NULL WHERE case_id = NEW.id AND reason IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER policy_changes_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION sla.policy_changes_tombstoned()
            SQL,

            // The version a case registered at p_at would have had: as
            // sla.policy_version_for, among the versions published by then.
            <<<'SQL'
            CREATE FUNCTION sla.policy_version_at(p_category uuid, p_urgent boolean, p_at timestamptz) RETURNS uuid
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT v.id
              FROM sla.sla_policies p
              JOIN sla.sla_policy_versions v ON v.policy_id = p.id
              WHERE p.priority = CASE WHEN coalesce(p_urgent, false) THEN 'urgent' ELSE 'standard' END
                AND (p.category_id = p_category OR p.category_id IS NULL)
                AND v.created_at <= p_at
              ORDER BY p.category_id IS NULL, v.version DESC
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.policy_version_at(uuid, boolean, timestamptz) FROM PUBLIC',

            self::casePolicy(" AND current_setting('app.clock_change', true) IS DISTINCT FROM 'on'"),
            self::guardClock(<<<'SQL'
              IF current_setting('app.clock_change', true) = 'on'
                 AND (NEW.case_id, NEW.kind, NEW.generation, NEW.started_at, NEW.extension_days, NEW.paused_seconds)
                   IS NOT DISTINCT FROM (OLD.case_id, OLD.kind, OLD.generation, OLD.started_at, OLD.extension_days, OLD.paused_seconds) THEN
                RETURN NEW;
              END IF;

            SQL),

            <<<SQL
            CREATE FUNCTION sla.confirm_clock_change(p_case_id uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as({$confirmers});
              wanted uuid;
              k sla.case_clocks;
              paused tstzmultirange;
              original timestamptz;
              change uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor or someone above them confirms a clock change' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = c.id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason, E' \\t\\r\\n')) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason has 10 to 2000 characters' USING ERRCODE = '22023';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM sla.case_clocks WHERE case_id = c.id AND kind = 'resolution' AND stopped_at IS NULL) THEN
                RAISE EXCEPTION 'the clock changes only while the resolution clock runs' USING ERRCODE = '55000';
              END IF;

              wanted := sla.policy_version_at(c.category_id, c.is_urgent, c.created_at);
              IF wanted IS NULL OR wanted = c.sla_policy_version_id THEN
                RAISE EXCEPTION 'the clock already follows the case''s category and urgent flag' USING ERRCODE = '55000';
              END IF;

              PERFORM set_config('app.clock_change', 'on', true);
              UPDATE cases.cases SET sla_policy_version_id = wanted WHERE id = c.id;

              FOR k IN SELECT * FROM sla.case_clocks WHERE case_id = c.id AND stopped_at IS NULL ORDER BY kind FOR UPDATE LOOP
                SELECT coalesce(range_agg(tstzrange(p.from_at, p.to_at)), '{}') INTO paused
                FROM sla.clock_pauses p WHERE p.clock_id = k.id AND p.to_at IS NOT NULL;
                paused := paused * tstzmultirange(tstzrange(k.started_at, NULL));
                original := sla.deadline(k.started_at, k.kind = 'first_response', sla.clock_days(k.kind, wanted), paused);

                UPDATE sla.case_clocks
                  SET policy_version_id = wanted,
                      original_due_at = original,
                      due_at = k.due_at + (original - k.original_due_at)
                  WHERE id = k.id;
              END LOOP;
              PERFORM set_config('app.clock_change', 'off', true);

              INSERT INTO sla.policy_changes (case_id, from_version_id, to_version_id, reason, confirmed_by, confirmed_role)
              VALUES (c.id, c.sla_policy_version_id, wanted, btrim(p_reason, E' \\t\\r\\n'), access.current_staff_id(), actor_role)
              RETURNING id INTO change;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'sla.clock_change_confirmed', c.id,
                'sla.policy_changes:' || change::text, '{}'::jsonb, p_source_ip);
              RETURN change;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.confirm_clock_change(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.confirm_clock_change(uuid, text, inet) TO gms_staff',

            'ALTER TABLE sla.policy_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.policy_changes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON sla.policy_changes FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON sla.policy_changes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.confirm_clock_change(uuid, text, inet)',
            self::guardClock(''),
            self::casePolicy(''),
            'DROP FUNCTION sla.policy_version_at(uuid, boolean, timestamptz)',
            'DROP TRIGGER policy_changes_tombstone ON cases.cases',
            'DROP FUNCTION sla.policy_changes_tombstoned()',
            'DROP TABLE sla.policy_changes',
            'DROP FUNCTION sla.guard_policy_change()',
        ]);
    }

    /** sla.case_policy as in 2026_12_10_002600, with $extra in the change test. */
    private static function casePolicy(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION sla.case_policy() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'INSERT' THEN
                NEW.sla_policy_version_id := coalesce(NEW.sla_policy_version_id, sla.policy_version_for(NEW.category_id, NEW.is_urgent));
              ELSIF OLD.sla_policy_version_id IS NOT NULL AND NEW.sla_policy_version_id IS DISTINCT FROM OLD.sla_policy_version_id{$extra} THEN
                RAISE EXCEPTION 'a case keeps its SLA policy version' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL;
    }

    /** sla.guard_clock as in 2026_12_10_002600, with $extra before the "only later" test. */
    private static function guardClock(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION sla.guard_clock() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'clocks are never deleted' USING ERRCODE = '55000';
              END IF;
              IF OLD.stopped_at IS NOT NULL THEN
                RAISE EXCEPTION 'a stopped clock never changes' USING ERRCODE = '55000';
              END IF;
            {$extra}  IF (NEW.case_id, NEW.kind, NEW.generation, NEW.policy_version_id, NEW.started_at)
                 IS DISTINCT FROM (OLD.case_id, OLD.kind, OLD.generation, OLD.policy_version_id, OLD.started_at)
                 OR NEW.original_due_at < OLD.original_due_at OR NEW.due_at < OLD.due_at
                 OR NEW.extension_days < OLD.extension_days THEN
                RAISE EXCEPTION 'a clock only moves later' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL;
    }
};
