<?php

use App\Database\OwnerMigration;

/*
| Changing a citizen account while signed in, part 2c of ADR-0046 (issue
| #1139; threat model §20; Q304): another password, and another email
| address or none.
|
| - identity.check_account_password compares the current password of an
|   account as citizen.sign_in_password does: a wrong one counts, every
|   5th pauses the account for 15 minutes, and a paused account is not
|   compared at all. The count and the pause are the account's own, shared
|   with sign-in.
| - citizen.own_password tells the signed-in account whether it has a
|   password, and its salt, so the site can derive the verifier of what
|   was typed.
| - citizen.change_password sets a new verifier after the current one was
|   right. An account made with an SMS code has no password: it may set
|   its first one. Then the wrong tries are cleared, every sign-in of the
|   account ends, this one too, and a notice goes to its confirmed address.
| - citizen.set_account_email gives the account another address, or none,
|   after the current password was right. The new address is not
|   confirmed. An account that asked for codes to 3 other addresses in
|   24 hours cannot move to one more, so one account cannot be used to
|   send codes to address after address.
*/
return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The codes one account asked for, for the limit on new addresses.
            'CREATE INDEX account_mails_account_idx ON identity.account_mails (account_id, requested_at)',

            // 'right', 'wrong' (counted; every 5th pauses), 'paused' (not compared) or 'none' (no password to ask for).
            <<<'SQL'
            CREATE FUNCTION identity.check_account_password(p_account uuid, p_password_verifier text, p_now timestamptz) RETURNS text
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              a identity.citizen_accounts;
              tries integer;
            BEGIN
              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = p_account FOR UPDATE;
              IF a.id IS NULL OR a.password_hash IS NULL THEN
                RETURN 'none';
              END IF;
              IF a.paused_until IS NOT NULL AND a.paused_until > p_now THEN
                RETURN 'paused';
              END IF;

              IF p_password_verifier IS NULL
                 OR a.password_hash IS DISTINCT FROM encode(sha256(convert_to(p_password_verifier, 'UTF8')), 'hex') THEN
                tries := a.wrong_tries + 1;
                UPDATE identity.citizen_accounts
                SET wrong_tries = tries, paused_until = CASE WHEN tries % 5 = 0 THEN p_now + interval '15 minutes' END
                WHERE id = a.id;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_password.wrong', NULL,
                  'identity.citizen_accounts:' || a.id::text,
                  jsonb_build_object('tries', tries, 'paused', tries % 5 = 0, 'signed_in', true), NULL);
                RETURN 'wrong';
              END IF;

              RETURN 'right';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.check_account_password(uuid, text, timestamptz) FROM PUBLIC',

            // Whether the signed-in account has a password, and its salt; no row with no live sign-in.
            <<<'SQL'
            CREATE FUNCTION citizen.own_password(p_session_hash text)
            RETURNS TABLE (has_password boolean, password_salt text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              s identity.citizen_sign_ins;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN;
              END IF;
              RETURN QUERY SELECT a.password_hash IS NOT NULL, a.password_salt
                FROM identity.citizen_accounts a WHERE a.id = s.account_id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.own_password(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.own_password(text) TO gms_citizen',

            // 'changed', 'wrong', 'paused' or 'ended' (no live sign-in). A changed password ends every sign-in of the account.
            <<<'SQL'
            CREATE FUNCTION citizen.change_password(
                p_session_hash text, p_current_verifier text, p_password_salt text, p_password_verifier text, p_locale text)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              s identity.citizen_sign_ins;
              a identity.citizen_accounts;
              checked text;
            BEGIN
              IF p_password_salt IS NULL OR p_password_salt !~ '^[0-9a-f]{32}$'
                 OR p_password_verifier IS NULL OR length(p_password_verifier) < 32 THEN
                RAISE EXCEPTION 'a password has a salt of 32 hex characters and a verifier' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'a notice has a language of the site' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN 'ended';
              END IF;
              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = s.account_id FOR UPDATE;

              -- 'none' goes on: an account made with a code has no password to ask for, and sets its first one.
              checked := identity.check_account_password(a.id, p_current_verifier, t);
              IF checked IN ('wrong', 'paused') THEN
                RETURN checked;
              END IF;

              UPDATE identity.citizen_accounts
              SET password_hash = encode(sha256(convert_to(p_password_verifier, 'UTF8')), 'hex'), password_salt = p_password_salt,
                  wrong_tries = 0, paused_until = NULL
              WHERE id = a.id;
              UPDATE identity.citizen_sign_ins SET ended_at = t, ended_why = 'ended' WHERE account_id = a.id AND ended_at IS NULL;
              IF a.email_lookup IS NOT NULL AND a.email_verified_at IS NOT NULL THEN
                INSERT INTO identity.account_mails (id, account_id, purpose, email_lookup, locale, requested_at)
                VALUES (gen_random_uuid(), a.id, 'password_changed', a.email_lookup, p_locale, t);
              END IF;
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.password_changed', NULL,
                'identity.citizen_accounts:' || a.id::text, jsonb_build_object('first', checked = 'none'), NULL);
              RETURN 'changed';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.change_password(text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.change_password(text, text, text, text, text) TO gms_citizen',

            // 'set', 'removed', 'same', 'limit', 'wrong', 'paused' or 'ended' (no live sign-in). A new address is not confirmed.
            <<<'SQL'
            CREATE FUNCTION citizen.set_account_email(
                p_session_hash text, p_current_verifier text,
                p_email_lookup text, p_email_enc text, p_email_dek text, p_email_sealed text)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              s identity.citizen_sign_ins;
              a identity.citizen_accounts;
              checked text;
            BEGIN
              IF ((p_email_lookup IS NULL)::integer + (p_email_enc IS NULL)::integer
                  + (p_email_dek IS NULL)::integer + (p_email_sealed IS NULL)::integer) NOT IN (0, 4)
                 OR p_email_lookup = '' THEN
                RAISE EXCEPTION 'an address comes with its blind index, both sealed copies and their key, or not at all'
                  USING ERRCODE = 'invalid_parameter_value';
              END IF;

              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN 'ended';
              END IF;
              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = s.account_id FOR UPDATE;

              -- 'none' goes on: an account with no password has none to ask for.
              checked := identity.check_account_password(a.id, p_current_verifier, t);
              IF checked IN ('wrong', 'paused') THEN
                RETURN checked;
              END IF;

              IF p_email_lookup IS NULL THEN
                IF a.email_lookup IS NULL THEN
                  RETURN 'same';
                END IF;
                UPDATE identity.citizen_accounts
                SET email_lookup = NULL, email_enc = NULL, email_dek = NULL, email_sealed = NULL, email_verified_at = NULL
                WHERE id = a.id;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.email_removed', NULL,
                  'identity.citizen_accounts:' || a.id::text,
                  jsonb_build_object('was_confirmed', a.email_verified_at IS NOT NULL), NULL);
                RETURN 'removed';
              END IF;

              IF a.email_lookup IS NOT DISTINCT FROM p_email_lookup THEN
                RETURN 'same';
              END IF;

              -- One account does not send codes to address after address: 3 others in 24 hours, then no new one.
              IF (SELECT count(DISTINCT m.email_lookup) FROM identity.account_mails m
                   WHERE m.account_id = a.id AND m.purpose = 'confirm' AND m.email_lookup <> p_email_lookup
                     AND m.requested_at > t - interval '1 day') >= 3 THEN
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.email_refused', NULL,
                  'identity.citizen_accounts:' || a.id::text, '{}'::jsonb, NULL);
                RETURN 'limit';
              END IF;

              UPDATE identity.citizen_accounts
              SET email_lookup = p_email_lookup, email_enc = p_email_enc, email_dek = p_email_dek, email_sealed = p_email_sealed,
                  email_verified_at = NULL
              WHERE id = a.id;
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.email_changed', NULL,
                'identity.citizen_accounts:' || a.id::text,
                jsonb_build_object('first', a.email_lookup IS NULL, 'was_confirmed', a.email_verified_at IS NOT NULL), NULL);
              RETURN 'set';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.set_account_email(text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.set_account_email(text, text, text, text, text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.set_account_email(text, text, text, text, text, text)',
            'DROP FUNCTION citizen.change_password(text, text, text, text, text)',
            'DROP FUNCTION citizen.own_password(text)',
            'DROP FUNCTION identity.check_account_password(uuid, text, timestamptz)',
            'DROP INDEX identity.account_mails_account_idx',
        ]);
    }
};
