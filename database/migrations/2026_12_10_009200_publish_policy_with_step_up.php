<?php

use App\Database\OwnerMigration;

/*
| Publishing an SLA policy version needs a reason and a fresh step-up
| (screens D05 and D06; issue #285; sla-escalation.md §2, §5; Q107).
|
| - A new version moves the deadlines of every case registered after it,
|   so, like declaring a shutdown (§7), publishing is a step-up action
|   (`sla.policy_publish`, ADR-0023) with a reason of 10 to 2000
|   characters. Both are kept on the version (`reason`, `step_up_id`) and
|   the reason is on the audit chain.
| - Versions published before this keep no reason (NULL).
| - sla.publish_policy_version takes the reason before the source address;
|   the four-argument form is dropped.
| - Rolling back drops the two columns and puts the four-argument form
|   back, as migration 009100 left it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE sla.sla_policy_versions
                ADD COLUMN reason text CHECK (reason IS NULL OR char_length(reason) BETWEEN 10 AND 2000),
                ADD COLUMN step_up_id uuid REFERENCES access.step_up_grants (id),
                ADD CONSTRAINT sla_policy_versions_reason_with_step_up CHECK ((reason IS NULL) = (step_up_id IS NULL))
            SQL,
            "COMMENT ON COLUMN sla.sla_policy_versions.reason IS 'Why this version was published; NULL for versions published before #285 (Q107).'",
            "COMMENT ON COLUMN sla.sla_policy_versions.step_up_id IS 'The step-up grant sla.policy_publish spent on publishing (Q107).'",
            'DROP FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet)',

            <<<'SQL'
            CREATE FUNCTION sla.publish_policy_version(p_category uuid, p_priority text, p_numbers jsonb, p_reason text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              numbers constant text[] := ARRAY['ack_paper_working_days', 'first_response_working_days', 'resolution_days',
                'appeal_days', 'rating_window_days', 'transfer_cap', 'no_reply_days_with_channel',
                'no_reply_days_without_channel', 'reopen_days', 'at_risk_pct', 'extension_max_days', 'extension_max_count',
                'half_time_pct', 'late_days', 'hold_overdue_working_days', 'no_action_working_days'];
              unknown text;
              policy uuid;
              base sla.sla_policy_versions;
              merged jsonb;
              v sla.sla_policy_versions;
              grant_id uuid;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['administrator']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator publishes SLA policies' USING ERRCODE = '42501';
              END IF;
              IF p_reason IS NULL THEN
                RAISE EXCEPTION 'a new SLA policy version needs a reason' USING ERRCODE = '23502';
              END IF;
              grant_id := access.use_step_up('sla.policy_publish', NULL);
              IF p_priority IS NULL OR p_priority NOT IN ('standard', 'urgent') THEN
                RAISE EXCEPTION 'priority is standard or urgent' USING ERRCODE = '22023';
              END IF;
              IF p_numbers IS NULL OR jsonb_typeof(p_numbers) <> 'object' THEN
                RAISE EXCEPTION 'the numbers are an object' USING ERRCODE = '22023';
              END IF;
              SELECT k INTO unknown FROM jsonb_object_keys(p_numbers) k WHERE k <> ALL (numbers) LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'unknown SLA number %', unknown USING ERRCODE = '22023';
              END IF;

              SELECT * INTO base FROM sla.sla_policy_versions
                WHERE id = sla.policy_version_for(p_category, p_priority = 'urgent');
              merged := (to_jsonb(base) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at' - 'reason' - 'step_up_id') || p_numbers;

              INSERT INTO sla.sla_policies (category_id, priority) VALUES (p_category, p_priority)
                ON CONFLICT (category_id, priority) DO NOTHING;
              SELECT id INTO policy FROM sla.sla_policies
                WHERE category_id IS NOT DISTINCT FROM p_category AND priority = p_priority;

              INSERT INTO sla.sla_policy_versions (
                policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
                no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count,
                half_time_pct, late_days, hold_overdue_working_days, no_action_working_days, created_by, reason, step_up_id)
              SELECT policy,
                     coalesce((SELECT max(version) FROM sla.sla_policy_versions WHERE policy_id = policy), 0) + 1,
                     r.ack_paper_working_days, r.first_response_working_days, r.resolution_days,
                     r.appeal_days, r.rating_window_days, r.transfer_cap, r.no_reply_days_with_channel,
                     r.no_reply_days_without_channel, r.reopen_days, r.at_risk_pct, r.extension_max_days,
                     r.extension_max_count, r.half_time_pct, r.late_days, r.hold_overdue_working_days,
                     r.no_action_working_days, actor, btrim(p_reason), grant_id
              FROM jsonb_populate_record(NULL::sla.sla_policy_versions, merged) r
              RETURNING * INTO v;

              PERFORM audit.append('staff', actor, 'administrator', 'sla.policy_published', NULL,
                'sla.sla_policy_versions:' || v.id::text,
                jsonb_build_object('category', p_category, 'priority', p_priority, 'version', v.version, 'reason', v.reason,
                  'numbers', to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at' - 'reason' - 'step_up_id'),
                p_source_ip);

              RETURN v.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.publish_policy_version(uuid, text, jsonb, text, inet)',
            'ALTER TABLE sla.sla_policy_versions DROP CONSTRAINT sla_policy_versions_reason_with_step_up, DROP COLUMN step_up_id, DROP COLUMN reason',

            <<<'SQL'
            CREATE FUNCTION sla.publish_policy_version(p_category uuid, p_priority text, p_numbers jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              numbers constant text[] := ARRAY['ack_paper_working_days', 'first_response_working_days', 'resolution_days',
                'appeal_days', 'rating_window_days', 'transfer_cap', 'no_reply_days_with_channel',
                'no_reply_days_without_channel', 'reopen_days', 'at_risk_pct', 'extension_max_days', 'extension_max_count',
                'half_time_pct', 'late_days', 'hold_overdue_working_days', 'no_action_working_days'];
              unknown text;
              policy uuid;
              base sla.sla_policy_versions;
              merged jsonb;
              v sla.sla_policy_versions;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['administrator']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator publishes SLA policies' USING ERRCODE = '42501';
              END IF;
              IF p_priority IS NULL OR p_priority NOT IN ('standard', 'urgent') THEN
                RAISE EXCEPTION 'priority is standard or urgent' USING ERRCODE = '22023';
              END IF;
              IF p_numbers IS NULL OR jsonb_typeof(p_numbers) <> 'object' THEN
                RAISE EXCEPTION 'the numbers are an object' USING ERRCODE = '22023';
              END IF;
              SELECT k INTO unknown FROM jsonb_object_keys(p_numbers) k WHERE k <> ALL (numbers) LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'unknown SLA number %', unknown USING ERRCODE = '22023';
              END IF;

              SELECT * INTO base FROM sla.sla_policy_versions
                WHERE id = sla.policy_version_for(p_category, p_priority = 'urgent');
              merged := (to_jsonb(base) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at') || p_numbers;

              INSERT INTO sla.sla_policies (category_id, priority) VALUES (p_category, p_priority)
                ON CONFLICT (category_id, priority) DO NOTHING;
              SELECT id INTO policy FROM sla.sla_policies
                WHERE category_id IS NOT DISTINCT FROM p_category AND priority = p_priority;

              INSERT INTO sla.sla_policy_versions (
                policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
                no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count,
                half_time_pct, late_days, hold_overdue_working_days, no_action_working_days, created_by)
              SELECT policy,
                     coalesce((SELECT max(version) FROM sla.sla_policy_versions WHERE policy_id = policy), 0) + 1,
                     r.ack_paper_working_days, r.first_response_working_days, r.resolution_days,
                     r.appeal_days, r.rating_window_days, r.transfer_cap, r.no_reply_days_with_channel,
                     r.no_reply_days_without_channel, r.reopen_days, r.at_risk_pct, r.extension_max_days,
                     r.extension_max_count, r.half_time_pct, r.late_days, r.hold_overdue_working_days,
                     r.no_action_working_days, actor
              FROM jsonb_populate_record(NULL::sla.sla_policy_versions, merged) r
              RETURNING * INTO v;

              PERFORM audit.append('staff', actor, 'administrator', 'sla.policy_published', NULL,
                'sla.sla_policy_versions:' || v.id::text,
                jsonb_build_object('category', p_category, 'priority', p_priority, 'version', v.version,
                  'numbers', to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at'),
                p_source_ip);

              RETURN v.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet) TO gms_staff',
        ]);
    }
};
