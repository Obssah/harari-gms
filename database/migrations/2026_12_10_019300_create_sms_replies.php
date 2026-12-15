<?php

use App\Database\OwnerMigration;

/*
| Replies to text messages (ADR-0036 points 3 and 6; part b1; issue
| #1012; Q288).
|
| - messaging.sms_replies: one row per reply. The citizen site, which
|   takes the aggregator's webhook, seals the sender's number with
|   contact-kek (it can wrap, not unwrap) and names the reply's kind and
|   language; only the sender opens the number. Once sent or given up,
|   the sealed fields are wiped and only the kind and dates stay.
| - citizen.queue_sms_reply(kind, locale, sealed number), for gms_citizen:
|   only while the D13 flag channel.sms_inbound is on.
| - messaging.claim_sms_replies(limit), for gms_worker: gives up the
|   replies older than an hour, then claims the due ones, each with the
|   shown GMS hotline number for the help reply's text.
| - messaging.record_sms_reply(id, sent), for gms_worker: sent wipes the
|   sealed fields; a failure retries twice, 2 and 4 minutes later, then
|   gives up and wipes them. Each end is on the audit chain, with the kind
|   only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.sms_replies (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL CHECK (kind ~ '^[a-z][a-z_]{0,39}$'),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                wrapped_dek text,
                contact_enc text,
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                attempts smallint NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 3),
                claimed_at timestamptz,
                sent_at timestamptz,
                given_up_at timestamptz,
                CONSTRAINT sms_replies_one_end CHECK (sent_at IS NULL OR given_up_at IS NULL),
                CONSTRAINT sms_replies_sealed_while_pending CHECK (
                    (sent_at IS NULL AND given_up_at IS NULL) = (wrapped_dek IS NOT NULL AND contact_enc IS NOT NULL)
                    AND (wrapped_dek IS NULL) = (contact_enc IS NULL))
            )
            SQL,
            "COMMENT ON TABLE messaging.sms_replies IS 'Replies to text messages to the short code (ADR-0036; Q288). The number is sealed with contact-kek and wiped once sent or given up; the text is never stored.'",
            'CREATE INDEX sms_replies_pending_idx ON messaging.sms_replies (available_at) WHERE sent_at IS NULL AND given_up_at IS NULL',
            'ALTER TABLE messaging.sms_replies ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.sms_replies FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION messaging.guard_sms_reply() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'SMS replies are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.kind, NEW.locale, NEW.requested_at) IS DISTINCT FROM (OLD.id, OLD.kind, OLD.locale, OLD.requested_at)
                 OR OLD.sent_at IS NOT NULL OR OLD.given_up_at IS NOT NULL
                 OR (NEW.wrapped_dek IS NOT NULL
                     AND (NEW.wrapped_dek, NEW.contact_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.contact_enc)) THEN
                RAISE EXCEPTION 'an SMS reply is only sent or given up, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.guard_sms_reply() FROM PUBLIC',
            'CREATE TRIGGER guard_sms_reply BEFORE UPDATE OR DELETE ON messaging.sms_replies FOR EACH ROW EXECUTE FUNCTION messaging.guard_sms_reply()',

            <<<'SQL'
            CREATE FUNCTION citizen.queue_sms_reply(p_kind text, p_locale text, p_wrapped_dek text, p_contact_enc text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              reply uuid;
            BEGIN
              IF NOT config.feature_enabled('channel.sms_inbound') THEN
                RAISE EXCEPTION 'text messages are not taken now' USING ERRCODE = 'feature_not_supported';
              END IF;
              INSERT INTO messaging.sms_replies (kind, locale, wrapped_dek, contact_enc)
              VALUES (p_kind, p_locale, p_wrapped_dek, p_contact_enc)
              RETURNING id INTO reply;
              RETURN reply;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.queue_sms_reply(text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.queue_sms_reply(text, text, text, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION messaging.claim_sms_replies(p_limit integer)
            RETURNS TABLE (id uuid, kind text, locale text, wrapped_dek text, contact_enc text, hotline text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              r record;
            BEGIN
              FOR r IN
                UPDATE messaging.sms_replies q
                SET given_up_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL
                WHERE q.sent_at IS NULL AND q.given_up_at IS NULL AND q.requested_at < clock_timestamp() - interval '1 hour'
                RETURNING q.id, q.kind
              LOOP
                PERFORM audit.append('system', NULL, NULL, 'sms_reply.given_up', NULL,
                  'messaging.sms_replies:' || r.id::text, jsonb_build_object('kind', r.kind), NULL);
              END LOOP;
              RETURN QUERY
                WITH due AS (
                  SELECT q.id FROM messaging.sms_replies q
                  WHERE q.sent_at IS NULL AND q.given_up_at IS NULL AND q.available_at <= clock_timestamp()
                    AND (q.claimed_at IS NULL OR q.claimed_at < clock_timestamp() - interval '15 minutes')
                  ORDER BY q.requested_at, q.id
                  LIMIT p_limit
                  FOR UPDATE SKIP LOCKED
                )
                UPDATE messaging.sms_replies q SET claimed_at = clock_timestamp()
                FROM due WHERE q.id = due.id
                RETURNING q.id, q.kind, q.locale, q.wrapped_dek, q.contact_enc,
                  (SELECT h.number FROM config.hotlines h WHERE h.kind = 'gms' AND h.shown);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_sms_replies(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_sms_replies(integer) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION messaging.record_sms_reply(p_id uuid, p_sent boolean) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              q messaging.sms_replies;
            BEGIN
              SELECT * INTO q FROM messaging.sms_replies WHERE id = p_id FOR UPDATE;
              IF NOT FOUND OR q.claimed_at IS NULL OR q.sent_at IS NOT NULL OR q.given_up_at IS NOT NULL THEN
                RAISE EXCEPTION 'that SMS reply is not claimed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_sent THEN
                UPDATE messaging.sms_replies
                SET sent_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL
                WHERE id = p_id;
                PERFORM audit.append('system', NULL, NULL, 'sms_reply.sent', NULL,
                  'messaging.sms_replies:' || p_id::text, jsonb_build_object('kind', q.kind), NULL);
                RETURN 'sent';
              END IF;
              IF q.attempts + 1 >= 3 THEN
                UPDATE messaging.sms_replies
                SET attempts = q.attempts + 1, given_up_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL
                WHERE id = p_id;
                PERFORM audit.append('system', NULL, NULL, 'sms_reply.given_up', NULL,
                  'messaging.sms_replies:' || p_id::text, jsonb_build_object('kind', q.kind), NULL);
                RETURN 'failed';
              END IF;
              UPDATE messaging.sms_replies
              SET attempts = q.attempts + 1, claimed_at = NULL,
                  available_at = clock_timestamp() + make_interval(mins => 2 * (q.attempts + 1))
              WHERE id = p_id;
              RETURN 'queued';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.record_sms_reply(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_sms_reply(uuid, boolean) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.record_sms_reply(uuid, boolean)',
            'DROP FUNCTION messaging.claim_sms_replies(integer)',
            'DROP FUNCTION citizen.queue_sms_reply(text, text, text, text)',
            'DROP TABLE messaging.sms_replies',
            'DROP FUNCTION messaging.guard_sms_reply()',
        ]);
    }
};
