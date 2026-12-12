<?php

use App\Database\OwnerMigration;

/*
| Citizen accounts and phone OTP sign-in, part a (issue #370; domain model
| §4.1 M2; data-model.md §3 identity.citizen_accounts, §7 P2; threat model
| §5.3 pathway 2, TM-3.3, TM-3.5; notifications.md §9; ADR-0014; Q145).
|
| - identity.citizen_accounts: an identified filer's account. A phone
|   account is keyed by the number's blind index (HMAC with blind-index);
|   the number itself is P2. The Fayda columns wait for the Fayda sign-in.
|   No role reads the table; only the definer functions do.
| - identity.otp_challenges: one code asked for. Only the code's keyed
|   hash is kept, bound to the challenge. The number and the code are
|   sealed with contact-kek for the sender, and the P2 number waits for the
|   account; all are wiped once the code is used, spent or past its time.
| - citizen.start_phone_otp(...), for gms_citizen: 3 codes per number per
|   hour, 10 per 24 hours, and a budget of 2000 codes a day across all
|   numbers (54000 past any of them).
| - citizen.verify_phone_otp(challenge, code hash), for gms_citizen: 5
|   minutes, once, 5 wrong tries. A wrong code returns NULL and counts; the
|   right one finds or makes the account and returns it.
| - identity.tidy_otp_challenges(), for gms_worker: wipes what a code no
|   longer needs and deletes challenges after 2 days.
| - The audit never holds the number or the code.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.citizen_accounts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL CHECK (kind IN ('phone', 'fayda')),
                phone_lookup text UNIQUE,
                phone_enc text,
                fayda_sub_lookup text UNIQUE,
                fayda_sub_enc text,
                display_name_enc text,
                preferred_locale text NOT NULL CHECK (preferred_locale IN ('har', 'om', 'am', 'en')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                verified_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                last_sign_in_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT citizen_accounts_phone CHECK (kind <> 'phone' OR phone_lookup IS NOT NULL),
                CONSTRAINT citizen_accounts_fayda CHECK (kind <> 'fayda' OR fayda_sub_lookup IS NOT NULL),
                CONSTRAINT citizen_accounts_phone_pair CHECK ((phone_lookup IS NULL) = (phone_enc IS NULL)),
                CONSTRAINT citizen_accounts_fayda_pair CHECK ((fayda_sub_lookup IS NULL) = (fayda_sub_enc IS NULL))
            )
            SQL,
            "COMMENT ON TABLE identity.citizen_accounts IS 'Identified filers (domain model §4.1; Q145). Phone accounts are keyed by the number''s blind index; the number is P2. No role reads it; only definer functions.'",
            'ALTER TABLE identity.citizen_accounts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.citizen_accounts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION identity.guard_citizen_account() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'citizen accounts are not deleted here' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.kind, NEW.phone_lookup, NEW.fayda_sub_lookup, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.kind, OLD.phone_lookup, OLD.fayda_sub_lookup, OLD.created_at) THEN
                RAISE EXCEPTION 'an account keeps its kind and keys' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.guard_citizen_account() FROM PUBLIC',
            'CREATE TRIGGER guard_citizen_account BEFORE UPDATE OR DELETE ON identity.citizen_accounts FOR EACH ROW EXECUTE FUNCTION identity.guard_citizen_account()',

            <<<'SQL'
            CREATE TABLE identity.otp_challenges (
                id uuid PRIMARY KEY,
                phone_lookup text NOT NULL,
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                code_hash text NOT NULL,
                phone_p2 text,
                wrapped_dek text,
                phone_enc text,
                code_enc text,
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                claimed_at timestamptz,
                sent_at timestamptz,
                given_up_at timestamptz,
                wrong_tries smallint NOT NULL DEFAULT 0 CHECK (wrong_tries BETWEEN 0 AND 5),
                used_at timestamptz,
                account_id uuid REFERENCES identity.citizen_accounts (id),
                CONSTRAINT otp_challenges_one_end CHECK (sent_at IS NULL OR given_up_at IS NULL),
                CONSTRAINT otp_challenges_used_by CHECK ((used_at IS NULL) = (account_id IS NULL)),
                CONSTRAINT otp_challenges_sealed_together CHECK (
                    (wrapped_dek IS NULL) = (phone_enc IS NULL) AND (phone_enc IS NULL) = (code_enc IS NULL)),
                CONSTRAINT otp_challenges_sealed_until_sent CHECK (
                    wrapped_dek IS NULL OR (sent_at IS NULL AND given_up_at IS NULL AND used_at IS NULL AND wrong_tries < 5)),
                CONSTRAINT otp_challenges_p2_until_used CHECK (phone_p2 IS NULL OR (used_at IS NULL AND wrong_tries < 5))
            )
            SQL,
            "COMMENT ON TABLE identity.otp_challenges IS 'Phone OTP codes (notifications.md §9; Q145): only the keyed hash of the code, bound to the challenge. The sealed number and code and the P2 number are wiped once not needed; rows go after 2 days.'",
            'CREATE INDEX otp_challenges_phone_idx ON identity.otp_challenges (phone_lookup, requested_at)',
            'CREATE INDEX otp_challenges_requested_idx ON identity.otp_challenges (requested_at)',
            'ALTER TABLE identity.otp_challenges ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.otp_challenges FORCE ROW LEVEL SECURITY',

            // What was asked never changes; the secrets are only wiped; a used code stays used; tries only go up.
            <<<'SQL'
            CREATE FUNCTION identity.guard_otp_challenge() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                IF OLD.requested_at >= clock_timestamp() - interval '2 days' THEN
                  RAISE EXCEPTION 'a code is kept for 2 days, for the limits' USING ERRCODE = '55000';
                END IF;
                RETURN OLD;
              END IF;
              IF (NEW.id, NEW.phone_lookup, NEW.locale, NEW.code_hash, NEW.requested_at)
                   IS DISTINCT FROM (OLD.id, OLD.phone_lookup, OLD.locale, OLD.code_hash, OLD.requested_at)
                 OR OLD.used_at IS NOT NULL
                 OR NEW.wrong_tries < OLD.wrong_tries
                 OR (NEW.phone_p2 IS NOT NULL AND NEW.phone_p2 IS DISTINCT FROM OLD.phone_p2)
                 OR (NEW.wrapped_dek IS NOT NULL
                     AND (NEW.wrapped_dek, NEW.phone_enc, NEW.code_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.phone_enc, OLD.code_enc))
                 OR (OLD.sent_at IS NOT NULL AND NEW.sent_at IS DISTINCT FROM OLD.sent_at)
                 OR (OLD.given_up_at IS NOT NULL AND NEW.given_up_at IS DISTINCT FROM OLD.given_up_at) THEN
                RAISE EXCEPTION 'a code is only sent, tried, used or wiped' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.guard_otp_challenge() FROM PUBLIC',
            'CREATE TRIGGER guard_otp_challenge BEFORE UPDATE OR DELETE ON identity.otp_challenges FOR EACH ROW EXECUTE FUNCTION identity.guard_otp_challenge()',

            <<<'SQL'
            CREATE FUNCTION citizen.start_phone_otp(p_challenge_id uuid, p_phone_lookup text, p_locale text, p_code_hash text,
                                                    p_phone_p2 text, p_wrapped_dek text, p_phone_enc text, p_code_enc text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              -- One number at a time, so two requests cannot both pass a limit.
              PERFORM pg_advisory_xact_lock(hashtextextended('identity.otp_challenges:' || p_phone_lookup, 0));

              IF (SELECT count(*) FROM identity.otp_challenges q
                  WHERE q.phone_lookup = p_phone_lookup AND q.requested_at > clock_timestamp() - interval '1 hour') >= 3 THEN
                RAISE EXCEPTION 'three codes an hour for one number' USING ERRCODE = 'program_limit_exceeded';
              END IF;
              IF (SELECT count(*) FROM identity.otp_challenges q
                  WHERE q.phone_lookup = p_phone_lookup AND q.requested_at > clock_timestamp() - interval '1 day') >= 10 THEN
                RAISE EXCEPTION 'ten codes a day for one number' USING ERRCODE = 'program_limit_exceeded';
              END IF;
              IF (SELECT count(*) FROM identity.otp_challenges q
                  WHERE q.requested_at >= (date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')) >= 2000 THEN
                RAISE EXCEPTION 'the daily budget of codes is spent' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO identity.otp_challenges (id, phone_lookup, locale, code_hash, phone_p2, wrapped_dek, phone_enc, code_enc)
              VALUES (p_challenge_id, p_phone_lookup, p_locale, p_code_hash, p_phone_p2, p_wrapped_dek, p_phone_enc, p_code_enc);

              PERFORM audit.append('citizen', NULL, NULL, 'otp.requested', NULL,
                'identity.otp_challenges:' || p_challenge_id::text, '{}'::jsonb, NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.verify_phone_otp(p_challenge_id uuid, p_code_hash text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              q identity.otp_challenges;
              account uuid;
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

              UPDATE identity.otp_challenges
              SET used_at = clock_timestamp(), account_id = account, phone_p2 = NULL,
                  wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL, claimed_at = NULL
              WHERE id = q.id;
              PERFORM audit.append('citizen', NULL, NULL, 'otp.verified', NULL,
                'identity.citizen_accounts:' || account::text, jsonb_build_object('challenge', q.id), NULL);

              RETURN account;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.verify_phone_otp(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.verify_phone_otp(uuid, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION identity.tidy_otp_challenges() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              gone integer;
            BEGIN
              UPDATE identity.otp_challenges
              SET phone_p2 = NULL, wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL, claimed_at = NULL,
                  given_up_at = CASE WHEN sent_at IS NULL THEN coalesce(given_up_at, clock_timestamp()) END
              WHERE used_at IS NULL AND requested_at < clock_timestamp() - interval '5 minutes'
                AND (phone_p2 IS NOT NULL OR wrapped_dek IS NOT NULL);

              DELETE FROM identity.otp_challenges WHERE requested_at < clock_timestamp() - interval '2 days';
              GET DIAGNOSTICS gone = ROW_COUNT;
              RETURN gone;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.tidy_otp_challenges() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION identity.tidy_otp_challenges() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION identity.tidy_otp_challenges()',
            'DROP FUNCTION citizen.verify_phone_otp(uuid, text)',
            'DROP FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text)',
            'DROP TABLE identity.otp_challenges',
            'DROP FUNCTION identity.guard_otp_challenge()',
            'DROP TABLE identity.citizen_accounts',
            'DROP FUNCTION identity.guard_citizen_account()',
        ]);
    }
};
