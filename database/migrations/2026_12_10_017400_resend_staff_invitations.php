<?php

use App\Database\OwnerMigration;

/*
| New staff accounts by invitation, part c: what became of each
| invitation, and a resend (ADR-0033; Q227; issue #799).
|
| - access.staff_invitation_states(), for an active administrator: the
|   state of each approved request's newest invitation (waiting, sent,
|   used, expired or given up) and when it expires. No token, no address.
| - access.resend_invitation(request, ...), for an active administrator
|   with a fresh step-up (access.invitation_resend): a new 24-hour
|   invitation for an approved request whose account is active and has no
|   password, once the newest invitation can no longer be used (expired
|   or given up). The address is the one two administrators approved; it
|   cannot be changed here. The sender then e-mails it as in part b.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION access.staff_invitation_states()
            RETURNS TABLE (account_request_id uuid, state text, expires_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator reads the invitations' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
              SELECT DISTINCT ON (i.account_request_id) i.account_request_id,
                     CASE
                       WHEN i.used_at IS NOT NULL THEN 'used'
                       WHEN i.given_up_at IS NOT NULL THEN 'given_up'
                       WHEN i.expires_at <= clock_timestamp() THEN 'expired'
                       WHEN i.sent_at IS NOT NULL THEN 'sent'
                       ELSE 'waiting'
                     END,
                     i.expires_at
                FROM access.staff_invitations i
               ORDER BY i.account_request_id, i.created_at DESC, i.id DESC;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.staff_invitation_states() IS 'D11: the state of each approved account request''s newest invitation, for administrators; no token and no address (ADR-0033; Q227).'",
            'REVOKE EXECUTE ON FUNCTION access.staff_invitation_states() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.staff_invitation_states() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.resend_invitation(p_request uuid, p_token_hash text, p_wrapped_dek text, p_contact_enc text,
                                                     p_token_enc text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              req access.account_requests;
              account access.staff_users;
              newest access.staff_invitations;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator resends an invitation' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_request IS NULL OR p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL THEN
                RAISE EXCEPTION 'a resend needs the request and the new invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.account_requests r WHERE r.id = p_request AND r.decision = 'approved' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such approved account request' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.id = req.staff_user_id FOR UPDATE;
              IF account.status <> 'active' OR account.password_hash IS NOT NULL THEN
                RAISE EXCEPTION 'the account is disabled or has its password already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT * INTO newest FROM access.staff_invitations i
               WHERE i.account_request_id = req.id
               ORDER BY i.created_at DESC, i.id DESC
               LIMIT 1
               FOR UPDATE;
              IF FOUND AND newest.used_at IS NULL AND newest.given_up_at IS NULL AND newest.expires_at > made_at THEN
                RAISE EXCEPTION 'the invitation can still be used' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM access.use_step_up('access.invitation_resend', NULL);

              INSERT INTO access.staff_invitations (staff_user_id, account_request_id, token_hash, created_at, expires_at,
                                                    wrapped_dek, contact_enc, token_enc)
              VALUES (account.id, req.id, p_token_hash, made_at, made_at + interval '24 hours',
                      p_wrapped_dek, p_contact_enc, p_token_enc)
              RETURNING id INTO invited;

              PERFORM audit.append('staff', actor, 'administrator', 'access.invitation_resent', NULL,
                'access.staff_invitations:' || invited::text,
                jsonb_build_object('account_request_id', req.id, 'staff_user_id', account.id, 'replaces', newest.id),
                p_source_ip);

              RETURN invited;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.resend_invitation(uuid, text, text, text, text, inet) IS 'D11: a new 24-hour invitation to the approved address, once the last one has expired or been given up, after a step-up (ADR-0033; Q227).'",
            'REVOKE EXECUTE ON FUNCTION access.resend_invitation(uuid, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.resend_invitation(uuid, text, text, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.resend_invitation(uuid, text, text, text, text, inet)',
            'DROP FUNCTION access.staff_invitation_states()',
        ]);
    }
};
