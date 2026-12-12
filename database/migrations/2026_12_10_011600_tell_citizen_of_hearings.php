<?php

use App\Database\OwnerMigration;

/*
| The citizen hears of a hearing (issue #348; notifications.md §4;
| screen-index.md C05e, A17; Q128, Q134). Module M5, Lane 1.
|
| - A hearing added to a case queues the content-free notice (event
|   hearing_set) on the citizen's chosen channels; cancelling an open one
|   queues hearing_cancelled. A hearing marked done, a plain task and a
|   field visit queue nothing.
| - citizen.case_hearings(case, proof): the case's hearings, soonest
|   first, for whoever holds the case proof: when each starts (Addis
|   Ababa time), where, and whether it is planned, held or cancelled.
|   Never the title, the outcome or who runs it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.hearing_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'INSERT' THEN
                PERFORM messaging.queue_notice(NEW.case_id, 'hearing_set');
              ELSIF OLD.status = 'open' AND NEW.status = 'cancelled' THEN
                PERFORM messaging.queue_notice(NEW.case_id, 'hearing_cancelled');
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.hearing_notice() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER tasks_hearing_notice AFTER INSERT OR UPDATE OF status ON cases.tasks
            FOR EACH ROW WHEN (NEW.kind = 'hearing') EXECUTE FUNCTION cases.hearing_notice()
            SQL,

            <<<'SQL'
            CREATE FUNCTION citizen.case_hearings(p_case_id uuid, p_proof text)
            RETURNS TABLE (id uuid, starts_at text, place text, status text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN QUERY
                SELECT t.id,
                       to_char(t.starts_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD"T"HH24:MI:SS"+03:00"'),
                       t.place,
                       CASE t.status WHEN 'open' THEN 'planned' WHEN 'done' THEN 'held' ELSE 'cancelled' END
                FROM cases.tasks t
                WHERE t.case_id = p_case_id AND t.kind = 'hearing'
                ORDER BY t.starts_at, t.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.case_hearings(uuid, text) IS 'C05e, A17: the hearings of a case for the holder of its proof: when, where and whether planned, held or cancelled; never the title, outcome or staff (Q134).'",
            'REVOKE EXECUTE ON FUNCTION citizen.case_hearings(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_hearings(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_hearings(uuid, text)',
            'DROP TRIGGER tasks_hearing_notice ON cases.tasks',
            'DROP FUNCTION cases.hearing_notice()',
        ]);
    }
};
