<?php

use App\Database\OwnerMigration;

/*
| A staff member's sign-in reset, part c: what became of the reset's
| invitation, and a resend (ADR-0034; issue #807), as for new accounts
| (Q227; issue #799):
|
| - access.factor_reset_invitation_states(): for each approved reset, its
|   newest invitation's state (waiting, sent, used, expired, given_up) and
|   when it expires. Administrators only; no token and no address.
| - access.resend_reset_invitation(reset, token_hash, sealed copy, ip): an
|   administrator, with the step-up access.reset_invitation_resend, makes a
|   new invitation valid 24 hours for an approved reset, once the account's
|   newest invitation can no longer be used (expired or given up), while the
|   account is active with no password. Event access.invitation_resent,
|   naming the reset and the invitation it replaces, never the address or
|   the token.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION access.factor_reset_invitation_states()
            RETURNS TABLE (factor_reset_id uuid, state text, expires_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator reads the invitations' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
              SELECT DISTINCT ON (i.factor_reset_id) i.factor_reset_id,
                     CASE
                       WHEN i.used_at IS NOT NULL THEN 'used'
                       WHEN i.given_up_at IS NOT NULL THEN 'given_up'
                       WHEN i.expires_at <= clock_timestamp() THEN 'expired'
                       WHEN i.sent_at IS NOT NULL THEN 'sent'
                       ELSE 'waiting'
                     END,
                     i.expires_at
                FROM access.staff_invitations i
               WHERE i.factor_reset_id IS NOT NULL
               ORDER BY i.factor_reset_id, i.created_at DESC, i.id DESC;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.factor_reset_invitation_states() IS 'What became of each approved sign-in reset''s newest invitation; administrators only (ADR-0034; issue #807).'",
            'REVOKE EXECUTE ON FUNCTION access.factor_reset_invitation_states() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.factor_reset_invitation_states() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.resend_reset_invitation(p_reset uuid, p_token_hash text, p_wrapped_dek text, p_contact_enc text,
                                                           p_token_enc text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              rst access.factor_resets;
              account access.staff_users;
              newest access.staff_invitations;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator resends an invitation' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_reset IS NULL OR p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL THEN
                RAISE EXCEPTION 'a resend needs the reset and the new invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO rst FROM access.factor_resets f WHERE f.id = p_reset AND f.decision = 'approved' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such approved reset' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.id = rst.staff_user_id FOR UPDATE;
              IF account.status <> 'active' OR account.password_hash IS NOT NULL THEN
                RAISE EXCEPTION 'the account is disabled or has its password already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT * INTO newest FROM access.staff_invitations i
               WHERE i.staff_user_id = account.id
               ORDER BY i.created_at DESC, i.id DESC
               LIMIT 1
               FOR UPDATE;
              IF FOUND AND newest.used_at IS NULL AND newest.given_up_at IS NULL AND newest.expires_at > made_at THEN
                RAISE EXCEPTION 'the invitation can still be used' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM access.use_step_up('access.reset_invitation_resend', NULL);

              INSERT INTO access.staff_invitations (staff_user_id, factor_reset_id, token_hash, created_at, expires_at,
                                                    wrapped_dek, contact_enc, token_enc)
              VALUES (account.id, rst.id, p_token_hash, made_at, made_at + interval '24 hours',
                      p_wrapped_dek, p_contact_enc, p_token_enc)
              RETURNING id INTO invited;

              PERFORM audit.append('staff', actor, 'administrator', 'access.invitation_resent', NULL,
                'access.staff_invitations:' || invited::text,
                jsonb_build_object('factor_reset_id', rst.id, 'staff_user_id', account.id, 'replaces', newest.id),
                p_source_ip);

              RETURN invited;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.resend_reset_invitation(uuid, text, text, text, text, inet) IS 'A fresh 24-hour link for an approved sign-in reset, once the last can no longer be used; step-up access.reset_invitation_resend (ADR-0034; issue #807).'",
            'REVOKE EXECUTE ON FUNCTION access.resend_reset_invitation(uuid, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.resend_reset_invitation(uuid, text, text, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.resend_reset_invitation(uuid, text, text, text, text, inet)',
            'DROP FUNCTION access.factor_reset_invitation_states()',
        ]);
    }
};
