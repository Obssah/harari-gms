<?php

use App\Database\OwnerMigration;

/*
| A citizen signs in with the mobile number only (ADR-0050; issue #1257;
| threat model §29). The citizen site and the app already send only the
| kind `phone` (issue #1254); this closes the database side too, so no
| future caller can sign in, or start a password reset, by an email
| address.
|
| - citizen.password_salt(kind, lookup): only the salt of the account with
|   that number; null for any other kind, as for an unknown number.
| - citizen.sign_in_password(kind, lookup, verifier, session hash): only by
|   number; any other kind, email included, is refused (22023), and so no
|   wrong password can be counted against an account by its address.
| - citizen.start_password_reset(mail, kind, lookup, ...): the account is
|   found by its number only; any other kind is refused (22023). The code
|   still goes to the account's confirmed address.
|
| The arguments stay as they were, so the callers, the grants and the
| owner do not change (CREATE OR REPLACE keeps them). down() puts back the
| bodies of 2026_12_10_020100 and 2026_12_10_020200.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.password_salt(p_kind text, p_lookup text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.password_salt FROM identity.citizen_accounts a
              WHERE p_kind = 'phone' AND a.phone_lookup = p_lookup
              LIMIT 1
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.password_salt(text, text) IS 'The salt of the password of the account with this number (kind phone); null for none or any other kind (ADR-0050).'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.sign_in_password(p_kind text, p_lookup text, p_password_verifier text, p_session_hash text)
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
              IF p_kind IS DISTINCT FROM 'phone' OR p_lookup IS NULL OR p_password_verifier IS NULL THEN
                RAISE EXCEPTION 'a sign-in is by phone number, with a password verifier' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.phone_lookup = p_lookup FOR UPDATE;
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
            "COMMENT ON FUNCTION citizen.sign_in_password(text, text, text, text) IS 'A right password for the account with this number starts a sign-in; only kind phone (ADR-0050).'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.start_password_reset(
                p_mail_id uuid, p_kind text, p_lookup text, p_locale text, p_code_hash text, p_wrapped_dek text, p_code_enc text)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              a identity.citizen_accounts;
            BEGIN
              IF p_mail_id IS NULL OR p_code_hash IS NULL OR p_wrapped_dek IS NULL OR p_code_enc IS NULL
                 OR p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'a mail has an id, a language, a code hash and a sealed code' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_kind IS DISTINCT FROM 'phone' OR p_lookup IS NULL THEN
                RAISE EXCEPTION 'an account is found by its phone number' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.phone_lookup = p_lookup;
              IF a.id IS NULL OR a.email_lookup IS NULL OR a.email_verified_at IS NULL THEN
                RETURN;
              END IF;

              PERFORM pg_advisory_xact_lock(hashtextextended('identity.account_mails:' || a.email_lookup, 0));
              IF NOT identity.account_mail_budget(a.email_lookup, t) THEN
                PERFORM audit.append('citizen', NULL, NULL, 'account_mail.refused', NULL,
                  'identity.citizen_accounts:' || a.id::text, jsonb_build_object('purpose', 'reset'), NULL);
                RETURN;
              END IF;

              INSERT INTO identity.account_mails (id, account_id, purpose, email_lookup, locale, code_hash, wrapped_dek, code_enc, requested_at)
              VALUES (p_mail_id, a.id, 'reset', a.email_lookup, p_locale, p_code_hash, p_wrapped_dek, p_code_enc, t);
              PERFORM audit.append('citizen', NULL, NULL, 'account_mail.requested', NULL,
                'identity.account_mails:' || p_mail_id::text, jsonb_build_object('purpose', 'reset'), NULL);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.start_password_reset(uuid, text, text, text, text, text, text) IS 'Queues a reset code to the confirmed address of the account with this number; only kind phone (ADR-0050).'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.password_salt(p_kind text, p_lookup text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.password_salt FROM identity.citizen_accounts a
              WHERE (p_kind = 'phone' AND a.phone_lookup = p_lookup)
                 OR (p_kind = 'email' AND a.email_lookup = p_lookup AND a.email_verified_at IS NOT NULL)
              LIMIT 1
            $$
            SQL,
            'COMMENT ON FUNCTION citizen.password_salt(text, text) IS NULL',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.sign_in_password(p_kind text, p_lookup text, p_password_verifier text, p_session_hash text)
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
            'COMMENT ON FUNCTION citizen.sign_in_password(text, text, text, text) IS NULL',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.start_password_reset(
                p_mail_id uuid, p_kind text, p_lookup text, p_locale text, p_code_hash text, p_wrapped_dek text, p_code_enc text)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              a identity.citizen_accounts;
            BEGIN
              IF p_mail_id IS NULL OR p_code_hash IS NULL OR p_wrapped_dek IS NULL OR p_code_enc IS NULL
                 OR p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'a mail has an id, a language, a code hash and a sealed code' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_kind IS NULL OR p_kind NOT IN ('phone', 'email') OR p_lookup IS NULL THEN
                RAISE EXCEPTION 'an account is found by phone or email' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF p_kind = 'phone' THEN
                SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.phone_lookup = p_lookup;
              ELSE
                SELECT c.* INTO a FROM identity.citizen_accounts c
                WHERE c.email_lookup = p_lookup AND c.email_verified_at IS NOT NULL;
              END IF;
              IF a.id IS NULL OR a.email_lookup IS NULL OR a.email_verified_at IS NULL THEN
                RETURN;
              END IF;

              PERFORM pg_advisory_xact_lock(hashtextextended('identity.account_mails:' || a.email_lookup, 0));
              IF NOT identity.account_mail_budget(a.email_lookup, t) THEN
                PERFORM audit.append('citizen', NULL, NULL, 'account_mail.refused', NULL,
                  'identity.citizen_accounts:' || a.id::text, jsonb_build_object('purpose', 'reset'), NULL);
                RETURN;
              END IF;

              INSERT INTO identity.account_mails (id, account_id, purpose, email_lookup, locale, code_hash, wrapped_dek, code_enc, requested_at)
              VALUES (p_mail_id, a.id, 'reset', a.email_lookup, p_locale, p_code_hash, p_wrapped_dek, p_code_enc, t);
              PERFORM audit.append('citizen', NULL, NULL, 'account_mail.requested', NULL,
                'identity.account_mails:' || p_mail_id::text, jsonb_build_object('purpose', 'reset'), NULL);
            END
            $$
            SQL,
            'COMMENT ON FUNCTION citizen.start_password_reset(uuid, text, text, text, text, text, text) IS NULL',
        ]);
    }
};
