<?php

use App\Database\OwnerMigration;

/*
| Step-up grants (ADR-0023; data-model.md §3.7; staff-console-map.md C01b).
|
| A fresh TOTP code buys one grant: one named action, on one case or on
| none, for 5 minutes, used once. The application checks the code (the
| database cannot), then calls access.record_step_up() in the same
| transaction as the audit event. A sensitive action spends the grant with
| access.use_step_up(), which returns its id for any row that must point
| at it (for example an unseal approval, data-model.md §3.2).
|
| What this protects against: a stolen or unattended session, which has no
| authenticator app. It does not stop someone who can run SQL as gms_staff,
| who could call record_step_up() directly; that is the job of the network
| zones, RLS and the audit chain (threat model §6.2).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.step_up_grants (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                action text NOT NULL CHECK (action ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'),
                case_id uuid,
                granted_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                used_at timestamptz,
                CONSTRAINT step_up_grants_five_minutes CHECK (expires_at = granted_at + interval '5 minutes'),
                CONSTRAINT step_up_grants_used_in_time CHECK (used_at IS NULL OR (used_at >= granted_at AND used_at <= expires_at))
            )
            SQL,
            "COMMENT ON TABLE access.step_up_grants IS 'One fresh TOTP code = one action, on one case or none, for 5 minutes, used once (ADR-0023).'",
            'CREATE INDEX step_up_grants_staff_user_id_idx ON access.step_up_grants (staff_user_id, action)',
            'ALTER TABLE access.step_up_grants ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.step_up_grants FORCE ROW LEVEL SECURITY',
            'CREATE POLICY own_grants ON access.step_up_grants FOR SELECT TO gms_staff USING (staff_user_id = access.current_staff_id())',
            'GRANT SELECT ON access.step_up_grants TO gms_staff',

            // For the signed-in person only; the times come from the clock.
            <<<'SQL'
            CREATE FUNCTION access.record_step_up(p_action text, p_case_id uuid) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              granted timestamptz := clock_timestamp();
              grant_id uuid;
            BEGIN
              IF staff IS NULL THEN
                RAISE EXCEPTION 'step-up needs a signed-in staff member' USING ERRCODE = 'insufficient_privilege';
              END IF;

              INSERT INTO access.step_up_grants (staff_user_id, action, case_id, granted_at, expires_at)
              VALUES (staff, p_action, p_case_id, granted, granted + interval '5 minutes')
              RETURNING id INTO grant_id;

              RETURN grant_id;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION access.record_step_up(text, uuid) TO gms_staff',

            // Spends the newest unused, unexpired grant of the signed-in
            // person for exactly this action and case.
            <<<'SQL'
            CREATE FUNCTION access.use_step_up(p_action text, p_case_id uuid) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              grant_id uuid;
            BEGIN
              SELECT g.id INTO grant_id
              FROM access.step_up_grants g
              WHERE g.staff_user_id = access.current_staff_id()
                AND g.action = p_action
                AND g.case_id IS NOT DISTINCT FROM p_case_id
                AND g.used_at IS NULL
                AND clock_timestamp() <= g.expires_at
              ORDER BY g.granted_at DESC
              LIMIT 1
              FOR UPDATE;

              IF grant_id IS NULL THEN
                RAISE EXCEPTION 'step-up required for %', p_action USING ERRCODE = 'insufficient_privilege';
              END IF;

              UPDATE access.step_up_grants SET used_at = clock_timestamp() WHERE id = grant_id;

              RETURN grant_id;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION access.use_step_up(text, uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.use_step_up(text, uuid)',
            'DROP FUNCTION access.record_step_up(text, uuid)',
            'DROP TABLE access.step_up_grants',
        ]);
    }
};
