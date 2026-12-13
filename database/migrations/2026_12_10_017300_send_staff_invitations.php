<?php

use App\Database\OwnerMigration;

/*
| New staff accounts by invitation, part b: the sender e-mails the link
| (ADR-0033; Q225; issue #795). Like the opt-in receipt copies (Q141):
|
| - access.claim_staff_invitations(limit), for gms_worker only: first
|   gives up every unsent invitation that can no longer be used (expired,
|   used, or its account disabled or already given a password), wiping its
|   sealed copy; then claims the due ones, oldest first, and returns their
|   sealed copies. A claim older than 15 minutes may be claimed again.
| - access.record_staff_invitation(id, sent), for gms_worker only: sent
|   wipes the sealed copy at once; a failed try waits 10, then 20 minutes;
|   the third failure gives up and wipes it. The token's hash stays, so a
|   link already sent still works until it is used or expires.
|
| Every claim, sending and giving up is audited as a system event naming
| the invitation, never the address or the token.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE access.staff_invitations
              ADD COLUMN attempts smallint NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 3),
              ADD COLUMN available_at timestamptz,
              ADD COLUMN claimed_at timestamptz,
              ADD COLUMN sent_at timestamptz,
              ADD COLUMN given_up_at timestamptz,
              ADD CONSTRAINT staff_invitations_sent_or_given_up CHECK (sent_at IS NULL OR given_up_at IS NULL),
              ADD CONSTRAINT staff_invitations_wiped_when_done CHECK (
                (sent_at IS NULL AND given_up_at IS NULL) OR wrapped_dek IS NULL)
            SQL,
            "COMMENT ON COLUMN access.staff_invitations.available_at IS 'When the sender may try again after a failure; NULL: at once (Q225).'",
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
            <<<'SQL'
            CREATE FUNCTION access.record_staff_invitation(p_id uuid, p_sent boolean) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              inv access.staff_invitations;
            BEGIN
              SELECT * INTO inv FROM access.staff_invitations i WHERE i.id = p_id FOR UPDATE;
              IF NOT FOUND OR inv.claimed_at IS NULL OR inv.sent_at IS NOT NULL OR inv.given_up_at IS NOT NULL THEN
                RAISE EXCEPTION 'that invitation is not claimed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_sent IS NULL THEN
                RAISE EXCEPTION 'sent or not' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF p_sent THEN
                UPDATE access.staff_invitations
                   SET sent_at = clock_timestamp(), claimed_at = NULL,
                       wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL
                 WHERE id = p_id;
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_sent', NULL,
                  'access.staff_invitations:' || p_id::text, jsonb_build_object('attempts', inv.attempts + 1), NULL);
                RETURN 'sent';
              END IF;

              IF inv.attempts + 1 >= 3 THEN
                UPDATE access.staff_invitations
                   SET attempts = inv.attempts + 1, given_up_at = clock_timestamp(), claimed_at = NULL,
                       wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL
                 WHERE id = p_id;
                PERFORM audit.append('system', NULL, NULL, 'access.invitation_given_up', NULL,
                  'access.staff_invitations:' || p_id::text, jsonb_build_object('reason', 'not_delivered'), NULL);
                RETURN 'given_up';
              END IF;

              UPDATE access.staff_invitations
                 SET attempts = inv.attempts + 1, claimed_at = NULL,
                     available_at = clock_timestamp() + make_interval(mins => 10 * (inv.attempts + 1))
               WHERE id = p_id;
              RETURN 'queued';
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.record_staff_invitation(uuid, boolean) IS 'The sender records one try: sent wipes the sealed copy; the third failure gives up and wipes it (ADR-0033; Q225).'",
            'REVOKE EXECUTE ON FUNCTION access.record_staff_invitation(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.record_staff_invitation(uuid, boolean) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.record_staff_invitation(uuid, boolean)',
            'DROP FUNCTION access.claim_staff_invitations(integer)',
            <<<'SQL'
            ALTER TABLE access.staff_invitations
              DROP CONSTRAINT staff_invitations_wiped_when_done,
              DROP CONSTRAINT staff_invitations_sent_or_given_up,
              DROP COLUMN given_up_at,
              DROP COLUMN sent_at,
              DROP COLUMN claimed_at,
              DROP COLUMN available_at,
              DROP COLUMN attempts
            SQL,
        ]);
    }
};
