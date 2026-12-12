<?php

use App\Database\OwnerMigration;

/*
| The opt-in receipt copy (notifications.md §4 T1, §5.3, §5.4; ADR-0017
| control 6; issue #362; Q141). On A15, right after filing, the filer may
| ask for one copy of their receipt by SMS or email, to a phone or address
| they enter there. Never in discreet mode, never resent, and the text is
| never stored: only the fact of sending.
|
| - messaging.receipt_copies: one row per case, ever. The citizen site
|   seals the contact and the receipt with contact-kek (it can wrap, not
|   unwrap); only the sender opens them. Once sent or given up, the sealed
|   fields are wiped and only the dates stay.
| - citizen.request_receipt_copy(case, proof, lookup hash, channel, sealed
|   fields), for gms_citizen: in the case's language; the proof must open the case, the
|   lookup hash must be the case's own receipt, the case must be filed
|   within the hour and not in discreet mode.
| - messaging.claim_receipt_copies(limit, channel), for gms_worker: gives
|   up the copies older than an hour or now in discreet mode, then claims
|   the due ones (audited).
| - messaging.record_receipt_copy(case, sent), for gms_worker: sent wipes
|   the sealed fields; a failure retries twice, 10 and 20 minutes later,
|   then gives up and wipes them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.receipt_copies (
                case_id uuid PRIMARY KEY REFERENCES cases.cases (id),
                channel text NOT NULL CHECK (channel IN ('sms', 'email')),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                wrapped_dek text,
                contact_enc text,
                receipt_enc text,
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                attempts smallint NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 3),
                claimed_at timestamptz,
                sent_at timestamptz,
                given_up_at timestamptz,
                CONSTRAINT receipt_copies_one_end CHECK (sent_at IS NULL OR given_up_at IS NULL),
                CONSTRAINT receipt_copies_sealed_while_pending CHECK (
                    (sent_at IS NULL AND given_up_at IS NULL)
                    = (wrapped_dek IS NOT NULL AND contact_enc IS NOT NULL AND receipt_enc IS NOT NULL)
                    AND (wrapped_dek IS NULL) = (contact_enc IS NULL)
                    AND (contact_enc IS NULL) = (receipt_enc IS NULL))
            )
            SQL,
            "COMMENT ON TABLE messaging.receipt_copies IS 'The opt-in receipt copy (notifications.md §5.4; Q141): one per case, ever. The contact and receipt are sealed with contact-kek and wiped once sent or given up; the text is never stored.'",
            'CREATE INDEX receipt_copies_pending_idx ON messaging.receipt_copies (channel, available_at) WHERE sent_at IS NULL AND given_up_at IS NULL',
            'ALTER TABLE messaging.receipt_copies ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.receipt_copies FORCE ROW LEVEL SECURITY',

            // What was asked never changes; an ended copy never comes back.
            <<<'SQL'
            CREATE FUNCTION messaging.guard_receipt_copy() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'receipt copies are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.case_id, NEW.channel, NEW.locale, NEW.requested_at)
                   IS DISTINCT FROM (OLD.case_id, OLD.channel, OLD.locale, OLD.requested_at)
                 OR OLD.sent_at IS NOT NULL OR OLD.given_up_at IS NOT NULL
                 OR (NEW.wrapped_dek IS NOT NULL
                     AND (NEW.wrapped_dek, NEW.contact_enc, NEW.receipt_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.contact_enc, OLD.receipt_enc)) THEN
                RAISE EXCEPTION 'a receipt copy is only sent or given up, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.guard_receipt_copy() FROM PUBLIC',
            'CREATE TRIGGER guard_receipt_copy BEFORE UPDATE OR DELETE ON messaging.receipt_copies FOR EACH ROW EXECUTE FUNCTION messaging.guard_receipt_copy()',

            <<<'SQL'
            CREATE FUNCTION citizen.request_receipt_copy(p_case_id uuid, p_proof text, p_lookup_hash text, p_channel text,
                                                         p_wrapped_dek text, p_contact_enc text, p_receipt_enc text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              receipt uuid;
              c cases.cases;
            BEGIN
              receipt := identity.check_proof(p_proof, p_case_id);
              IF receipt IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM identity.receipts r WHERE r.id = receipt AND r.lookup_hash = p_lookup_hash) THEN
                RAISE EXCEPTION 'that is not the receipt of this case' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.created_at < clock_timestamp() - interval '1 hour' THEN
                RAISE EXCEPTION 'a receipt copy is asked for on the receipt screen, within the hour' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF messaging.discreet_now(p_case_id) THEN
                RAISE EXCEPTION 'no receipt copy in discreet mode' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO messaging.receipt_copies (case_id, channel, locale, wrapped_dek, contact_enc, receipt_enc)
              VALUES (p_case_id, p_channel, coalesce(c.locale, 'en'), p_wrapped_dek, p_contact_enc, p_receipt_enc);

              PERFORM audit.append('citizen', NULL, NULL, 'receipt_copy.requested', p_case_id,
                'messaging.receipt_copies:' || p_case_id::text, jsonb_build_object('channel', p_channel), NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.request_receipt_copy(uuid, text, text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.request_receipt_copy(uuid, text, text, text, text, text, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION messaging.claim_receipt_copies(p_limit integer, p_channel text)
            RETURNS TABLE (case_id uuid, channel text, locale text, wrapped_dek text, contact_enc text, receipt_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              r record;
            BEGIN
              FOR r IN
                UPDATE messaging.receipt_copies q
                SET given_up_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL
                WHERE q.sent_at IS NULL AND q.given_up_at IS NULL
                  AND (q.requested_at < clock_timestamp() - interval '1 hour' OR messaging.discreet_now(q.case_id))
                RETURNING q.case_id
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'receipt_copy.given_up', r.case_id,
                  'messaging.receipt_copies:' || r.case_id::text, '{}'::jsonb, NULL);
              END LOOP;

              FOR r IN
                WITH due AS (
                  SELECT q.case_id FROM messaging.receipt_copies q
                  WHERE q.channel = p_channel AND q.sent_at IS NULL AND q.given_up_at IS NULL
                    AND q.available_at <= clock_timestamp()
                    AND (q.claimed_at IS NULL OR q.claimed_at < clock_timestamp() - interval '15 minutes')
                  ORDER BY q.requested_at, q.case_id
                  LIMIT p_limit
                  FOR UPDATE SKIP LOCKED
                )
                UPDATE messaging.receipt_copies q SET claimed_at = clock_timestamp()
                FROM due WHERE q.case_id = due.case_id
                RETURNING q.case_id, q.channel, q.locale, q.wrapped_dek, q.contact_enc, q.receipt_enc, q.requested_at
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'receipt_copy.claimed', r.case_id,
                  'messaging.receipt_copies:' || r.case_id::text, '{}'::jsonb, NULL);
                case_id := r.case_id;
                channel := r.channel;
                locale := r.locale;
                wrapped_dek := r.wrapped_dek;
                contact_enc := r.contact_enc;
                receipt_enc := r.receipt_enc;
                RETURN NEXT;
              END LOOP;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_receipt_copies(integer, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_receipt_copies(integer, text) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION messaging.record_receipt_copy(p_case_id uuid, p_sent boolean) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              q messaging.receipt_copies;
            BEGIN
              SELECT * INTO q FROM messaging.receipt_copies WHERE case_id = p_case_id FOR UPDATE;
              IF NOT FOUND OR q.claimed_at IS NULL OR q.sent_at IS NOT NULL OR q.given_up_at IS NOT NULL THEN
                RAISE EXCEPTION 'that receipt copy is not claimed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_sent THEN
                UPDATE messaging.receipt_copies
                SET sent_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL
                WHERE case_id = p_case_id;
                PERFORM audit.append('system', NULL, NULL, 'receipt_copy.sent', p_case_id,
                  'messaging.receipt_copies:' || p_case_id::text, jsonb_build_object('channel', q.channel), NULL);
                RETURN 'sent';
              END IF;

              IF q.attempts + 1 >= 3 THEN
                UPDATE messaging.receipt_copies
                SET attempts = q.attempts + 1, given_up_at = clock_timestamp(), claimed_at = NULL,
                    wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL
                WHERE case_id = p_case_id;
                PERFORM audit.append('system', NULL, NULL, 'receipt_copy.given_up', p_case_id,
                  'messaging.receipt_copies:' || p_case_id::text, '{}'::jsonb, NULL);
                RETURN 'failed';
              END IF;

              UPDATE messaging.receipt_copies
              SET attempts = q.attempts + 1, claimed_at = NULL,
                  available_at = clock_timestamp() + make_interval(mins => 10 * (q.attempts + 1))
              WHERE case_id = p_case_id;
              RETURN 'queued';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.record_receipt_copy(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_receipt_copy(uuid, boolean) TO gms_worker',

            // The receipt copy joins the D08 outside texts (§5.3), with only :receipt.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'citizen.receipt_copy' THEN ARRAY['receipt']
                WHEN 'staff.alert' THEN ARRAY['count']
                WHEN 'letter.opening' THEN ARRAY['date', 'reference']
                WHEN 'letter.t4.redirected' THEN ARRAY['contact', 'referral']
                WHEN 'letter.t4.referral_hours' THEN ARRAY['hours']
                WHEN 'letter.appeal_by' THEN ARRAY['date']
                WHEN 'letter.rate_by' THEN ARRAY['date']
                WHEN 'letter.t4.not_accepted' THEN '{}'::text[]
                WHEN 'letter.t12' THEN '{}'::text[]
                WHEN 'letter.t12.corrective_action' THEN '{}'::text[]
                WHEN 'letter.t17' THEN '{}'::text[]
                WHEN 'letter.t18' THEN '{}'::text[]
                WHEN 'letter.t20' THEN '{}'::text[]
                WHEN 'letter.reasons' THEN '{}'::text[]
                WHEN 'letter.closing' THEN '{}'::text[]
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141). Keep in step with TemplateLinter::VARIABLES.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'staff.alert' THEN ARRAY['count']
                WHEN 'letter.opening' THEN ARRAY['date', 'reference']
                WHEN 'letter.t4.redirected' THEN ARRAY['contact', 'referral']
                WHEN 'letter.t4.referral_hours' THEN ARRAY['hours']
                WHEN 'letter.appeal_by' THEN ARRAY['date']
                WHEN 'letter.rate_by' THEN ARRAY['date']
                WHEN 'letter.t4.not_accepted' THEN '{}'::text[]
                WHEN 'letter.t12' THEN '{}'::text[]
                WHEN 'letter.t12.corrective_action' THEN '{}'::text[]
                WHEN 'letter.t17' THEN '{}'::text[]
                WHEN 'letter.t18' THEN '{}'::text[]
                WHEN 'letter.t20' THEN '{}'::text[]
                WHEN 'letter.reasons' THEN '{}'::text[]
                WHEN 'letter.closing' THEN '{}'::text[]
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103). Keep in step with TemplateLinter::VARIABLES.'",
            'DROP FUNCTION messaging.record_receipt_copy(uuid, boolean)',
            'DROP FUNCTION messaging.claim_receipt_copies(integer, text)',
            'DROP FUNCTION citizen.request_receipt_copy(uuid, text, text, text, text, text, text)',
            'DROP TABLE messaging.receipt_copies',
            'DROP FUNCTION messaging.guard_receipt_copy()',
        ]);
    }
};
