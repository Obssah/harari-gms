<?php

use App\Database\OwnerMigration;

/*
| New staff accounts by invitation, part a (ASVS V6.4.1; asvs-mapping.md
| V6.4 "no initial passwords: invitation links valid 24 h … admins cannot
| set a user's password"; ADR-0023 "account creation needs an approver";
| ADR-0033; Q224; issue #793).
|
| - access.account_requests: one administrator asks for an account (a name,
|   a work email address and a reason) after a step-up; a second
|   administrator, never the one who asked, approves or rejects it after
|   their own step-up.
| - Approving makes the account, active with no password, and one
|   invitation: the SHA-256 of a 256-bit token, valid 24 hours, used once.
|   The token and the address are sealed with contact-kek for the sender,
|   like a receipt copy (Q141); nobody else, administrators included, ever
|   sees the link. The sealed fields are wiped once the joiner uses it.
| - access.redeem_invitation(token hash, password hash), for gms_staff and
|   no signed-in person: an unknown, used or expired token, and an account
|   that already has a password or is disabled, all get the same refusal.
|   It sets the password, spends the invitation and is audited.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.account_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 200),
                email text NOT NULL CHECK (char_length(email) <= 254 AND email ~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'),
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                request_step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id),
                decision text CHECK (decision IN ('approved', 'rejected')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                decision_reason text CHECK (char_length(btrim(decision_reason)) BETWEEN 10 AND 2000),
                decide_step_up_id uuid REFERENCES access.step_up_grants (id),
                staff_user_id uuid UNIQUE REFERENCES access.staff_users (id),
                CONSTRAINT account_requests_four_eyes CHECK (decided_by <> requested_by),
                CONSTRAINT account_requests_decision_complete CHECK (
                  (decision IS NULL) = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)
                  AND (decided_at IS NULL) = (decide_step_up_id IS NULL)),
                CONSTRAINT account_requests_approved_has_account CHECK ((decision = 'approved') = (staff_user_id IS NOT NULL)),
                CONSTRAINT account_requests_rejected_has_reason CHECK (decision IS DISTINCT FROM 'rejected' OR decision_reason IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE access.account_requests IS 'D11/D12: a staff account asked for by one administrator and decided by another (ADR-0023, ADR-0033; Q224).'",
            'CREATE UNIQUE INDEX account_requests_one_pending ON access.account_requests (lower(email)) WHERE decision IS NULL',

            <<<'SQL'
            CREATE TABLE access.staff_invitations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                account_request_id uuid NOT NULL REFERENCES access.account_requests (id),
                token_hash text NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                expires_at timestamptz NOT NULL,
                used_at timestamptz,
                wrapped_dek text,
                contact_enc text,
                token_enc text,
                CONSTRAINT staff_invitations_valid_24h CHECK (expires_at = created_at + interval '24 hours'),
                CONSTRAINT staff_invitations_used_in_time CHECK (used_at IS NULL OR used_at < expires_at),
                CONSTRAINT staff_invitations_sealed_together CHECK (
                  (wrapped_dek IS NULL) = (contact_enc IS NULL) AND (contact_enc IS NULL) = (token_enc IS NULL)),
                CONSTRAINT staff_invitations_wiped_when_used CHECK (used_at IS NULL OR wrapped_dek IS NULL)
            )
            SQL,
            "COMMENT ON TABLE access.staff_invitations IS 'A one-use link, valid 24 hours, for a new account to set its own password (ASVS V6.4.1; ADR-0033). Only its SHA-256 is kept; the link is sealed for the sender and wiped once used.'",
            'CREATE INDEX staff_invitations_staff_user_id_idx ON access.staff_invitations (staff_user_id)',

            'ALTER TABLE access.account_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.account_requests FORCE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_invitations ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_invitations FORCE ROW LEVEL SECURITY',
            'CREATE POLICY administrators_read ON access.account_requests FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON access.account_requests TO gms_staff',
            // No runtime role reads the invitations: the token hash and the sealed link stay in the functions.

            <<<'SQL'
            CREATE FUNCTION access.request_account(p_name text, p_email text, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              grant_id uuid;
              made uuid;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator asks for a staff account' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF EXISTS (SELECT 1 FROM access.staff_users s WHERE lower(s.email) = lower(btrim(p_email))) THEN
                RAISE EXCEPTION 'that email address has an account already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              grant_id := access.use_step_up('access.account_request', NULL);

              INSERT INTO access.account_requests (name, email, reason, requested_by, request_step_up_id)
              VALUES (btrim(p_name), btrim(p_email), btrim(p_reason), actor, grant_id)
              RETURNING id INTO made;

              PERFORM audit.append('staff', actor, 'administrator', 'access.account_requested', NULL,
                'access.account_requests:' || made::text, '{}'::jsonb, p_source_ip);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.request_account(text, text, text, inet) IS 'D11: an administrator asks for a staff account, after a step-up (ADR-0033; Q224).'",
            'REVOKE EXECUTE ON FUNCTION access.request_account(text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.request_account(text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.decide_account_request(p_request uuid, p_approve boolean, p_reason text,
                                                          p_token_hash text, p_wrapped_dek text, p_contact_enc text, p_token_enc text,
                                                          p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              req access.account_requests;
              grant_id uuid;
              made uuid;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator decides an account request' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_approve IS NULL OR (NOT p_approve AND (p_reason IS NULL OR btrim(p_reason) = '')) THEN
                RAISE EXCEPTION 'a decision, and a reason to reject' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_approve AND (p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL) THEN
                RAISE EXCEPTION 'an approval needs the invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.account_requests r WHERE r.id = p_request AND r.decision IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such pending account request' USING ERRCODE = 'no_data_found';
              END IF;
              IF actor = req.requested_by THEN
                RAISE EXCEPTION 'a second administrator, not the requester, decides' USING ERRCODE = 'insufficient_privilege';
              END IF;

              grant_id := access.use_step_up('access.account_approve', NULL);

              IF p_approve THEN
                IF EXISTS (SELECT 1 FROM access.staff_users s WHERE lower(s.email) = lower(req.email)) THEN
                  RAISE EXCEPTION 'that email address has an account already' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;

                INSERT INTO access.staff_users (name, email) VALUES (req.name, req.email) RETURNING id INTO made;

                INSERT INTO access.staff_invitations (staff_user_id, account_request_id, token_hash, created_at, expires_at,
                                                      wrapped_dek, contact_enc, token_enc)
                VALUES (made, req.id, p_token_hash, made_at, made_at + interval '24 hours',
                        p_wrapped_dek, p_contact_enc, p_token_enc)
                RETURNING id INTO invited;
              END IF;

              UPDATE access.account_requests
                 SET decision = CASE WHEN p_approve THEN 'approved' ELSE 'rejected' END,
                     decided_by = actor, decided_at = clock_timestamp(), decision_reason = nullif(btrim(p_reason), ''),
                     decide_step_up_id = grant_id, staff_user_id = made
               WHERE id = req.id;

              PERFORM audit.append('staff', actor, 'administrator',
                CASE WHEN p_approve THEN 'access.account_created' ELSE 'access.account_request_rejected' END, NULL,
                'access.account_requests:' || req.id::text,
                jsonb_build_object('staff_user_id', made, 'invitation_id', invited, 'requested_by', req.requested_by),
                p_source_ip);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.decide_account_request(uuid, boolean, text, text, text, text, text, inet) IS 'D11: a second administrator approves (making the account and its 24-hour invitation) or rejects an account request, after a step-up (ADR-0033; Q224).'",
            'REVOKE EXECUTE ON FUNCTION access.decide_account_request(uuid, boolean, text, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.decide_account_request(uuid, boolean, text, text, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.redeem_invitation(p_token_hash text, p_password_hash text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              inv access.staff_invitations;
            BEGIN
              IF p_password_hash IS NULL OR p_password_hash NOT LIKE '$argon2id$%' THEN
                RAISE EXCEPTION 'an Argon2id password hash' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT i.* INTO inv
                FROM access.staff_invitations i
                JOIN access.staff_users s ON s.id = i.staff_user_id
               WHERE i.token_hash = p_token_hash
                 AND i.used_at IS NULL
                 AND i.expires_at > clock_timestamp()
                 AND s.status = 'active'
                 AND s.password_hash IS NULL
               FOR UPDATE OF i;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'this invitation link cannot be used' USING ERRCODE = 'no_data_found';
              END IF;

              UPDATE access.staff_users SET password_hash = p_password_hash, updated_at = now() WHERE id = inv.staff_user_id;
              UPDATE access.staff_invitations
                 SET used_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL
               WHERE id = inv.id;

              PERFORM audit.append('staff', inv.staff_user_id, NULL, 'auth.invitation_used', NULL,
                'access.staff_users:' || inv.staff_user_id::text,
                jsonb_build_object('invitation_id', inv.id), p_source_ip);

              RETURN inv.staff_user_id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.redeem_invitation(text, text, inet) IS 'V6.4.1: the joiner sets their own password with a one-use invitation valid 24 hours; every failure looks the same (ADR-0033; Q224).'",
            'REVOKE EXECUTE ON FUNCTION access.redeem_invitation(text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.redeem_invitation(text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.redeem_invitation(text, text, inet)',
            'DROP FUNCTION access.decide_account_request(uuid, boolean, text, text, text, text, text, inet)',
            'DROP FUNCTION access.request_account(text, text, text, inet)',
            'DROP TABLE access.staff_invitations',
            'DROP TABLE access.account_requests',
        ]);
    }
};
