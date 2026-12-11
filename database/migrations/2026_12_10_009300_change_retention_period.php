<?php

use App\Database\OwnerMigration;

/*
| The DPO changes how long a retention class keeps closed cases (screen
| D10; issue #295; data-model.md §9; DPIA §5; Q108). ⚠ The periods
| themselves need legal confirmation (Q11, LQ-16).
|
| - config.change_retention_period(class, keep_for, reason, source_ip):
|   the DPO in force, with a reason of 10 to 2000 characters and a fresh
|   step-up (`retention.policy_change`, ADR-0023), sets a period of 1 to
|   30 years. The reason, who and when stay on the policy, and the change
|   is on the audit chain with the old and new period.
| - A longer period applies at once. A shorter one applies in full only
|   30 days after the change: until then a case is kept for the longer of
|   the new period and the one in force when the change was made
|   (config.effective_keep_for). A mistaken change cannot purge cases
|   before someone notices it, and changing it back within the 30 days
|   loses nothing.
| - audit.retention_due_check uses the period in force; the retention job
|   and audit.purge_case follow it.
| - Rolling back drops the function and the columns and restores the check
|   as migration 001900 left it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE config.retention_policies
                ADD COLUMN previous_keep_for interval,
                ADD COLUMN changed_at timestamptz,
                ADD COLUMN changed_by uuid REFERENCES access.staff_users (id),
                ADD COLUMN change_reason text CHECK (change_reason IS NULL OR char_length(change_reason) BETWEEN 10 AND 2000),
                ADD COLUMN step_up_id uuid REFERENCES access.step_up_grants (id),
                ADD CONSTRAINT retention_policies_change_complete CHECK (
                  (changed_at IS NULL) = (previous_keep_for IS NULL)
                  AND (changed_at IS NULL) = (changed_by IS NULL)
                  AND (changed_at IS NULL) = (change_reason IS NULL)
                  AND (changed_at IS NULL) = (step_up_id IS NULL))
            SQL,
            "COMMENT ON COLUMN config.retention_policies.previous_keep_for IS 'The period in force just before the last change; a shorter period applies in full 30 days after changed_at (Q108).'",

            <<<'SQL'
            CREATE FUNCTION config.effective_keep_for(p config.retention_policies) RETURNS interval
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE WHEN p.changed_at IS NOT NULL AND p.changed_at > now() - interval '30 days'
                          THEN greatest(p.keep_for, p.previous_keep_for)
                          ELSE p.keep_for END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.effective_keep_for(config.retention_policies) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.effective_keep_for(config.retention_policies) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION audit.retention_due_check(c cases.cases) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.state = 'closed' AND c.tombstoned_at IS NULL
                AND c.closed_at + (
                  SELECT config.effective_keep_for(p) FROM config.retention_policies p
                  WHERE p.retention_class = c.retention_class OR (c.retention_class IS NULL AND p.is_default)
                  ORDER BY p.is_default LIMIT 1) <= now()
                AND NOT audit.case_on_hold(c.id)
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION config.change_retention_period(p_class text, p_keep_for interval, p_reason text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              p config.retention_policies;
              in_force interval;
              grant_id uuid;
            BEGIN
              IF staff IS NULL OR NOT audit.staff_holds_role(staff, 'dpo') THEN
                RAISE EXCEPTION 'only the DPO changes a retention period' USING ERRCODE = '42501';
              END IF;
              IF p_reason IS NULL OR p_keep_for IS NULL THEN
                RAISE EXCEPTION 'a retention change needs a period and a reason' USING ERRCODE = '23502';
              END IF;
              IF p_keep_for < interval '1 year' OR p_keep_for > interval '30 years' THEN
                RAISE EXCEPTION 'a retention period is 1 to 30 years' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO p FROM config.retention_policies WHERE retention_class = p_class FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such retention class' USING ERRCODE = 'P0002';
              END IF;
              IF p.keep_for = p_keep_for THEN
                RAISE EXCEPTION 'the period is already %', p.keep_for USING ERRCODE = '22023';
              END IF;

              in_force := config.effective_keep_for(p);
              grant_id := access.use_step_up('retention.policy_change', NULL);

              UPDATE config.retention_policies
                 SET keep_for = p_keep_for, previous_keep_for = in_force, changed_at = now(), changed_by = staff,
                     change_reason = btrim(p_reason), step_up_id = grant_id
               WHERE retention_class = p_class;

              PERFORM audit.append('staff', staff, 'dpo', 'retention.policy_changed', NULL,
                'config.retention_policies:' || p_class,
                jsonb_build_object('from', p.keep_for::text, 'to', p_keep_for::text, 'in_force', in_force::text,
                  'full_effect_at', CASE WHEN p_keep_for < in_force THEN now() + interval '30 days' ELSE now() END,
                  'reason', btrim(p_reason), 'step_up_grant_id', grant_id::text),
                p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.change_retention_period(text, interval, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.change_retention_period(text, interval, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.change_retention_period(text, interval, text, inet)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION audit.retention_due_check(c cases.cases) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.state = 'closed' AND c.tombstoned_at IS NULL
                AND c.closed_at + (
                  SELECT p.keep_for FROM config.retention_policies p
                  WHERE p.retention_class = c.retention_class OR (c.retention_class IS NULL AND p.is_default)
                  ORDER BY p.is_default LIMIT 1) <= now()
                AND NOT audit.case_on_hold(c.id)
            $$
            SQL,
            'DROP FUNCTION config.effective_keep_for(config.retention_policies)',
            <<<'SQL'
            ALTER TABLE config.retention_policies
                DROP CONSTRAINT retention_policies_change_complete,
                DROP COLUMN step_up_id,
                DROP COLUMN change_reason,
                DROP COLUMN changed_by,
                DROP COLUMN changed_at,
                DROP COLUMN previous_keep_for
            SQL,
        ]);
    }
};
