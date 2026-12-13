<?php

use App\Database\OwnerMigration;

/*
| An administrator signs another staff member out everywhere (ASVS V7.4.5;
| issue #836; Q234):
|
| - access.end_staff_sessions(staff, ip): an administrator, with a fresh
|   step-up access.staff_sessions_end, moves the person's
|   sessions_valid_after to now, so every session of theirs ends at its next
|   request (StaffSession::endReason). Not the administrator's own account
|   (they use My sessions), not a disabled account (its sessions have
|   already ended). Their roles, password and second factor stay as they
|   are. Event access.staff_sessions_ended, naming the account and the
|   step-up grant.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION access.end_staff_sessions(p_staff uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              who access.staff_users;
              grant_id uuid;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator ends another person''s sessions' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF actor = p_staff THEN
                RAISE EXCEPTION 'an administrator ends their own other sessions from My sessions' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO who FROM access.staff_users WHERE id = p_staff FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such staff account' USING ERRCODE = 'no_data_found';
              END IF;
              IF who.status <> 'active' THEN
                RAISE EXCEPTION 'this account is already disabled' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              grant_id := access.use_step_up('access.staff_sessions_end', NULL);

              UPDATE access.staff_users SET sessions_valid_after = clock_timestamp() WHERE id = p_staff;

              PERFORM audit.append('staff', actor, 'administrator', 'access.staff_sessions_ended', NULL,
                'access.staff_users:' || p_staff::text,
                jsonb_build_object('step_up_grant_id', grant_id::text),
                p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.end_staff_sessions(uuid, inet) IS 'An administrator signs another active staff member out everywhere, after a step-up (ASVS V7.4.5; issue #836; Q234).'",
            'REVOKE EXECUTE ON FUNCTION access.end_staff_sessions(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.end_staff_sessions(uuid, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.end_staff_sessions(uuid, inet)',
        ]);
    }
};
