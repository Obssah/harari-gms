<?php

use App\Database\OwnerMigration;

/*
| Until when the filer may still choose retaliation check-ins (screen A24
| on the citizen site; issue #870; Q124, Q250), so the case page offers
| the choice only while citizen.choose_retaliation_checkins would take it:
|
| - citizen.retaliation_checkins_until(case, proof): with the case's proof,
|   the last Addis Ababa day the filer may choose check-ins (30 days after
|   the day the case closed), or NULL when the case is not closed, was
|   closed by a merge, already has its check-ins, or that day has passed.
|   It reads only; citizen.choose_retaliation_checkins keeps every rule.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.retaliation_checkins_until(p_case_id uuid, p_proof text)
            RETURNS date
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              last_day date;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;

              IF c.state <> 'closed' OR c.closure_reason = 'merged'
                 OR EXISTS (SELECT 1 FROM cases.retaliation_checkins r WHERE r.case_id = c.id) THEN
                RETURN NULL;
              END IF;

              last_day := sla.local_day(c.closed_at) + 30;
              RETURN CASE WHEN sla.local_day(clock_timestamp()) <= last_day THEN last_day END;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.retaliation_checkins_until(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.retaliation_checkins_until(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.retaliation_checkins_until(uuid, text)',
        ]);
    }
};
