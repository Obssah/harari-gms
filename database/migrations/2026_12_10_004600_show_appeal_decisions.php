<?php

use App\Database\OwnerMigration;

/*
| The citizen sees the appeal decision (issue #178; domain-model.md T17,
| T18; screen A17). Module M3, Lane 2.
|
| citizen.case_view also returns the decision on the filer's own appeal
| once it is recorded (#176): upheld or dismissed, the written reasons and
| their language, and the local date of the decision. Nothing while the
| appeal is under review, and never the appellate officer.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_view(uuid, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz, expected_by date,
                           interim_reason text, interim_explanation text, interim_language text, interim_new_date date,
                           appeal_decision text, appeal_reasons text, appeal_reasons_language text, appeal_decided_on date)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              shown cases.cases;
              k sla.case_clocks;
              r sla.interim_replies;
              a cases.appeals;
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
              -- The filer's own appeal, once decided (issue #176). Never the officer.
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id AND decided_at IS NOT NULL;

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
                r.new_due_date,
                a.decision,
                a.decision_reasons,
                CASE WHEN a.decision_reasons IS NOT NULL THEN a.decision_language END,
                sla.local_day(a.decided_at);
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
};
