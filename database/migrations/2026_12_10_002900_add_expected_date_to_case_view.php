<?php

use App\Database\OwnerMigration;

/*
| The citizen's expected decision date (issue #129; sla-escalation.md §8;
| screen A17). Module M4, Lane 2.
|
| citizen.case_view also returns expected_by: the local date of the
| running resolution clock's deadline, with pauses and approved extensions.
| An open pause counts as if it ended now, so the date never shows as
| passed while the case waits on the citizen. A merged case shows its
| primary case's date. NULL when no resolution clock runs.
|
| The citizen never sees SLA health, escalation levels or who was alerted.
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

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_view(uuid, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.case_view(p_case_id uuid, p_proof text)
            RETURNS TABLE (reference text, public_stage text, public_note text, closure_reason text, stage_since timestamptz)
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
                shown.state_changed_at;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_view(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_view(uuid, text) TO gms_citizen',
        ]);
    }
};
