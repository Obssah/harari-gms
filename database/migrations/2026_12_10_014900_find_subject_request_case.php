<?php

use App\Database\OwnerMigration;

/*
| Finding the case a data-subject request names (screen C21; issue #560;
| Q120; Q171). Module M8, Lane 1.
|
| - The DPO cannot see cases (#319), so the C21 page could not turn the
|   reference a requester gives into the case id that
|   audit.record_subject_request takes.
| - audit.subject_request_case_id(reference) returns the id of the case
|   with that reference, any letter case and spaces trimmed, or NULL. It
|   is for the DPO in force only (42501 otherwise), like the functions
|   that keep the register. It shows only whether a reference exists,
|   which recording a request with that case already shows; it is not
|   audited.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION audit.subject_request_case_id(p_reference text) RETURNS uuid
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO keeps the register of data-subject requests' USING ERRCODE = '42501';
              END IF;

              RETURN (SELECT c.id FROM cases.cases c WHERE c.reference = upper(btrim(p_reference)));
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.subject_request_case_id(text) IS 'C21: the id of the case with a reference, for the DPO recording a data-subject request (Q171).'",
            'REVOKE EXECUTE ON FUNCTION audit.subject_request_case_id(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.subject_request_case_id(text) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run(['DROP FUNCTION audit.subject_request_case_id(text)']);
    }
};
