<?php

use App\Database\OwnerMigration;

/*
| The staff notification centre's "seen until" mark (issue #172; Q58;
| notifications.md §6). Module M5, Lane 2.
|
| - The centre's items come from the case records (escalation alerts,
|   assignments, information requests, holds), so nothing is stored per
|   notice. App\Actions\Messaging\ListStaffNotices reads them in the
|   staff RLS context.
| - access.staff_notice_reads: one mark per person. An item is unread
|   when it happened after the mark. Staff read only their own row and
|   change it only through access.mark_notices_seen(), which sets it to
|   now() for the signed-in person and never moves it back.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.staff_notice_reads (
                staff_user_id uuid PRIMARY KEY REFERENCES access.staff_users (id),
                seen_until timestamptz NOT NULL
            )
            SQL,
            "COMMENT ON TABLE access.staff_notice_reads IS 'When each person last opened the staff notification centre (notifications.md §6; Q58). Items after it are unread.'",
            'ALTER TABLE access.staff_notice_reads ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_notice_reads FORCE ROW LEVEL SECURITY',
            'CREATE POLICY own_mark ON access.staff_notice_reads FOR SELECT TO gms_staff USING (staff_user_id = access.current_staff_id())',
            'GRANT SELECT ON access.staff_notice_reads TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.mark_notices_seen() RETURNS timestamptz
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              me uuid := access.current_staff_id();
              mark timestamptz;
            BEGIN
              IF me IS NULL THEN
                RAISE EXCEPTION 'no signed-in staff member' USING ERRCODE = '42501';
              END IF;
              INSERT INTO access.staff_notice_reads AS r (staff_user_id, seen_until) VALUES (me, now())
              ON CONFLICT (staff_user_id) DO UPDATE SET seen_until = greatest(r.seen_until, EXCLUDED.seen_until)
              RETURNING r.seen_until INTO mark;
              RETURN mark;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION access.mark_notices_seen() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.mark_notices_seen() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.mark_notices_seen()',
            'DROP TABLE access.staff_notice_reads',
        ]);
    }
};
