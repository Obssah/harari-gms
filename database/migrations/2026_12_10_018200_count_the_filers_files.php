<?php

use App\Database\OwnerMigration;

/*
| How many files the filer has added to their case (screen A12 on the
| citizen site; issue #868; Q249), so the case page can say "1 of 3" and
| stop offering the form once the case holds the most files a citizen can
| add:
|
| - citizen.case_files(case, proof): with the case's proof, the number of
|   files the filer has added (items whose "uploaded" custody event is a
|   citizen's), evidence.citizen_file_cap(), and whether the case still
|   takes files (not closed). Never names, types, sizes or scan results:
|   whoever holds the receipt and PIN learns only the count. It reads only;
|   citizen.add_evidence keeps every rule.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.case_files(p_case_id uuid, p_proof text)
            RETURNS TABLE (added integer, cap integer, open boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              RETURN QUERY SELECT
                (SELECT count(*)::integer FROM evidence.evidence_items e
                 WHERE e.case_id = p_case_id
                   AND EXISTS (SELECT 1 FROM evidence.custody_events k
                               WHERE k.evidence_id = e.id AND k.event = 'uploaded' AND k.actor_kind = 'citizen')),
                evidence.citizen_file_cap(),
                c.state <> 'closed'
              FROM cases.cases c WHERE c.id = p_case_id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_files(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_files(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_files(uuid, text)',
        ]);
    }
};
