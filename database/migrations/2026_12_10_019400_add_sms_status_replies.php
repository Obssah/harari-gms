<?php

use App\Database\OwnerMigration;

/*
| STATUS by text (ADR-0036 points 3 and 5; part b2; issue #1014).
|
| - messaging.sms_replies.detail_enc: what a status reply says (the public
|   stage and the expected date), sealed under the same data key as the
|   number. It is wiped with the number once the reply is sent or given
|   up, so the queue never keeps a case's stage next to a number.
| - citizen.queue_sms_reply takes the sealed detail as a fifth argument,
|   null for a reply without one.
| - messaging.claim_sms_replies returns it to the sender.
| - citizen.sms_case_discreet(case, proof), for gms_citizen: whether the
|   case is in discreet mode now. A case in discreet mode gets the same
|   reply as a wrong PIN.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE messaging.sms_replies ADD COLUMN detail_enc text',
            'ALTER TABLE messaging.sms_replies ADD CONSTRAINT sms_replies_detail_sealed CHECK (detail_enc IS NULL OR wrapped_dek IS NOT NULL)',
            "COMMENT ON COLUMN messaging.sms_replies.detail_enc IS 'What a status reply says, sealed with the number; wiped with it (ADR-0036 point 5).'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_sms_reply() RETURNS trigger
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
                     AND (NEW.wrapped_dek, NEW.contact_enc, NEW.detail_enc) IS DISTINCT FROM (OLD.wrapped_dek, OLD.contact_enc, OLD.detail_enc))
                 OR (NEW.wrapped_dek IS NULL AND NEW.detail_enc IS NOT NULL) THEN
                RAISE EXCEPTION 'an SMS reply is only sent or given up, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,

            'DROP FUNCTION citizen.queue_sms_reply(text, text, text, text)',
            <<<'SQL'
            CREATE FUNCTION citizen.queue_sms_reply(p_kind text, p_locale text, p_wrapped_dek text, p_contact_enc text, p_detail_enc text DEFAULT NULL) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              reply uuid;
            BEGIN
              IF NOT config.feature_enabled('channel.sms_inbound') THEN
                RAISE EXCEPTION 'text messages are not taken now' USING ERRCODE = 'feature_not_supported';
              END IF;
              INSERT INTO messaging.sms_replies (kind, locale, wrapped_dek, contact_enc, detail_enc)
              VALUES (p_kind, p_locale, p_wrapped_dek, p_contact_enc, p_detail_enc)
              RETURNING id INTO reply;
              RETURN reply;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.queue_sms_reply(text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.queue_sms_reply(text, text, text, text, text) TO gms_citizen',

            'DROP FUNCTION messaging.claim_sms_replies(integer)',
            <<<'SQL'
            CREATE FUNCTION messaging.claim_sms_replies(p_limit integer)
            RETURNS TABLE (id uuid, kind text, locale text, wrapped_dek text, contact_enc text, detail_enc text, hotline text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              r record;
            BEGIN
              FOR r IN
                UPDATE messaging.sms_replies q
                SET given_up_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL, detail_enc = NULL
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
                RETURNING q.id, q.kind, q.locale, q.wrapped_dek, q.contact_enc, q.detail_enc,
                  (SELECT h.number FROM config.hotlines h WHERE h.kind = 'gms' AND h.shown);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_sms_replies(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_sms_replies(integer) TO gms_worker',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.record_sms_reply(p_id uuid, p_sent boolean) RETURNS text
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
                SET sent_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, contact_enc = NULL, detail_enc = NULL
                WHERE id = p_id;
                PERFORM audit.append('system', NULL, NULL, 'sms_reply.sent', NULL,
                  'messaging.sms_replies:' || p_id::text, jsonb_build_object('kind', q.kind), NULL);
                RETURN 'sent';
              END IF;
              IF q.attempts + 1 >= 3 THEN
                UPDATE messaging.sms_replies
                SET attempts = q.attempts + 1, given_up_at = clock_timestamp(), claimed_at = NULL,
                    wrapped_dek = NULL, contact_enc = NULL, detail_enc = NULL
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

            <<<'SQL'
            CREATE FUNCTION citizen.sms_case_discreet(p_case_id uuid, p_proof text) RETURNS boolean
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              RETURN coalesce(messaging.discreet_now(p_case_id), true);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.sms_case_discreet(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sms_case_discreet(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        // Back to part b1, byte for byte.
        $this->run([
            'DROP FUNCTION citizen.sms_case_discreet(uuid, text)',
            'DROP FUNCTION messaging.claim_sms_replies(integer)',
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
            'DROP FUNCTION citizen.queue_sms_reply(text, text, text, text, text)',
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
            CREATE OR REPLACE FUNCTION messaging.record_sms_reply(p_id uuid, p_sent boolean) RETURNS text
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
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_sms_reply() RETURNS trigger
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
            'ALTER TABLE messaging.sms_replies DROP CONSTRAINT sms_replies_detail_sealed',
            'ALTER TABLE messaging.sms_replies DROP COLUMN detail_enc',
        ]);
    }
};
