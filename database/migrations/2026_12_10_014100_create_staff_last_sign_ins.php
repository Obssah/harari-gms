<?php

use App\Database\OwnerMigration;

/*
| The last sign-in of each staff account on D11 (issue #448;
| staff-console-map.md §5: "last sign-in (from the audit log, not a
| column)"; Q163). Module M1, Lane 1.
|
| - audit.events_sign_in_idx: a partial index on the auth.signed_in
|   events, by person and time, so the newest is one index step each.
| - access.staff_last_sign_ins(), for gms_staff: every staff account with
|   the time of its newest auth.signed_in event, or NULL when it never
|   signed in. Only an active administrator may call it; anyone else gets
|   insufficient_privilege. It returns no source address, no factor and
|   no other event. It runs as SECURITY DEFINER because an administrator
|   reads only their own events through audit.events' policy.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "CREATE INDEX events_sign_in_idx ON audit.events (actor_ref, occurred_at DESC) WHERE action = 'auth.signed_in'",

            <<<'SQL'
            CREATE FUNCTION access.staff_last_sign_ins()
            RETURNS TABLE (staff_user_id uuid, signed_in_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator sees when staff last signed in' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
                SELECT s.id,
                       (SELECT max(e.occurred_at) FROM audit.events e
                        WHERE e.actor_ref = s.id AND e.actor_kind = 'staff' AND e.action = 'auth.signed_in')
                FROM access.staff_users s
                ORDER BY s.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.staff_last_sign_ins() IS 'D11: each staff account with its newest auth.signed_in time, for administrators only (Q163).'",
            'REVOKE EXECUTE ON FUNCTION access.staff_last_sign_ins() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.staff_last_sign_ins() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.staff_last_sign_ins()',
            'DROP INDEX audit.events_sign_in_idx',
        ]);
    }
};
