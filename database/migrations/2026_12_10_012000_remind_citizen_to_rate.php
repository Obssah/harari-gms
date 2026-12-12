<?php

use App\Database\OwnerMigration;

/*
| The citizen is reminded that the rating window ends in 3 days (issue
| #356; notifications.md §4; sla-escalation.md §1; Q138). Module M5,
| Lane 1.
|
| - messaging.rating_reminders: one row per case and decision (the moment
|   the case became resolved), so each decision is reminded once. Written
|   only by the reminder run.
| - messaging.send_rating_reminders(), for gms_worker and run hourly: a
|   case still resolved (not yet rated) whose rating window, from its own
|   policy version (cases.rating_window(case)), ends within the next 3
|   days queues the generic notice (event rating_window_ending) on the
|   citizen's chosen channels and is audited as case.rating_reminded with
|   the last day to rate. A window of 3 days or less gets no reminder: the
|   decision's own notice has just gone. A case with no channel is
|   recorded all the same, and sends nothing.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.rating_reminders (
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                resolved_at timestamptz NOT NULL,
                sent_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (case_id, resolved_at)
            )
            SQL,
            "COMMENT ON TABLE messaging.rating_reminders IS 'One reminder per decision that the rating window ends in 3 days (Q138); written by messaging.send_rating_reminders only.'",
            'ALTER TABLE messaging.rating_reminders ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.rating_reminders FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION messaging.send_rating_reminders() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
              moment timestamptz := clock_timestamp();
              sent integer := 0;
            BEGIN
              FOR r IN
                SELECT c.id, c.state_changed_at, c.state_changed_at + cases.rating_window(c) AS ends_at
                FROM cases.cases c
                WHERE c.state = 'resolved'
                  AND cases.rating_window(c) > interval '3 days'
                  AND moment >= c.state_changed_at + cases.rating_window(c) - interval '3 days'
                  AND moment < c.state_changed_at + cases.rating_window(c)
                ORDER BY c.state_changed_at, c.id
              LOOP
                -- A decision already reminded stays as it is.
                INSERT INTO messaging.rating_reminders (case_id, resolved_at, sent_at)
                VALUES (r.id, r.state_changed_at, moment)
                ON CONFLICT DO NOTHING;
                IF FOUND THEN
                  PERFORM messaging.queue_notice(r.id, 'rating_window_ending');
                  PERFORM audit.append('system', NULL, NULL, 'case.rating_reminded', r.id, 'cases.cases:' || r.id::text,
                    jsonb_build_object('rate_by', sla.local_day(r.ends_at)), NULL);
                  sent := sent + 1;
                END IF;
              END LOOP;
              RETURN sent;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.send_rating_reminders() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.send_rating_reminders() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.send_rating_reminders()',
            'DROP TABLE messaging.rating_reminders',
        ]);
    }
};
