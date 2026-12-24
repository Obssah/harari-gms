<?php

use App\Database\OwnerMigration;

/*
| Citizen accounts with a password, part 1 (issue #1118; ADR-0046; threat
| model §14; Q302). Until SMS is connected, a citizen makes an account
| with a name, a phone number and a password, and may add an email
| address.
|
| - identity.citizen_accounts gains the password (only the SHA-256 of the
|   verifier the citizen site derives, and the salt), the count of wrong
|   tries and a pause, an optional email address (blind index, P2 copy for
|   the account page, sealed copy for the sender; not confirmed here), and
|   phone_verified_at: when the number was proved by an SMS code. Accounts
|   made by a code before this migration are proved; an account made with
|   a password is not.
| - citizen.register_account makes the account and its first sign-in, or
|   returns no row when the number already has an account.
| - citizen.password_salt gives the salt of an account's password;
|   citizen.sign_in_password compares the verifier, counts wrong tries,
|   pauses the account for 15 minutes after every 5th, and starts a
|   sign-in. Unknown, wrong and paused all return no row.
| - citizen.verify_phone_otp: the first SMS code that proves the number of
|   an unproved account takes the account back: its password, name and
|   email are removed and its sign-ins end, because whoever typed the
|   number at sign-up may not hold it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE identity.citizen_accounts
                ADD COLUMN password_hash text CHECK (password_hash ~ '^[0-9a-f]{64}$'),
                ADD COLUMN password_salt text CHECK (password_salt ~ '^[0-9a-f]{32}$'),
                ADD COLUMN password_set_at timestamptz,
                ADD COLUMN wrong_tries integer NOT NULL DEFAULT 0 CHECK (wrong_tries >= 0),
                ADD COLUMN paused_until timestamptz,
                ADD COLUMN phone_verified_at timestamptz,
                ADD COLUMN email_lookup text,
                ADD COLUMN email_enc text,
                ADD COLUMN email_dek text,
                ADD COLUMN email_sealed text,
                ADD COLUMN email_verified_at timestamptz,
                ADD CONSTRAINT citizen_accounts_password_together CHECK (
                    (password_hash IS NULL) = (password_salt IS NULL) AND (password_hash IS NULL) = (password_set_at IS NULL)),
                ADD CONSTRAINT citizen_accounts_email_together CHECK (
                    (email_lookup IS NULL) = (email_enc IS NULL) AND (email_lookup IS NULL) = (email_dek IS NULL)
                    AND (email_lookup IS NULL) = (email_sealed IS NULL)),
                ADD CONSTRAINT citizen_accounts_email_verified CHECK (email_verified_at IS NULL OR email_lookup IS NOT NULL),
                ADD CONSTRAINT citizen_accounts_proved_phone CHECK (phone_verified_at IS NULL OR phone_lookup IS NOT NULL)
            SQL,
            "COMMENT ON COLUMN identity.citizen_accounts.password_hash IS 'SHA-256 of the verifier the citizen site derives from the password (Argon2id, then keyed with blind-index). The verifier itself is never kept (ADR-0046).'",
            "COMMENT ON COLUMN identity.citizen_accounts.phone_verified_at IS 'When an SMS code proved the number. Null for an account made with a password while nobody has proved it (ADR-0046; Q302).'",
            "COMMENT ON COLUMN identity.citizen_accounts.email_sealed IS 'The address sealed with contact-kek under email_dek, for the sender only. email_enc is the P2 copy the account page shows.'",

            // Accounts made by a phone code before today proved their number.
            "UPDATE identity.citizen_accounts SET phone_verified_at = verified_at WHERE kind = 'phone'",

            // One account per confirmed address; an address nobody confirmed reserves nothing.
            'CREATE UNIQUE INDEX citizen_accounts_email_confirmed_key ON identity.citizen_accounts (email_lookup) WHERE email_verified_at IS NOT NULL',
            'CREATE INDEX citizen_accounts_email_idx ON identity.citizen_accounts (email_lookup) WHERE email_lookup IS NOT NULL',
            "CREATE INDEX citizen_accounts_unproved_idx ON identity.citizen_accounts (created_at) WHERE kind = 'phone' AND phone_verified_at IS NULL",

            // A right code finds or makes the account. The first code for an unproved account takes it back.
            self::verifyPhoneOtp(self::takesBack()),

            // A new account with a password, and its first sign-in; no row when the number has an account.
            <<<'SQL'
            CREATE FUNCTION citizen.register_account(
                p_phone_lookup text, p_phone_enc text, p_display_name_enc text, p_locale text,
                p_password_salt text, p_password_verifier text,
                p_email_lookup text, p_email_enc text, p_email_dek text, p_email_sealed text,
                p_session_hash text)
            RETURNS TABLE (account_id uuid, session_id uuid, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              t timestamptz := clock_timestamp();
              account uuid;
              started record;
            BEGIN
              IF p_session_hash IS NULL OR p_session_hash !~ '^[0-9a-f]{64}$' THEN
                RAISE EXCEPTION 'a session is the SHA-256 of its token' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF coalesce(p_phone_lookup, '') = '' OR coalesce(p_phone_enc, '') = '' OR coalesce(p_display_name_enc, '') = '' THEN
                RAISE EXCEPTION 'an account needs a phone number and a name' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_password_salt IS NULL OR p_password_salt !~ '^[0-9a-f]{32}$'
                 OR p_password_verifier IS NULL OR length(p_password_verifier) < 32 THEN
                RAISE EXCEPTION 'an account needs a password verifier and its salt' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- One number at a time, so two requests cannot both make its account.
              PERFORM pg_advisory_xact_lock(hashtextextended('identity.citizen_accounts:' || p_phone_lookup, 0));
              IF EXISTS (SELECT 1 FROM identity.citizen_accounts a WHERE a.phone_lookup = p_phone_lookup) THEN
                RETURN;
              END IF;

              -- Nobody proved these numbers, so a script cannot fill the table: a budget for the day (Addis Ababa).
              IF (SELECT count(*) FROM identity.citizen_accounts a
                  WHERE a.kind = 'phone' AND a.phone_verified_at IS NULL
                    AND a.created_at >= (date_trunc('day', t AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')) >= 500 THEN
                RAISE EXCEPTION 'the daily budget of new accounts is spent' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO identity.citizen_accounts (
                kind, phone_lookup, phone_enc, display_name_enc, preferred_locale, created_at, verified_at, last_sign_in_at,
                password_hash, password_salt, password_set_at, email_lookup, email_enc, email_dek, email_sealed)
              VALUES (
                'phone', p_phone_lookup, p_phone_enc, p_display_name_enc, p_locale, t, t, t,
                encode(sha256(convert_to(p_password_verifier, 'UTF8')), 'hex'), p_password_salt, t,
                p_email_lookup, p_email_enc, p_email_dek, p_email_sealed)
              RETURNING id INTO account;
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.created', NULL,
                'identity.citizen_accounts:' || account::text,
                jsonb_build_object('kind', 'phone', 'by', 'password', 'email', p_email_lookup IS NOT NULL), NULL);

              SELECT * INTO started FROM identity.start_citizen_sign_in(account, p_session_hash);
              RETURN QUERY SELECT account, started.session_id, started.expires_at;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.register_account(text, text, text, text, text, text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.register_account(text, text, text, text, text, text, text, text, text, text, text) TO gms_citizen',

            // The salt of the password of the account with this number, or this confirmed address; null for none.
            <<<'SQL'
            CREATE FUNCTION citizen.password_salt(p_kind text, p_lookup text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.password_salt FROM identity.citizen_accounts a
              WHERE (p_kind = 'phone' AND a.phone_lookup = p_lookup)
                 OR (p_kind = 'email' AND a.email_lookup = p_lookup AND a.email_verified_at IS NOT NULL)
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.password_salt(text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.password_salt(text, text) TO gms_citizen',

            // A right password starts a sign-in. Unknown, no password, paused and wrong all return no row.
            <<<'SQL'
            CREATE FUNCTION citizen.sign_in_password(p_kind text, p_lookup text, p_password_verifier text, p_session_hash text)
            RETURNS TABLE (account_id uuid, session_id uuid, expires_at timestamptz, failed_tries integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              t timestamptz := clock_timestamp();
              a identity.citizen_accounts;
              tries integer;
              started record;
            BEGIN
              IF p_session_hash IS NULL OR p_session_hash !~ '^[0-9a-f]{64}$' THEN
                RAISE EXCEPTION 'a session is the SHA-256 of its token' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_kind IS NULL OR p_kind NOT IN ('phone', 'email') OR p_lookup IS NULL OR p_password_verifier IS NULL THEN
                RAISE EXCEPTION 'a sign-in is by phone or email, with a password verifier' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF p_kind = 'phone' THEN
                SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.phone_lookup = p_lookup FOR UPDATE;
              ELSE
                SELECT c.* INTO a FROM identity.citizen_accounts c
                WHERE c.email_lookup = p_lookup AND c.email_verified_at IS NOT NULL FOR UPDATE;
              END IF;
              IF a.id IS NULL OR a.password_hash IS NULL THEN
                RETURN;
              END IF;
              IF a.paused_until IS NOT NULL AND a.paused_until > t THEN
                RETURN;
              END IF;

              IF a.password_hash IS DISTINCT FROM encode(sha256(convert_to(p_password_verifier, 'UTF8')), 'hex') THEN
                tries := a.wrong_tries + 1;
                UPDATE identity.citizen_accounts
                SET wrong_tries = tries, paused_until = CASE WHEN tries % 5 = 0 THEN t + interval '15 minutes' END
                WHERE id = a.id;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_password.wrong', NULL,
                  'identity.citizen_accounts:' || a.id::text, jsonb_build_object('tries', tries, 'paused', tries % 5 = 0), NULL);
                RETURN;
              END IF;

              UPDATE identity.citizen_accounts SET wrong_tries = 0, paused_until = NULL, last_sign_in_at = t WHERE id = a.id;
              SELECT * INTO started FROM identity.start_citizen_sign_in(a.id, p_session_hash);
              RETURN QUERY SELECT a.id, started.session_id, started.expires_at, a.wrong_tries;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.sign_in_password(text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sign_in_password(text, text, text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.sign_in_password(text, text, text, text)',
            'DROP FUNCTION citizen.password_salt(text, text)',
            'DROP FUNCTION citizen.register_account(text, text, text, text, text, text, text, text, text, text, text)',

            // As 2026_12_10_012600 made it.
            self::verifyPhoneOtp(self::asBefore()),

            'DROP INDEX identity.citizen_accounts_unproved_idx',
            'DROP INDEX identity.citizen_accounts_email_idx',
            'DROP INDEX identity.citizen_accounts_email_confirmed_key',
            <<<'SQL'
            ALTER TABLE identity.citizen_accounts
                DROP CONSTRAINT citizen_accounts_proved_phone,
                DROP CONSTRAINT citizen_accounts_email_verified,
                DROP CONSTRAINT citizen_accounts_email_together,
                DROP CONSTRAINT citizen_accounts_password_together,
                DROP COLUMN email_verified_at,
                DROP COLUMN email_sealed,
                DROP COLUMN email_dek,
                DROP COLUMN email_enc,
                DROP COLUMN email_lookup,
                DROP COLUMN phone_verified_at,
                DROP COLUMN paused_until,
                DROP COLUMN wrong_tries,
                DROP COLUMN password_set_at,
                DROP COLUMN password_salt,
                DROP COLUMN password_hash
            SQL,
        ]);
    }

    /**
     * citizen.verify_phone_otp. Its body is the same in both directions but
     * for what a right code does to the account, which takes the place of
     * the marked line. Both parts are literals of this file.
     */
    private static function verifyPhoneOtp(string $account): string
    {
        $function = <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.verify_phone_otp(p_challenge_id uuid, p_code_hash text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              q identity.otp_challenges;
              account uuid;
              unproved boolean;
            BEGIN
              SELECT * INTO q FROM identity.otp_challenges WHERE id = p_challenge_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such code' USING ERRCODE = 'no_data_found';
              END IF;
              IF q.used_at IS NOT NULL OR q.wrong_tries >= 5 OR q.given_up_at IS NOT NULL
                 OR q.requested_at < clock_timestamp() - interval '5 minutes' THEN
                RAISE EXCEPTION 'this code can no longer be used' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF q.code_hash IS DISTINCT FROM p_code_hash THEN
                IF q.wrong_tries + 1 >= 5 THEN
                  UPDATE identity.otp_challenges
                  SET wrong_tries = q.wrong_tries + 1, phone_p2 = NULL, wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL,
                      given_up_at = CASE WHEN q.sent_at IS NULL THEN clock_timestamp() END, claimed_at = NULL
                  WHERE id = q.id;
                ELSE
                  UPDATE identity.otp_challenges SET wrong_tries = q.wrong_tries + 1 WHERE id = q.id;
                END IF;
                PERFORM audit.append('citizen', NULL, NULL, 'otp.wrong_code', NULL,
                  'identity.otp_challenges:' || q.id::text, jsonb_build_object('tries', q.wrong_tries + 1), NULL);
                RETURN NULL;
              END IF;

              -- the account --

              UPDATE identity.otp_challenges
              SET used_at = clock_timestamp(), account_id = account, phone_p2 = NULL,
                  wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL, claimed_at = NULL
              WHERE id = q.id;
              PERFORM audit.append('citizen', NULL, NULL, 'otp.verified', NULL,
                'identity.citizen_accounts:' || account::text, jsonb_build_object('challenge', q.id), NULL);

              RETURN account;
            END
            $$

            SQL;

        return str_replace('  -- the account --', $account, $function);
    }

    /** A right code finds or makes the account; the first one for an unproved account takes it back. */
    private static function takesBack(): string
    {
        return <<<'SQL'
              SELECT a.id, a.phone_verified_at IS NULL INTO account, unproved
              FROM identity.citizen_accounts a WHERE a.phone_lookup = q.phone_lookup FOR UPDATE;
              IF account IS NULL THEN
                INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, preferred_locale, phone_verified_at)
                VALUES ('phone', q.phone_lookup, q.phone_p2, q.locale, clock_timestamp())
                RETURNING id INTO account;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.created', NULL,
                  'identity.citizen_accounts:' || account::text, jsonb_build_object('kind', 'phone'), NULL);
              ELSE
                IF unproved THEN
                  UPDATE identity.citizen_accounts
                  SET password_hash = NULL, password_salt = NULL, password_set_at = NULL, wrong_tries = 0, paused_until = NULL,
                      display_name_enc = NULL, email_lookup = NULL, email_enc = NULL, email_dek = NULL, email_sealed = NULL,
                      email_verified_at = NULL
                  WHERE id = account;
                  UPDATE identity.citizen_sign_ins SET ended_at = clock_timestamp(), ended_why = 'ended'
                  WHERE account_id = account AND ended_at IS NULL;
                  PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.taken_back', NULL,
                    'identity.citizen_accounts:' || account::text, '{}'::jsonb, NULL);
                END IF;
                UPDATE identity.citizen_accounts
                SET verified_at = clock_timestamp(), last_sign_in_at = clock_timestamp(),
                    phone_verified_at = coalesce(phone_verified_at, clock_timestamp())
                WHERE id = account;
              END IF;
            SQL;
    }

    /** What a right code did to the account before this migration (2026_12_10_012600). */
    private static function asBefore(): string
    {
        return <<<'SQL'
              SELECT a.id INTO account FROM identity.citizen_accounts a WHERE a.phone_lookup = q.phone_lookup FOR UPDATE;
              IF account IS NULL THEN
                INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, preferred_locale)
                VALUES ('phone', q.phone_lookup, q.phone_p2, q.locale)
                RETURNING id INTO account;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.created', NULL,
                  'identity.citizen_accounts:' || account::text, jsonb_build_object('kind', 'phone'), NULL);
              ELSE
                UPDATE identity.citizen_accounts
                SET verified_at = clock_timestamp(), last_sign_in_at = clock_timestamp()
                WHERE id = account;
              END IF;
            SQL;
    }
};
