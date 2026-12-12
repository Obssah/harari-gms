<?php

use App\Database\OwnerMigration;

/*
| The identified filer, for the assigned officer only (issue #382; domain
| model §4.1; Q150).
|
| - cases.identified_filer(case, source IP), for gms_staff: the sealed phone
|   number and name of an identified case's account, only to the officer on
|   the case's open assignment, acting as case officer or independent-queue
|   handler, who sees the case. An excluded official never sees the case,
|   so never the filer. Any other case gives no row. Every read is audited
|   (identified_filer.viewed), without the number or name.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.identified_filer(p_case_id uuid, p_source_ip inet)
            RETURNS TABLE (phone_enc text, display_name_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              staff_role text := sla.staff_acts_as(ARRAY['case_officer', 'independent_queue_handler']);
              c cases.cases;
              a identity.citizen_accounts;
            BEGIN
              IF staff IS NULL THEN
                RAISE EXCEPTION 'sign in first' USING ERRCODE = 'insufficient_privilege';
              END IF;
              c := sla.visible_case(p_case_id);
              IF c.identity_mode IS DISTINCT FROM 'identified' THEN
                RETURN;
              END IF;
              IF staff_role IS NULL OR NOT EXISTS (
                   SELECT 1 FROM cases.assignments s
                   WHERE s.case_id = c.id AND s.ended_at IS NULL AND s.officer_id = staff) THEN
                RAISE EXCEPTION 'only the assigned officer sees the filer' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO a FROM identity.citizen_accounts WHERE id = c.filer_ref;
              PERFORM audit.append('staff', staff, staff_role, 'identified_filer.viewed', c.id,
                'cases.cases:' || c.id::text, '{}'::jsonb, p_source_ip);
              RETURN QUERY SELECT a.phone_enc, a.display_name_enc;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.identified_filer(uuid, inet)',
        ]);
    }
};
