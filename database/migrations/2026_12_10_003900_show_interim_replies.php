<?php

use App\Database\OwnerMigration;

/*
| The citizen hears of an interim reply (issue #162; sla-escalation.md
| §3.3; notifications.md §4; screen A17). Module M4, Lane 2.
|
| - Sending an interim reply queues a content-free notice (event
|   interim_reply) on the citizen's chosen channels.
| - citizen.case_view returns the latest interim reply on the running
|   resolution clock of the shown case: its reason code, explanation,
|   explanation language and new expected date. Nothing once the clock
|   stops: a decision, a closure or a merge stops it.
| - expected_by still moves only with an approved extension (Q56).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION sla.interim_reply_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM messaging.queue_notice(NEW.case_id, 'interim_reply');
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.interim_reply_notice() FROM PUBLIC',
            'CREATE TRIGGER sla_interim_reply_notice AFTER INSERT ON sla.interim_replies FOR EACH ROW EXECUTE FUNCTION sla.interim_reply_notice()',

            'DROP FUNCTION citizen.case_view(uuid, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz, expected_by date,
                           interim_reason text, interim_explanation text, interim_language text, interim_new_date date)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
              k sla.case_clocks;
              r sla.interim_replies;
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              shown := c;
              IF c.closure_reason = 'merged' THEN
                SELECT * INTO shown FROM cases.cases WHERE id = c.primary_case_id;
              END IF;

              SELECT * INTO k FROM sla.case_clocks
                WHERE case_id = shown.id AND kind = 'resolution' AND stopped_at IS NULL;
              -- The latest: the one waiting for approval (at most one per
              -- clock), else the one with the newest extension.
              SELECT * INTO r FROM sla.interim_replies i
                WHERE i.clock_id = k.id
                ORDER BY (SELECT x.seq FROM sla.extensions x WHERE x.interim_reply_id = i.id) DESC NULLS FIRST
                LIMIT 1;

              RETURN QUERY SELECT
                c.reference,
                cases.public_stage(shown.state),
                CASE shown.state
                  WHEN 'awaiting_citizen' THEN 'information_needed'
                  WHEN 'on_hold' THEN 'paused'
                END,
                shown.closure_reason,
                shown.state_changed_at,
                CASE WHEN k.id IS NOT NULL THEN sla.local_day(sla.clock_due_at(k, now())) END,
                r.reason_code,
                r.explanation,
                r.explanation_language,
                r.new_due_date;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_view(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER sla_interim_reply_notice ON sla.interim_replies',
            'DROP FUNCTION sla.interim_reply_notice()',

            'DROP FUNCTION citizen.case_view(uuid, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz, expected_by date)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              shown := c;
              IF c.closure_reason = 'merged' THEN
                SELECT * INTO shown FROM cases.cases WHERE id = c.primary_case_id;
              END IF;

              RETURN QUERY SELECT
                c.reference,
                cases.public_stage(shown.state),
                CASE shown.state
                  WHEN 'awaiting_citizen' THEN 'information_needed'
                  WHEN 'on_hold' THEN 'paused'
                END,
                shown.closure_reason,
                shown.state_changed_at,
                (SELECT sla.local_day(sla.clock_due_at(k, now())) FROM sla.case_clocks k
                 WHERE k.case_id = shown.id AND k.kind = 'resolution' AND k.stopped_at IS NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_view(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text) TO gms_citizen',
        ]);
    }
};
