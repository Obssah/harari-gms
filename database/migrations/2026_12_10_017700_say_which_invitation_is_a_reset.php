<?php

use App\Database\OwnerMigration;

/*
| A staff member's sign-in reset, part b: the e-mail says so (ADR-0034;
| issue #805). access.claim_staff_invitations also returns each
| invitation's kind, 'account' for a new account (ADR-0033) or 'reset'
| for a sign-in reset (#803), so the sender writes the right text. A
| function's result type cannot be replaced, so it is dropped and made
| again, with the same grants. Nothing else changes.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.claim_staff_invitations(integer)',
            <<<'SQL'
            CREATE FUNCTION access.claim_staff_invitations(p_limit integer)
            RETURNS TABLE (id uuid, wrapped_dek text, contact_enc text, token_enc text, kind text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 500 THEN
                RAISE EXCEPTION 'a limit of 1 to 500' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              FOR r IN
                UPDATE access.staff_invitations i
                   SET given_up_at = clock_timestamp(), claimed_at = NULL,
                       wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL
                  FROM access.staff_users s
                 WHERE s.id = i.staff_user_id
                   AND i.sent_at IS NULL AND i.given_up_at IS NULL AND i.wrapped_dek IS NOT NULL
                   AND (i.expires_at <= clock_timestamp() OR i.used_at IS NOT NULL
                        OR s.status <> 'active' OR s.password_hash IS NOT NULL)
                RETURNING i.id AS invitation_id
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_given_up', NULL,
                  'access.staff_invitations:' || r.invitation_id::text, jsonb_build_object('reason', 'not_usable'), NULL);
              END LOOP;

              FOR r IN
                SELECT i.id AS invitation_id
                  FROM access.staff_invitations i
                 WHERE i.sent_at IS NULL AND i.given_up_at IS NULL AND i.used_at IS NULL
                   AND i.wrapped_dek IS NOT NULL
                   AND coalesce(i.available_at, i.created_at) <= clock_timestamp()
                   AND (i.claimed_at IS NULL OR i.claimed_at < clock_timestamp() - interval '15 minutes')
                 ORDER BY i.created_at
                 LIMIT p_limit
                 FOR UPDATE SKIP LOCKED
              LOOP
                UPDATE access.staff_invitations i SET claimed_at = clock_timestamp() WHERE i.id = r.invitation_id;
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_claimed', NULL,
                  'access.staff_invitations:' || r.invitation_id::text, '{}'::jsonb, NULL);
                RETURN QUERY
                  SELECT i.id, i.wrapped_dek, i.contact_enc, i.token_enc,
                         CASE WHEN i.factor_reset_id IS NULL THEN 'account' ELSE 'reset' END
                    FROM access.staff_invitations i WHERE i.id = r.invitation_id;
              END LOOP;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.claim_staff_invitations(integer) IS 'The sender claims the invitations to e-mail, after giving up those that can no longer be used, each with its kind: a new account or a sign-in reset (ADR-0033; Q225; ADR-0034; issue #805).'",
            'REVOKE EXECUTE ON FUNCTION access.claim_staff_invitations(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.claim_staff_invitations(integer) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.claim_staff_invitations(integer)',
            <<<'SQL'
            CREATE FUNCTION access.claim_staff_invitations(p_limit integer)
            RETURNS TABLE (id uuid, wrapped_dek text, contact_enc text, token_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 500 THEN
                RAISE EXCEPTION 'a limit of 1 to 500' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              FOR r IN
                UPDATE access.staff_invitations i
                   SET given_up_at = clock_timestamp(), claimed_at = NULL,
                       wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL
                  FROM access.staff_users s
                 WHERE s.id = i.staff_user_id
                   AND i.sent_at IS NULL AND i.given_up_at IS NULL AND i.wrapped_dek IS NOT NULL
                   AND (i.expires_at <= clock_timestamp() OR i.used_at IS NOT NULL
                        OR s.status <> 'active' OR s.password_hash IS NOT NULL)
                RETURNING i.id AS invitation_id
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_given_up', NULL,
                  'access.staff_invitations:' || r.invitation_id::text, jsonb_build_object('reason', 'not_usable'), NULL);
              END LOOP;

              FOR r IN
                SELECT i.id AS invitation_id
                  FROM access.staff_invitations i
                 WHERE i.sent_at IS NULL AND i.given_up_at IS NULL AND i.used_at IS NULL
                   AND i.wrapped_dek IS NOT NULL
                   AND coalesce(i.available_at, i.created_at) <= clock_timestamp()
                   AND (i.claimed_at IS NULL OR i.claimed_at < clock_timestamp() - interval '15 minutes')
                 ORDER BY i.created_at
                 LIMIT p_limit
                 FOR UPDATE SKIP LOCKED
              LOOP
                UPDATE access.staff_invitations i SET claimed_at = clock_timestamp() WHERE i.id = r.invitation_id;
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_claimed', NULL,
                  'access.staff_invitations:' || r.invitation_id::text, '{}'::jsonb, NULL);
                RETURN QUERY
                  SELECT i.id, i.wrapped_dek, i.contact_enc, i.token_enc
                    FROM access.staff_invitations i WHERE i.id = r.invitation_id;
              END LOOP;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.claim_staff_invitations(integer) IS 'The sender claims the invitations to e-mail, after giving up those that can no longer be used (ADR-0033; Q225).'",
            'REVOKE EXECUTE ON FUNCTION access.claim_staff_invitations(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.claim_staff_invitations(integer) TO gms_worker',
        ]);
    }
};
