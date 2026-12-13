<?php

use App\Database\OwnerMigration;

/*
| A budget of codes per block of numbers (issue #691; threat model TM-3.5;
| ADR-0014; Q191).
|
| - citizen.start_phone_otp kept 3 codes an hour and 10 a day per number
|   and 2000 a day in all. A run through many numbers of one block could
|   spend the day's 2000 within the hour and stop sign-in for everyone.
| - identity.otp_challenges gains phone_prefix: +251 and the first three
|   digits of the number, a block of about a million numbers. It names no
|   one, and goes with the row after 2 days.
| - citizen.start_phone_otp takes the prefix and refuses (54000) the 101st
|   code an hour for one block. The old signature is dropped, so no caller
|   can skip the budget.
| - down() drops the new function, index and column, and puts the old
|   function back as it was.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "ALTER TABLE identity.otp_challenges ADD COLUMN phone_prefix text CHECK (phone_prefix ~ '^\\+251[79][0-9]{2}$')",
            'CREATE INDEX otp_challenges_prefix_requested ON identity.otp_challenges (phone_prefix, requested_at)',
            'DROP FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text)',

            <<<'SQL'
            CREATE FUNCTION citizen.start_phone_otp(p_challenge_id uuid, p_phone_lookup text, p_phone_prefix text, p_locale text, p_code_hash text,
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
              -- Threat model TM-3.5: a run through one block of numbers cannot spend the day's budget for everyone.
              IF p_phone_prefix IS NULL THEN
                RAISE EXCEPTION 'a code needs the block of its number' USING ERRCODE = '22023';
              END IF;
              IF (SELECT count(*) FROM identity.otp_challenges q
                  WHERE q.phone_prefix = p_phone_prefix AND q.requested_at > clock_timestamp() - interval '1 hour') >= 100 THEN
                RAISE EXCEPTION 'a hundred codes an hour for one block of numbers' USING ERRCODE = 'program_limit_exceeded';
              END IF;
              IF (SELECT count(*) FROM identity.otp_challenges q
                  WHERE q.requested_at >= (date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')) >= 2000 THEN
                RAISE EXCEPTION 'the daily budget of codes is spent' USING ERRCODE = 'program_limit_exceeded';
              END IF;

              INSERT INTO identity.otp_challenges (id, phone_lookup, phone_prefix, locale, code_hash, phone_p2, wrapped_dek, phone_enc, code_enc)
              VALUES (p_challenge_id, p_phone_lookup, p_phone_prefix, p_locale, p_code_hash, p_phone_p2, p_wrapped_dek, p_phone_enc, p_code_enc);

              PERFORM audit.append('citizen', NULL, NULL, 'otp.requested', NULL,
                'identity.otp_challenges:' || p_challenge_id::text, '{}'::jsonb, NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.start_phone_otp(uuid, text, text, text, text, text, text, text, text)',
            'DROP INDEX identity.otp_challenges_prefix_requested',
            'ALTER TABLE identity.otp_challenges DROP COLUMN phone_prefix',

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
        ]);
    }
};
