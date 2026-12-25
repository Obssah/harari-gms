<?php

use App\Database\OwnerMigration;

/*
| Whether the filer's number was ever proved, for the officer who sees it
| (issue #1141; ADR-0046; threat model §21; Q150, Q302).
|
| While SMS is not connected, a citizen makes an account with a phone
| number that nobody proves (2026_12_10_020100). The officer on an
| identified case sees that number, and may call it. So
| cases.identified_filer now also answers phone_proved: whether an SMS
| code ever proved the number (identity.citizen_accounts.phone_verified_at).
| Who may look, and the audit event, are as 2026_12_10_013000 made them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The columns it returns change, so it is made again, not replaced.
            'DROP FUNCTION cases.identified_filer(uuid, inet)',
            self::identifiedFiler('phone_enc text, display_name_enc text, phone_proved boolean', 'a.phone_enc, a.display_name_enc, a.phone_verified_at IS NOT NULL'),
            'REVOKE EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            // As 2026_12_10_013000 made it.
            'DROP FUNCTION cases.identified_filer(uuid, inet)',
            self::identifiedFiler('phone_enc text, display_name_enc text', 'a.phone_enc, a.display_name_enc'),
            'REVOKE EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.identified_filer(uuid, inet) TO gms_staff',
        ]);
    }

    /**
     * cases.identified_filer. Its body is the same in both directions but
     * for the columns it returns and what it selects for them, which take
     * the place of the two marks. Both are literals of this file.
     */
    private static function identifiedFiler(string $columns, string $selected): string
    {
        $function = <<<'SQL'
            CREATE FUNCTION cases.identified_filer(p_case_id uuid, p_source_ip inet)
            RETURNS TABLE (-- the columns --)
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
              RETURN QUERY SELECT -- the selected --;
            END
            $$
            SQL;

        return str_replace(['-- the columns --', '-- the selected --'], [$columns, $selected], $function);
    }
};
