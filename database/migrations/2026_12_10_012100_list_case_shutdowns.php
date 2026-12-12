<?php

use App\Database\OwnerMigration;

/*
| The citizen sees the network shutdowns that paused their case's time
| limits (issue #358; sla-escalation.md §7.5, §8; Q25, Q139). Module M4,
| Lane 1.
|
| - citizen.case_shutdowns(case, proof), for whoever holds the case proof:
|   each declared shutdown that overlaps the case's life (from filing to
|   closing, or to now), oldest first: when it started and ended (null
|   while it goes on), in Addis Ababa time, its kind and the key of its
|   public note. Never who declared or ended it, nor the staff reason.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.case_shutdowns(p_case_id uuid, p_proof text)
            RETURNS TABLE (started_at text, ended_at text, kind text, note_key text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN QUERY
                SELECT to_char(s.started_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD"T"HH24:MI:SS"+03:00"'),
                       to_char(s.ended_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD"T"HH24:MI:SS"+03:00"'),
                       s.kind, s.public_note_key
                FROM sla.shutdown_declarations s
                JOIN cases.cases c ON c.id = p_case_id
                WHERE s.started_at < coalesce(c.closed_at, clock_timestamp())
                  AND coalesce(s.ended_at, 'infinity') > c.created_at
                ORDER BY s.started_at, s.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_shutdowns(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_shutdowns(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_shutdowns(uuid, text)',
        ]);
    }
};
