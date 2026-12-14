<?php

use App\Database\OwnerMigration;

/*
| Whether the filer may still seal their identity on the case (screen A23
| part b on the citizen site; issue #876; Q159, Q253), so the case page
| offers the form only while citizen.seal_identity would take it:
|
| - citizen.case_takes_identity(case, proof): with the case's proof, one
|   row: open (the case is anonymous, not closed and not tombstoned) and
|   representative (it was filed by a representative, so the person they
|   file for must be named too). It reads only; citizen.seal_identity
|   keeps every rule.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.case_takes_identity(p_case_id uuid, p_proof text)
            RETURNS TABLE (open boolean, representative boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;

              open := c.identity_mode = 'anonymous' AND c.state <> 'closed' AND c.tombstoned_at IS NULL;
              representative := c.filed_by = 'representative';
              RETURN NEXT;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.case_takes_identity(uuid, text) IS 'A23 on the citizen site: whether citizen.seal_identity would take a name for the case, and whether the represented person is needed too (Q253).'",
            'REVOKE EXECUTE ON FUNCTION citizen.case_takes_identity(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_takes_identity(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_takes_identity(uuid, text)',
        ]);
    }
};
