<?php

use App\Database\OwnerMigration;

/*
| The citizen is reminded of a hearing the day before (issue #352;
| notifications.md §4; Q134, Q136). Module M5, Lane 1.
|
| - cases.tasks.citizen_reminded_at: when the reminder of a hearing was
|   queued; set once, by the reminder run only.
| - messaging.send_hearing_reminders(), for gms_worker and run hourly: an
|   open hearing on a case that is not closed, starting within the next
|   24 hours and set more than a day before it starts, queues the generic
|   notice (event hearing_reminder) on the citizen's chosen channels,
|   is marked reminded and is audited as hearing.reminded. A hearing set
|   less than a day ahead has had its hearing_set notice, so it gets no
|   reminder. A case with no channel is marked all the same, and sends
|   nothing.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE cases.tasks ADD COLUMN citizen_reminded_at timestamptz',
            "ALTER TABLE cases.tasks ADD CONSTRAINT tasks_reminded_hearing CHECK (citizen_reminded_at IS NULL OR kind = 'hearing')",
            "COMMENT ON COLUMN cases.tasks.citizen_reminded_at IS 'When the citizen''s reminder of this hearing was queued, the day before; set once (Q136).'",

            <<<'SQL'
            CREATE FUNCTION messaging.send_hearing_reminders() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
              moment timestamptz := clock_timestamp();
              sent integer := 0;
            BEGIN
              FOR r IN
                SELECT t.id, t.case_id
                FROM cases.tasks t
                JOIN cases.cases c ON c.id = t.case_id
                -- Only a hearing has a start.
                WHERE t.status = 'open' AND t.citizen_reminded_at IS NULL
                  AND t.starts_at > moment AND t.starts_at <= moment + interval '1 day'
                  AND t.created_at < t.starts_at - interval '1 day'
                  AND c.state <> 'closed'
                ORDER BY t.starts_at, t.id
                FOR UPDATE OF t SKIP LOCKED
              LOOP
                PERFORM messaging.queue_notice(r.case_id, 'hearing_reminder');
                UPDATE cases.tasks SET citizen_reminded_at = moment WHERE id = r.id;
                PERFORM audit.append('system', NULL, NULL, 'hearing.reminded', r.case_id,
                  'cases.tasks:' || r.id::text, '{}'::jsonb, NULL);
                sent := sent + 1;
              END LOOP;
              RETURN sent;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.send_hearing_reminders() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.send_hearing_reminders() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.send_hearing_reminders()',
            'ALTER TABLE cases.tasks DROP COLUMN citizen_reminded_at',
        ]);
    }
};
