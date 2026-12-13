<?php

use App\Database\OwnerMigration;

/*
| After the right PIN, the citizen sees how many wrong PINs were tried
| since the receipt was last opened (issue #699; threat model TM-3.3).
|
| - identity.receipts.failed_since_open counts every wrong PIN checked
|   since the last opening. Unlike failed_attempts it is not reset by a
|   lock, only by an opening. Tries refused while the receipt is locked
|   never reach the PIN check and are not counted.
| - citizen.receipt_attempt returns it with each proof, then resets it.
|   The return type changes, so the function is dropped and created again
|   with the same grant; down() restores the 000900 text byte for byte.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE identity.receipts ADD COLUMN failed_since_open integer NOT NULL DEFAULT 0 CHECK (failed_since_open BETWEEN 0 AND 1000000)',
            "COMMENT ON COLUMN identity.receipts.failed_since_open IS 'Wrong PINs checked since the receipt was last opened (TM-3.3); shown to the citizen at the next opening, then reset.'",
            'DROP FUNCTION citizen.receipt_attempt(uuid, boolean)',

            // ADR-0017 control 4 as before; TM-3.3: the count of wrong PINs
            // since the last opening goes with each proof, then is reset.
            <<<'SQL'
            CREATE FUNCTION citizen.receipt_attempt(p_receipt_id uuid, p_ok boolean)
            RETURNS TABLE (case_id uuid, proof text, expires_at timestamptz, locked_until timestamptz, failed_since_open integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r identity.receipts;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              SELECT * INTO r FROM identity.receipts WHERE id = p_receipt_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such receipt' USING ERRCODE = 'no_data_found';
              END IF;

              IF r.locked_until > moment THEN
                RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
                RETURN;
              END IF;

              IF p_ok THEN
                UPDATE identity.receipts
                SET failed_attempts = 0, lock_level = 0, locked_until = NULL, failed_since_open = 0
                WHERE id = r.id;
                RETURN QUERY
                  SELECT rc.case_id, identity.make_proof(r.id, rc.case_id, expiry), expiry, NULL::timestamptz, r.failed_since_open
                  FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id
                  ORDER BY rc.case_id;
                RETURN;
              END IF;

              IF r.failed_attempts + 1 >= 5 THEN
                UPDATE identity.receipts
                SET failed_attempts = 0,
                    failed_since_open = least(r.failed_since_open + 1, 1000000),
                    lock_level = r.lock_level + 1,
                    locked_until = moment + least(interval '15 minutes' * power(2, r.lock_level), interval '24 hours')
                WHERE id = r.id
                RETURNING identity.receipts.locked_until INTO r.locked_until;
              ELSE
                UPDATE identity.receipts
                SET failed_attempts = r.failed_attempts + 1, failed_since_open = least(r.failed_since_open + 1, 1000000), locked_until = NULL
                WHERE id = r.id;
                r.locked_until := NULL;
              END IF;

              RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.receipt_attempt(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.receipt_attempt(uuid, boolean) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.receipt_attempt(uuid, boolean)',

            // ADR-0017 control 4: 5 failures lock for 15 minutes, then each
            // further lock doubles, up to 24 hours. A success resets both.
            // While locked, even the right PIN is refused.
            <<<'SQL'
            CREATE FUNCTION citizen.receipt_attempt(p_receipt_id uuid, p_ok boolean)
            RETURNS TABLE (case_id uuid, proof text, expires_at timestamptz, locked_until timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r identity.receipts;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              SELECT * INTO r FROM identity.receipts WHERE id = p_receipt_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such receipt' USING ERRCODE = 'no_data_found';
              END IF;

              IF r.locked_until > moment THEN
                RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until;
                RETURN;
              END IF;

              IF p_ok THEN
                UPDATE identity.receipts SET failed_attempts = 0, lock_level = 0, locked_until = NULL WHERE id = r.id;
                RETURN QUERY
                  SELECT rc.case_id, identity.make_proof(r.id, rc.case_id, expiry), expiry, NULL::timestamptz
                  FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id
                  ORDER BY rc.case_id;
                RETURN;
              END IF;

              IF r.failed_attempts + 1 >= 5 THEN
                UPDATE identity.receipts
                SET failed_attempts = 0,
                    lock_level = r.lock_level + 1,
                    locked_until = moment + least(interval '15 minutes' * power(2, r.lock_level), interval '24 hours')
                WHERE id = r.id
                RETURNING identity.receipts.locked_until INTO r.locked_until;
              ELSE
                UPDATE identity.receipts SET failed_attempts = r.failed_attempts + 1, locked_until = NULL WHERE id = r.id;
                r.locked_until := NULL;
              END IF;

              RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION citizen.receipt_attempt(uuid, boolean) TO gms_citizen',
            'ALTER TABLE identity.receipts DROP COLUMN failed_since_open',
        ]);
    }
};
