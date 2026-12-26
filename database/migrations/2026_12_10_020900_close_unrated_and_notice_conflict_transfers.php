<?php

use App\Database\OwnerMigration;

/*
| Two gaps the workflow checklist found (docs/02-design/workflow-checklist.md,
| differences 1 and 3; issue #1171). Module M3 and M5, Lane 1.
|
| - T15 when the rating window ends. domain-model.md §1.3 and
|   sla-escalation.md §1.2 say the system closes a resolved case once its
|   rating window is over; only a rating above Poor did. The new
|   cases.close_unrated_cases(), for gms_worker and run every 15 minutes by
|   gms:close-unrated, closes each resolved case past both the window
|   citizen.rate counts and its running rating_window clock (which adds
|   shutdown pauses), and none while a shutdown is open. A case with a Poor
|   rating and no appeal closes the same way. No notice: notifications.md
|   §4 has none for T15 (Q309).
| - A transfer for a conflict of interest adds nothing to transfer_count
|   (Q187), so messaging.case_notice() sent the citizen no "update" for it
|   (SLA §4 rule 5). It now sends t6 for any move of the lead office from
|   assigned or investigation to assigned, and the trigger also watches
|   lead_office_id, which only cases.apply_transition writes.
| - down() puts back messaging.case_notice() and its trigger of
|   2026_12_10_003300, byte for byte.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.close_unrated_cases() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              closed integer := 0;
            BEGIN
              -- Citizens cannot reach the system during a shutdown, so no
              -- rating window ends then (SLA §2.2).
              IF EXISTS (SELECT 1 FROM sla.shutdown_declarations s WHERE s.ended_at IS NULL) THEN
                RETURN 0;
              END IF;

              -- Past the window as citizen.rate and citizen.lodge_appeal count
              -- it, and past the running rating_window clock, which adds the
              -- shutdown pauses.
              FOR c IN
                SELECT * FROM cases.cases x
                WHERE x.state = 'resolved' AND x.tombstoned_at IS NULL
                  AND clock_timestamp() > x.state_changed_at + cases.rating_window(x)
                  AND NOT EXISTS (
                    SELECT 1 FROM sla.case_clocks k
                    WHERE k.case_id = x.id AND k.kind = 'rating_window' AND k.stopped_at IS NULL
                      AND k.due_at >= clock_timestamp())
                ORDER BY x.state_changed_at
                LIMIT 500
                FOR UPDATE SKIP LOCKED
              LOOP
                PERFORM cases.apply_transition(c.id, 'close_after_rating', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
                closed := closed + 1;
              END LOOP;

              RETURN closed;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.close_unrated_cases() IS 'T15 when the rating window ends (domain-model.md §1.3; sla-escalation.md §1.2; issue #1171): at most 500 resolved cases a run, for gms_worker.'",
            'REVOKE EXECUTE ON FUNCTION cases.close_unrated_cases() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.close_unrated_cases() TO gms_worker',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.case_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              event text;
            BEGIN
              -- A transfer, counted or not: one for a conflict of interest adds
              -- nothing to transfer_count (SLA §4 rules 4 and 5; issue #1171).
              IF NEW.transfer_count > OLD.transfer_count
                 OR (OLD.state IN ('assigned', 'investigation') AND NEW.state = 'assigned'
                     AND NEW.lead_office_id IS DISTINCT FROM OLD.lead_office_id) THEN
                event := 't6';
              ELSIF NEW.state = OLD.state THEN
                RETURN NULL;
              ELSIF OLD.state = 'triage' AND NEW.state = 'assigned' THEN
                event := 't3';
              ELSIF NEW.state = 'closed' THEN
                event := CASE NEW.closure_reason
                  WHEN 'redirected' THEN 't4' WHEN 'not_accepted' THEN 't4'
                  WHEN 'appeal_dismissed' THEN 't18' WHEN 'no_response' THEN 't20' WHEN 'merged' THEN 't21'
                END;
              ELSIF NEW.state = 'awaiting_citizen' THEN
                event := 't7';
              ELSIF OLD.state = 'awaiting_citizen' AND NEW.state = 'investigation' THEN
                -- The officer cancelled; the citizen's own answer, which ends
                -- the latest request as answered, sends nothing.
                IF (SELECT r.outcome FROM messaging.information_requests r
                    WHERE r.case_id = NEW.id ORDER BY r.opened_at DESC LIMIT 1) IS DISTINCT FROM 'answered' THEN
                  event := 't8';
                END IF;
              ELSIF NEW.state = 'on_hold' THEN
                event := 't9';
              ELSIF OLD.state = 'on_hold' THEN
                event := 't10';
              ELSIF NEW.state = 'resolved' THEN
                event := 't12';
              ELSIF NEW.state = 'appeal' THEN
                event := CASE OLD.state WHEN 'closed' THEN 't16' ELSE 't14' END;
              ELSIF OLD.state = 'appeal' AND NEW.state = 'assigned' THEN
                event := 't17';
              ELSIF OLD.state = 'closed' THEN
                event := 't22';
              END IF;

              IF event IS NOT NULL THEN
                PERFORM messaging.queue_notice(NEW.id, event);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'DROP TRIGGER messaging_case_notice ON cases.cases',
            <<<'SQL'
            CREATE TRIGGER messaging_case_notice AFTER UPDATE OF state, transfer_count, lead_office_id ON cases.cases FOR EACH ROW
            EXECUTE FUNCTION messaging.case_notice()
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.close_unrated_cases()',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.case_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              event text;
            BEGIN
              IF NEW.transfer_count > OLD.transfer_count THEN
                event := 't6';
              ELSIF NEW.state = OLD.state THEN
                RETURN NULL;
              ELSIF OLD.state = 'triage' AND NEW.state = 'assigned' THEN
                event := 't3';
              ELSIF NEW.state = 'closed' THEN
                event := CASE NEW.closure_reason
                  WHEN 'redirected' THEN 't4' WHEN 'not_accepted' THEN 't4'
                  WHEN 'appeal_dismissed' THEN 't18' WHEN 'no_response' THEN 't20' WHEN 'merged' THEN 't21'
                END;
              ELSIF NEW.state = 'awaiting_citizen' THEN
                event := 't7';
              ELSIF OLD.state = 'awaiting_citizen' AND NEW.state = 'investigation' THEN
                -- The officer cancelled; the citizen's own answer, which ends
                -- the latest request as answered, sends nothing.
                IF (SELECT r.outcome FROM messaging.information_requests r
                    WHERE r.case_id = NEW.id ORDER BY r.opened_at DESC LIMIT 1) IS DISTINCT FROM 'answered' THEN
                  event := 't8';
                END IF;
              ELSIF NEW.state = 'on_hold' THEN
                event := 't9';
              ELSIF OLD.state = 'on_hold' THEN
                event := 't10';
              ELSIF NEW.state = 'resolved' THEN
                event := 't12';
              ELSIF NEW.state = 'appeal' THEN
                event := CASE OLD.state WHEN 'closed' THEN 't16' ELSE 't14' END;
              ELSIF OLD.state = 'appeal' AND NEW.state = 'assigned' THEN
                event := 't17';
              ELSIF OLD.state = 'closed' THEN
                event := 't22';
              END IF;

              IF event IS NOT NULL THEN
                PERFORM messaging.queue_notice(NEW.id, event);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'DROP TRIGGER messaging_case_notice ON cases.cases',
            <<<'SQL'
            CREATE TRIGGER messaging_case_notice AFTER UPDATE OF state, transfer_count ON cases.cases FOR EACH ROW
            EXECUTE FUNCTION messaging.case_notice()
            SQL,
        ]);
    }
};
