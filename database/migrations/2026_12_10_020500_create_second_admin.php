<?php

use App\Database\OwnerMigration;

/*
| A one-time second administrator (issue #1157; ADR-0047; Q301). Every role,
| staff account and sign-in reset needs a second administrator to decide it
| (Q92), so an installation with one administrator is stuck. The way out,
| once:
|
| - The one administrator asks for the new account in D12, as for anyone,
|   after their own step-up (access.request_account).
| - The operator runs `php artisan gms:second-admin` with the migrator's
|   settings. access.approve_second_admin decides that request with the
|   disabled "GMS installation" account as the second person (as
|   access.create_first_admin grants the first role, ADR-0032), makes the
|   account and its sealed 24-hour invitation, and gives it the role
|   administrator for the region: granted by the administrator who asked,
|   approved by the installation account.
| - It works only while exactly one administrator is active, and once ever:
|   a unique index allows one request decided by the installation account.
|
| access.account_requests gains decided_by_installation; the decision check
| allows that one decision without a step-up, as no person made it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE access.account_requests ADD COLUMN decided_by_installation boolean NOT NULL DEFAULT false',
            "COMMENT ON COLUMN access.account_requests.decided_by_installation IS 'The one request decided by the disabled installation account, with gms:second-admin, when only one administrator existed (ADR-0047; Q301).'",
            'ALTER TABLE access.account_requests DROP CONSTRAINT account_requests_decision_complete',
            <<<'SQL'
            ALTER TABLE access.account_requests ADD CONSTRAINT account_requests_decision_complete CHECK (
              (decision IS NULL) = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)
              AND (decide_step_up_id IS NOT NULL) = (decided_at IS NOT NULL AND NOT decided_by_installation))
            SQL,
            "ALTER TABLE access.account_requests ADD CONSTRAINT account_requests_installation_approves CHECK (NOT decided_by_installation OR decision = 'approved')",
            'CREATE UNIQUE INDEX account_requests_installation_once ON access.account_requests ((true)) WHERE decided_by_installation',

            <<<'SQL'
            CREATE FUNCTION access.sole_administrator() RETURNS uuid
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE WHEN count(DISTINCT s.id) = 1 THEN min(s.id::text)::uuid END
              FROM access.staff_users s
              JOIN access.role_assignments a ON a.staff_user_id = s.id
              WHERE a.role = 'administrator'
                AND s.status = 'active'
                AND a.valid_from <= now()
                AND (a.valid_to IS NULL OR a.valid_to > now())
            $$
            SQL,
            "COMMENT ON FUNCTION access.sole_administrator() IS 'The one active administrator, or NULL when there are none or several (ADR-0047). Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.sole_administrator() FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION access.second_admin_requests()
            RETURNS TABLE (id uuid, name text, email text, requested_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.id, r.name, r.email, r.requested_at
              FROM access.account_requests r
              WHERE r.decision IS NULL
                AND r.requested_by = access.sole_administrator()
              ORDER BY r.requested_at, r.id
            $$
            SQL,
            "COMMENT ON FUNCTION access.second_admin_requests() IS 'The pending account requests of the one active administrator, for gms:second-admin to name (ADR-0047). Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.second_admin_requests() FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION access.approve_second_admin(p_request uuid, p_token_hash text, p_wrapped_dek text, p_contact_enc text, p_token_enc text)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              installer uuid;
              sole uuid;
              req access.account_requests;
              made uuid;
              invited uuid;
              assigned uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              -- Two runs at the same time: the second waits, then finds the first's administrator.
              LOCK TABLE access.staff_users IN SHARE ROW EXCLUSIVE MODE;

              IF EXISTS (SELECT 1 FROM access.account_requests r WHERE r.decided_by_installation) THEN
                RAISE EXCEPTION 'the second administrator was made already: it is made once'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT s.id INTO installer FROM access.staff_users s
               WHERE s.email = 'installation@gms.invalid' AND s.status = 'disabled' AND s.password_hash IS NULL;
              IF installer IS NULL THEN
                RAISE EXCEPTION 'no installation account: make the first administrator with gms:first-admin'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              sole := access.sole_administrator();
              IF sole IS NULL THEN
                RAISE EXCEPTION 'only while exactly one administrator is active'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$'
                 OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL THEN
                RAISE EXCEPTION 'the sealed invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.account_requests r WHERE r.id = p_request AND r.decision IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such pending account request' USING ERRCODE = 'no_data_found';
              END IF;
              IF req.requested_by <> sole THEN
                RAISE EXCEPTION 'the request must be the one administrator''s own'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF EXISTS (SELECT 1 FROM access.staff_users s WHERE lower(s.email) = lower(req.email)) THEN
                RAISE EXCEPTION 'that email address has an account already'
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO access.staff_users (name, email) VALUES (req.name, req.email) RETURNING id INTO made;

              INSERT INTO access.staff_invitations (staff_user_id, account_request_id, token_hash, created_at, expires_at,
                                                    wrapped_dek, contact_enc, token_enc)
              VALUES (made, req.id, p_token_hash, made_at, made_at + interval '24 hours',
                      p_wrapped_dek, p_contact_enc, p_token_enc)
              RETURNING id INTO invited;

              UPDATE access.account_requests
                 SET decision = 'approved', decided_by = installer, decided_at = made_at,
                     decision_reason = 'One-time second administrator, gms:second-admin (ADR-0047).',
                     decided_by_installation = true, staff_user_id = made
               WHERE id = req.id;

              INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
              VALUES (made, 'administrator', 'region', sole, installer, made_at)
              RETURNING id INTO assigned;
              PERFORM access.refresh_staff_scopes(made);

              PERFORM audit.append('system', NULL, NULL, 'access.second_admin_created', NULL,
                'access.staff_users:' || made::text,
                jsonb_build_object('account_request_id', req.id, 'requested_by', sole, 'assignment_id', assigned,
                                   'invitation_id', invited, 'installation_account', installer),
                NULL);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.approve_second_admin(uuid, text, text, text, text) IS 'The one-time second administrator: decides the one administrator''s own account request with the installation account, makes the account, its invitation and the role administrator (ADR-0047; Q301). Owner only.'",
            'REVOKE EXECUTE ON FUNCTION access.approve_second_admin(uuid, text, text, text, text) FROM PUBLIC',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.approve_second_admin(uuid, text, text, text, text)',
            'DROP FUNCTION access.second_admin_requests()',
            'DROP FUNCTION access.sole_administrator()',
            'DROP INDEX access.account_requests_installation_once',
            'ALTER TABLE access.account_requests DROP CONSTRAINT account_requests_installation_approves',
            'ALTER TABLE access.account_requests DROP CONSTRAINT account_requests_decision_complete',
            <<<'SQL'
            ALTER TABLE access.account_requests ADD CONSTRAINT account_requests_decision_complete CHECK (
              (decision IS NULL) = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)
              AND (decided_at IS NULL) = (decide_step_up_id IS NULL))
            SQL,
            'ALTER TABLE access.account_requests DROP COLUMN decided_by_installation',
        ]);
    }
};
