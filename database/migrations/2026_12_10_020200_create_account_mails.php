<?php

use App\Database\OwnerMigration;

/*
| Mails for a citizen account, part 2a of ADR-0046 (issue #1127; threat
| model §14; Q302): a code by e-mail to confirm the account's address, a
| code by e-mail to reset a forgotten password, and the notice that the
| password was changed.
|
| - identity.account_mails has a table of its own, not
|   identity.otp_challenges, whose guards and limits are written for phone
|   numbers. A row keeps only the keyed hash of its code. The code is
|   sealed for the sender (contact-kek) and wiped once sent, used or tried
|   out; the address is never copied here: the sender reads the account's
|   own sealed address when it claims the mail, and a mail whose account
|   has another address by then is given up.
| - A code lives 15 minutes and takes 5 tries. One address gets 3 codes an
|   hour and 10 a day; 2000 codes a day in all.
| - citizen.start_password_reset answers nothing, whether or not there is
|   an account with a confirmed address, so the page can say the same to
|   everyone. citizen.reset_password is true only for a right code; an
|   unknown, used, old or wrong one is false.
| - A reset sets the new verifier, clears the wrong tries, ends every
|   sign-in of the account and queues a notice to its address.
| - The sender claims with messaging.claim_account_mails and records each
|   try with messaging.record_account_mail.
*/
return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.account_mails (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL REFERENCES identity.citizen_accounts (id),
                purpose text NOT NULL CHECK (purpose IN ('confirm', 'reset', 'password_changed')),
                email_lookup text NOT NULL,
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                code_hash text,
                wrapped_dek text,
                code_enc text,
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                claimed_at timestamptz,
                sent_at timestamptz,
                given_up_at timestamptz,
                wrong_tries smallint NOT NULL DEFAULT 0 CHECK (wrong_tries BETWEEN 0 AND 5),
                used_at timestamptz,
                CONSTRAINT account_mails_code CHECK ((purpose = 'password_changed') = (code_hash IS NULL)),
                CONSTRAINT account_mails_one_end CHECK (sent_at IS NULL OR given_up_at IS NULL),
                CONSTRAINT account_mails_sealed_together CHECK ((wrapped_dek IS NULL) = (code_enc IS NULL)),
                CONSTRAINT account_mails_sealed_until_sent CHECK (
                    wrapped_dek IS NULL OR (sent_at IS NULL AND given_up_at IS NULL AND used_at IS NULL AND wrong_tries < 5))
            )
            SQL,
            "COMMENT ON TABLE identity.account_mails IS 'Mails for a citizen account (ADR-0046): a code to confirm its address, a code to reset its password, the notice of a changed password. Only the keyed hash of a code is kept; the sealed code is wiped once not needed; rows go after 2 days.'",
            "COMMENT ON COLUMN identity.account_mails.email_lookup IS 'The blind index of the address the mail is for, as the account had it when the mail was asked for. The address itself is not copied: the sender reads the account''s own sealed copy.'",
            'CREATE INDEX account_mails_address_idx ON identity.account_mails (email_lookup, requested_at)',
            'CREATE INDEX account_mails_requested_idx ON identity.account_mails (requested_at)',
            'ALTER TABLE identity.account_mails ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.account_mails FORCE ROW LEVEL SECURITY',

            // What was asked never changes; the sealed code is only wiped; a used code stays used; tries only go up.
            <<<'SQL'
            CREATE FUNCTION identity.guard_account_mail() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                IF OLD.requested_at >= clock_timestamp() - interval '2 days' THEN
                  RAISE EXCEPTION 'a mail is kept for 2 days, for the limits' USING ERRCODE = '55000';
                END IF;
                RETURN OLD;
              END IF;
              IF (NEW.id, NEW.account_id, NEW.purpose, NEW.email_lookup, NEW.locale, NEW.code_hash, NEW.requested_at)
                   IS DISTINCT FROM (OLD.id, OLD.account_id, OLD.purpose, OLD.email_lookup, OLD.locale, OLD.code_hash, OLD.requested_at)
                 OR OLD.used_at IS NOT NULL
                 OR NEW.wrong_tries < OLD.wrong_tries
                 OR (NEW.wrapped_dek IS NOT NULL
                     AND (NEW.wrapped_dek, NEW.code_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.code_enc))
                 OR (OLD.sent_at IS NOT NULL AND NEW.sent_at IS DISTINCT FROM OLD.sent_at)
                 OR (OLD.given_up_at IS NOT NULL AND NEW.given_up_at IS DISTINCT FROM OLD.given_up_at) THEN
                RAISE EXCEPTION 'a mail is only sent, tried, used or wiped' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.guard_account_mail() FROM PUBLIC',
            'CREATE TRIGGER guard_account_mail BEFORE UPDATE OR DELETE ON identity.account_mails FOR EACH ROW EXECUTE FUNCTION identity.guard_account_mail()',

            // Whether one more code may go to an address: 3 an hour, 10 a day, 2000 a day in all. Notices are not counted.
            <<<'SQL'
            CREATE FUNCTION identity.account_mail_budget(p_email_lookup text, p_now timestamptz) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT (SELECT count(*) FROM identity.account_mails m
                       WHERE m.email_lookup = p_email_lookup AND m.code_hash IS NOT NULL
                         AND m.requested_at > p_now - interval '1 hour') < 3
                 AND (SELECT count(*) FROM identity.account_mails m
                       WHERE m.email_lookup = p_email_lookup AND m.code_hash IS NOT NULL
                         AND m.requested_at > p_now - interval '1 day') < 10
                 AND (SELECT count(*) FROM identity.account_mails m
                       WHERE m.code_hash IS NOT NULL
                         AND m.requested_at >= (date_trunc('day', p_now AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')) < 2000
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.account_mail_budget(text, timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION citizen.email_open() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT NOT config.channel_paused('email')
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.email_open() IS 'D16: whether e-mail is open (not paused by an administrator); the citizen site says so before it promises a code by e-mail (ADR-0046).'",
            'REVOKE EXECUTE ON FUNCTION citizen.email_open() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.email_open() TO gms_citizen',

            // The signed-in account's own address (P2) and whether it is confirmed; no row with no live sign-in.
            <<<'SQL'
            CREATE FUNCTION citizen.account_email(p_session_hash text)
            RETURNS TABLE (email_enc text, confirmed boolean)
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
              RETURN QUERY SELECT a.email_enc, a.email_verified_at IS NOT NULL
                FROM identity.citizen_accounts a WHERE a.id = s.account_id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.account_email(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.account_email(text) TO gms_citizen',

            // A code to confirm the signed-in account's address. False with no live sign-in, no address, or one already confirmed.
            <<<'SQL'
            CREATE FUNCTION citizen.start_email_confirmation(
                p_mail_id uuid, p_session_hash text, p_locale text, p_code_hash text, p_wrapped_dek text, p_code_enc text)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              s identity.citizen_sign_ins;
              a identity.citizen_accounts;
            BEGIN
              IF p_mail_id IS NULL OR p_code_hash IS NULL OR p_wrapped_dek IS NULL OR p_code_enc IS NULL
                 OR p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'a mail has an id, a language, a code hash and a sealed code' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN false;
              END IF;
              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = s.account_id FOR UPDATE;
              IF a.email_lookup IS NULL OR a.email_verified_at IS NOT NULL THEN
                RETURN false;
              END IF;

              PERFORM pg_advisory_xact_lock(hashtextextended('identity.account_mails:' || a.email_lookup, 0));
              IF NOT identity.account_mail_budget(a.email_lookup, t) THEN
                RAISE EXCEPTION 'too many codes for this address' USING ERRCODE = '54000';
              END IF;

              INSERT INTO identity.account_mails (id, account_id, purpose, email_lookup, locale, code_hash, wrapped_dek, code_enc, requested_at)
              VALUES (p_mail_id, a.id, 'confirm', a.email_lookup, p_locale, p_code_hash, p_wrapped_dek, p_code_enc, t);
              PERFORM audit.append('citizen', NULL, NULL, 'account_mail.requested', NULL,
                'identity.account_mails:' || p_mail_id::text, jsonb_build_object('purpose', 'confirm'), NULL);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.start_email_confirmation(uuid, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.start_email_confirmation(uuid, text, text, text, text, text) TO gms_citizen',

            // 'confirmed', 'wrong', 'taken' (another account confirmed the address first) or 'ended'.
            <<<'SQL'
            CREATE FUNCTION citizen.confirm_account_email(p_mail_id uuid, p_code_hash text, p_session_hash text) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              s identity.citizen_sign_ins;
              m identity.account_mails;
              a identity.citizen_accounts;
              tries integer;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN 'ended';
              END IF;
              SELECT x.* INTO m FROM identity.account_mails x
              WHERE x.id = p_mail_id AND x.purpose = 'confirm' AND x.account_id = s.account_id FOR UPDATE;
              IF m.id IS NULL OR m.used_at IS NOT NULL OR m.given_up_at IS NOT NULL OR m.wrong_tries >= 5
                 OR m.requested_at < t - interval '15 minutes' THEN
                RETURN 'ended';
              END IF;

              IF p_code_hash IS NULL OR m.code_hash IS DISTINCT FROM p_code_hash THEN
                tries := m.wrong_tries + 1;
                UPDATE identity.account_mails
                SET wrong_tries = tries,
                    wrapped_dek = CASE WHEN tries < 5 THEN wrapped_dek END,
                    code_enc = CASE WHEN tries < 5 THEN code_enc END,
                    claimed_at = CASE WHEN tries < 5 THEN claimed_at END,
                    given_up_at = CASE WHEN tries >= 5 AND sent_at IS NULL THEN t ELSE given_up_at END
                WHERE id = m.id;
                PERFORM audit.append('citizen', NULL, NULL, 'account_mail.wrong_code', NULL,
                  'identity.account_mails:' || m.id::text, jsonb_build_object('tries', tries), NULL);
                RETURN 'wrong';
              END IF;

              PERFORM pg_advisory_xact_lock(hashtextextended('identity.account_mails:' || m.email_lookup, 0));
              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = m.account_id FOR UPDATE;
              IF a.email_lookup IS DISTINCT FROM m.email_lookup THEN
                RETURN 'ended';
              END IF;
              UPDATE identity.account_mails SET used_at = t, wrapped_dek = NULL, code_enc = NULL, claimed_at = NULL WHERE id = m.id;
              IF a.email_verified_at IS NOT NULL THEN
                RETURN 'confirmed';
              END IF;
              IF EXISTS (SELECT 1 FROM identity.citizen_accounts o
                          WHERE o.email_lookup = m.email_lookup AND o.email_verified_at IS NOT NULL AND o.id <> a.id) THEN
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.email_taken', NULL,
                  'identity.citizen_accounts:' || a.id::text, '{}'::jsonb, NULL);
                RETURN 'taken';
              END IF;

              UPDATE identity.citizen_accounts SET email_verified_at = t WHERE id = a.id;
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.email_confirmed', NULL,
                'identity.citizen_accounts:' || a.id::text, '{}'::jsonb, NULL);
              RETURN 'confirmed';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.confirm_account_email(uuid, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.confirm_account_email(uuid, text, text) TO gms_citizen',

            // A code to reset a password, for an account with a confirmed address. It answers nothing either way.
            <<<'SQL'
            CREATE FUNCTION citizen.start_password_reset(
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
            'REVOKE EXECUTE ON FUNCTION citizen.start_password_reset(uuid, text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.start_password_reset(uuid, text, text, text, text, text, text) TO gms_citizen',

            // True only for a right code: the new verifier is set, the wrong tries cleared, every sign-in ended, a notice queued.
            <<<'SQL'
            CREATE FUNCTION citizen.reset_password(p_mail_id uuid, p_code_hash text, p_password_salt text, p_password_verifier text)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              t timestamptz := clock_timestamp();
              m identity.account_mails;
              a identity.citizen_accounts;
              tries integer;
            BEGIN
              IF p_password_salt IS NULL OR p_password_salt !~ '^[0-9a-f]{32}$'
                 OR p_password_verifier IS NULL OR p_password_verifier = '' THEN
                RAISE EXCEPTION 'a password has a salt of 32 hex characters and a verifier' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT x.* INTO m FROM identity.account_mails x WHERE x.id = p_mail_id AND x.purpose = 'reset' FOR UPDATE;
              IF m.id IS NULL OR m.used_at IS NOT NULL OR m.given_up_at IS NOT NULL OR m.wrong_tries >= 5
                 OR m.requested_at < t - interval '15 minutes' THEN
                RETURN false;
              END IF;

              IF p_code_hash IS NULL OR m.code_hash IS DISTINCT FROM p_code_hash THEN
                tries := m.wrong_tries + 1;
                UPDATE identity.account_mails
                SET wrong_tries = tries,
                    wrapped_dek = CASE WHEN tries < 5 THEN wrapped_dek END,
                    code_enc = CASE WHEN tries < 5 THEN code_enc END,
                    claimed_at = CASE WHEN tries < 5 THEN claimed_at END,
                    given_up_at = CASE WHEN tries >= 5 AND sent_at IS NULL THEN t ELSE given_up_at END
                WHERE id = m.id;
                PERFORM audit.append('citizen', NULL, NULL, 'account_mail.wrong_code', NULL,
                  'identity.account_mails:' || m.id::text, jsonb_build_object('tries', tries), NULL);
                RETURN false;
              END IF;

              SELECT c.* INTO a FROM identity.citizen_accounts c WHERE c.id = m.account_id FOR UPDATE;
              IF a.email_lookup IS DISTINCT FROM m.email_lookup OR a.email_verified_at IS NULL THEN
                RETURN false;
              END IF;

              UPDATE identity.account_mails SET used_at = t, wrapped_dek = NULL, code_enc = NULL, claimed_at = NULL WHERE id = m.id;
              UPDATE identity.citizen_accounts
              SET password_hash = encode(sha256(convert_to(p_password_verifier, 'UTF8')), 'hex'), password_salt = p_password_salt,
                  wrong_tries = 0, paused_until = NULL
              WHERE id = a.id;
              UPDATE identity.citizen_sign_ins SET ended_at = t, ended_why = 'ended' WHERE account_id = a.id AND ended_at IS NULL;
              INSERT INTO identity.account_mails (id, account_id, purpose, email_lookup, locale, requested_at)
              VALUES (gen_random_uuid(), a.id, 'password_changed', a.email_lookup, m.locale, t);
              PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.password_reset', NULL,
                'identity.citizen_accounts:' || a.id::text, '{}'::jsonb, NULL);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.reset_password(uuid, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.reset_password(uuid, text, text, text) TO gms_citizen',

            // The sender claims the mails to send, after giving up those that can no longer be used.
            <<<'SQL'
            CREATE FUNCTION messaging.claim_account_mails(p_limit integer)
            RETURNS TABLE (id uuid, purpose text, locale text, wrapped_dek text, code_enc text, email_dek text, email_sealed text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              t timestamptz := clock_timestamp();
              r record;
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 500 THEN
                RAISE EXCEPTION 'a limit of 1 to 500' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE identity.account_mails m
                 SET given_up_at = t, claimed_at = NULL, wrapped_dek = NULL, code_enc = NULL
                FROM identity.citizen_accounts a
               WHERE a.id = m.account_id
                 AND m.sent_at IS NULL AND m.given_up_at IS NULL AND m.used_at IS NULL
                 AND (a.email_lookup IS DISTINCT FROM m.email_lookup
                      OR (m.code_hash IS NOT NULL AND (m.wrapped_dek IS NULL OR m.requested_at < t - interval '15 minutes'))
                      OR (m.code_hash IS NULL AND m.requested_at < t - interval '1 day'));

              FOR r IN
                SELECT m.id AS mail_id
                  FROM identity.account_mails m
                 WHERE m.sent_at IS NULL AND m.given_up_at IS NULL AND m.used_at IS NULL
                   AND (m.claimed_at IS NULL OR m.claimed_at < t - interval '1 minute')
                 ORDER BY m.requested_at
                 LIMIT p_limit
                 FOR UPDATE SKIP LOCKED
              LOOP
                UPDATE identity.account_mails m SET claimed_at = t WHERE m.id = r.mail_id;
                RETURN QUERY
                  SELECT m.id, m.purpose, m.locale, m.wrapped_dek, m.code_enc, a.email_dek, a.email_sealed
                    FROM identity.account_mails m JOIN identity.citizen_accounts a ON a.id = m.account_id
                   WHERE m.id = r.mail_id;
              END LOOP;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION messaging.claim_account_mails(integer) IS 'The sender claims the account mails to send, with the account''s own sealed address, after giving up those too old or for an address the account no longer has (ADR-0046).'",
            'REVOKE EXECUTE ON FUNCTION messaging.claim_account_mails(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_account_mails(integer) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION messaging.record_account_mail(p_mail_id uuid, p_sent boolean) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              m identity.account_mails;
            BEGIN
              SELECT x.* INTO m FROM identity.account_mails x WHERE x.id = p_mail_id FOR UPDATE;
              IF m.id IS NULL OR m.claimed_at IS NULL OR m.sent_at IS NOT NULL OR m.given_up_at IS NOT NULL OR m.used_at IS NOT NULL THEN
                RAISE EXCEPTION 'that mail is not claimed' USING ERRCODE = '55000';
              END IF;
              IF p_sent IS NULL THEN
                RAISE EXCEPTION 'sent or not' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF p_sent THEN
                UPDATE identity.account_mails
                SET sent_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, code_enc = NULL
                WHERE id = p_mail_id;
                PERFORM audit.append('system', NULL, NULL, 'account_mail.sent', NULL,
                  'identity.account_mails:' || p_mail_id::text, jsonb_build_object('purpose', m.purpose), NULL);
                RETURN 'sent';
              END IF;

              UPDATE identity.account_mails
              SET given_up_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, code_enc = NULL
              WHERE id = p_mail_id;
              PERFORM audit.append('system', NULL, NULL, 'account_mail.given_up', NULL,
                'identity.account_mails:' || p_mail_id::text, jsonb_build_object('purpose', m.purpose), NULL);
              RETURN 'failed';
            END
            $$
            SQL,
            "COMMENT ON FUNCTION messaging.record_account_mail(uuid, boolean) IS 'The sender records one try for an account mail: sent or given up; either way the sealed code is wiped (ADR-0046).'",
            'REVOKE EXECUTE ON FUNCTION messaging.record_account_mail(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_account_mail(uuid, boolean) TO gms_worker',

            // Old codes lose their sealed copy; rows go after 2 days.
            <<<'SQL'
            CREATE FUNCTION identity.tidy_account_mails() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              gone integer;
            BEGIN
              UPDATE identity.account_mails
              SET wrapped_dek = NULL, code_enc = NULL, claimed_at = NULL, given_up_at = clock_timestamp()
              WHERE used_at IS NULL AND wrapped_dek IS NOT NULL AND requested_at < clock_timestamp() - interval '15 minutes';

              DELETE FROM identity.account_mails WHERE requested_at < clock_timestamp() - interval '2 days';
              GET DIAGNOSTICS gone = ROW_COUNT;
              RETURN gone;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.tidy_account_mails() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION identity.tidy_account_mails() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION identity.tidy_account_mails()',
            'DROP FUNCTION messaging.record_account_mail(uuid, boolean)',
            'DROP FUNCTION messaging.claim_account_mails(integer)',
            'DROP FUNCTION citizen.reset_password(uuid, text, text, text)',
            'DROP FUNCTION citizen.start_password_reset(uuid, text, text, text, text, text, text)',
            'DROP FUNCTION citizen.confirm_account_email(uuid, text, text)',
            'DROP FUNCTION citizen.start_email_confirmation(uuid, text, text, text, text, text)',
            'DROP FUNCTION citizen.account_email(text)',
            'DROP FUNCTION citizen.email_open()',
            'DROP FUNCTION identity.account_mail_budget(text, timestamptz)',
            'DROP TABLE identity.account_mails',
            'DROP FUNCTION identity.guard_account_mail()',
        ]);
    }
};
