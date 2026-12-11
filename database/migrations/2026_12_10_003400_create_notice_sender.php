<?php

use App\Database\OwnerMigration;

/*
| The notice sender in the database (issue #146; notifications.md §7;
| data-model.md §3.4, §5.4, §11 tests 13-14; threat model §6.7). Module
| M5, Lane 2.
|
| - messaging.claim_notices(limit, channels), for gms_worker, claims the due
|   notices on those channels (queued to sending) that are still allowed now, skipping rows another
|   worker holds. A claim older than 15 minutes is taken again: the notice
|   id is the provider's client reference, so a retry never sends twice.
|   Due notices that are no longer allowed, or whose case is tombstoned,
|   are cancelled.
| - identity.notification_contact(outbox_id), for gms_worker, is the only
|   routine read of the vault: the sealed contact for one notice, only
|   while it is sending, on SMS or email, and still allowed. Each read is
|   an audit event contact.resolved with no value, and is counted in
|   messaging.contact_reads: past 600 in an hour, it refuses (53400) so a
|   looping sender stops (Q53).
| - messaging.record_attempt(...), for gms_worker, records one try in
|   messaging.delivery_attempts (provider, its message id, an error code;
|   never a text or a contact). Accepted: sent. Failed: back to queued
|   after 5 minutes, doubling each time, with quiet hours kept, or failed
|   once that would fall more than 24 hours after the notice was made.
| - The guard lets available_at grow only for such a retry.
| - Not here: the PHP sender and its gateway ports, rendering, delivery
|   reports, the 90-day deletion of attempts and contact reads, and the
|   shutdown hold.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE messaging.notification_outbox ADD COLUMN claimed_at timestamptz',
            "COMMENT ON COLUMN messaging.notification_outbox.claimed_at IS 'When a worker last claimed it (queued to sending). A claim older than 15 minutes may be taken again.'",
            "CREATE INDEX notification_outbox_sending_idx ON messaging.notification_outbox (claimed_at) WHERE status = 'sending'",

            <<<'SQL'
            CREATE TABLE messaging.delivery_attempts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                outbox_id uuid NOT NULL REFERENCES messaging.notification_outbox (id),
                attempt_no smallint NOT NULL CHECK (attempt_no BETWEEN 1 AND 50),
                provider text NOT NULL CHECK (provider ~ '^[a-z][a-z0-9_]{0,39}$'),
                provider_message_id text CHECK (char_length(provider_message_id) BETWEEN 1 AND 200),
                outcome text NOT NULL CHECK (outcome IN ('accepted', 'failed')),
                error_code text CHECK (error_code ~ '^[A-Za-z0-9_.:-]{1,64}$'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (outbox_id, attempt_no),
                CONSTRAINT delivery_attempts_error CHECK ((outcome = 'failed') = (error_code IS NOT NULL))
            )
            SQL,
            "COMMENT ON TABLE messaging.delivery_attempts IS 'One row per try to send a notice (notifications.md §7). No text and no contact. Kept 90 days.'",

            <<<'SQL'
            CREATE TABLE messaging.contact_reads (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                outbox_id uuid NOT NULL REFERENCES messaging.notification_outbox (id),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE messaging.contact_reads IS 'Each read of a sealed contact by the sender, to cap them per hour (threat model §6.7, Q53). The audit event contact.resolved is the record.'",
            'CREATE INDEX contact_reads_created_at_idx ON messaging.contact_reads (created_at)',

            // Attempts and reads are written once; only the retention job removes old ones.
            <<<'SQL'
            CREATE FUNCTION messaging.guard_sender_log() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'UPDATE' THEN
                RAISE EXCEPTION '% rows are never changed', TG_TABLE_NAME USING ERRCODE = '55000';
              END IF;
              IF OLD.created_at > clock_timestamp() - interval '90 days' THEN
                RAISE EXCEPTION '% rows are kept 90 days', TG_TABLE_NAME USING ERRCODE = '55000';
              END IF;
              RETURN OLD;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_delivery_attempts BEFORE UPDATE OR DELETE ON messaging.delivery_attempts FOR EACH ROW EXECUTE FUNCTION messaging.guard_sender_log()',
            'CREATE TRIGGER guard_contact_reads BEFORE UPDATE OR DELETE ON messaging.contact_reads FOR EACH ROW EXECUTE FUNCTION messaging.guard_sender_log()',

            // A failed try may put a notice back with a later time.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_notice() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'notices are cancelled, never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.channel, NEW.template_key, NEW.locale, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.channel, OLD.template_key, OLD.locale, OLD.created_at)
                 OR NOT (NEW.events @> OLD.events) THEN
                RAISE EXCEPTION 'a notice only gains events' USING ERRCODE = '55000';
              END IF;
              -- A notice waits longer only when a failed try puts it back in the queue.
              IF NEW.available_at IS DISTINCT FROM OLD.available_at
                 AND NOT (OLD.status = 'sending' AND NEW.status = 'queued' AND NEW.available_at > OLD.available_at) THEN
                RAISE EXCEPTION 'a notice waits longer only for a retry' USING ERRCODE = '55000';
              END IF;
              IF NEW.status <> OLD.status AND NOT (OLD.status, NEW.status) IN
                   (('queued', 'sending'), ('queued', 'cancelled'), ('sending', 'sent'), ('sending', 'failed'), ('sending', 'queued')) THEN
                RAISE EXCEPTION 'a notice goes from % to % only by the outbox rules', OLD.status, NEW.status USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'queued' AND NEW.status = 'sending'
                 AND NOT messaging.notice_allowed(NEW.case_id, NEW.channel, NEW.template_key) THEN
                RAISE EXCEPTION 'this notice is no longer allowed; cancel it' USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'cancelled' AND NEW.events <> OLD.events THEN
                RAISE EXCEPTION 'a cancelled notice is never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,

            // Claim the due notices that may still go.
            <<<'SQL'
            CREATE FUNCTION messaging.claim_notices(p_limit integer, p_channels text[])
            RETURNS TABLE (id uuid, case_id uuid, channel text, template_key text, locale text, notice_tag text, attempts integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := clock_timestamp();
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 500 THEN
                RAISE EXCEPTION 'claim 1 to 500 notices' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_channels IS NULL OR cardinality(p_channels) = 0 OR NOT (p_channels <@ ARRAY['sms', 'email', 'push']::text[]) THEN
                RAISE EXCEPTION 'claim on sms, email or push' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE messaging.notification_outbox o SET status = 'cancelled'
              FROM cases.cases c
              WHERE c.id = o.case_id AND o.status = 'queued' AND o.available_at <= moment AND o.channel = ANY (p_channels)
                AND (c.tombstoned_at IS NOT NULL OR NOT messaging.notice_allowed(o.case_id, o.channel, o.template_key));

              RETURN QUERY
                WITH due AS (
                  SELECT o.id FROM messaging.notification_outbox o
                  WHERE o.channel = ANY (p_channels)
                    AND ((o.status = 'queued' AND o.available_at <= moment)
                      OR (o.status = 'sending' AND o.claimed_at < moment - interval '15 minutes'))
                  ORDER BY o.available_at, o.id
                  LIMIT p_limit
                  FOR UPDATE SKIP LOCKED
                ), claimed AS (
                  UPDATE messaging.notification_outbox o SET status = 'sending', claimed_at = moment
                  FROM due WHERE o.id = due.id
                  RETURNING o.id, o.case_id, o.channel, o.template_key, o.locale, o.available_at
                )
                SELECT k.id, k.case_id, k.channel, k.template_key, k.locale, c.notice_tag::text,
                       (SELECT count(*)::integer FROM messaging.delivery_attempts a WHERE a.outbox_id = k.id)
                FROM claimed k JOIN cases.cases c ON c.id = k.case_id
                ORDER BY k.available_at, k.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_notices(integer, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_notices(integer, text[]) TO gms_worker',

            // The one routine read of the vault (data-model.md §5.4).
            <<<'SQL'
            CREATE FUNCTION identity.notification_contact(p_outbox uuid)
            RETURNS TABLE (contact_enc text, key_id text, wrapped_dek text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              o messaging.notification_outbox;
              v identity.vault_contacts;
            BEGIN
              SELECT * INTO o FROM messaging.notification_outbox n WHERE n.id = p_outbox FOR UPDATE;
              -- Push has no contact: vault_contacts holds only sms and email.
              IF o.id IS NULL OR o.status <> 'sending'
                 OR NOT messaging.notice_allowed(o.case_id, o.channel, o.template_key) THEN
                RAISE EXCEPTION 'this notice may not read a contact now' USING ERRCODE = '55000';
              END IF;
              SELECT * INTO v FROM identity.vault_contacts x WHERE x.case_id = o.case_id AND x.channel = o.channel;
              IF v.id IS NULL THEN
                RAISE EXCEPTION 'the case has no contact for %', o.channel USING ERRCODE = '55000';
              END IF;

              -- Q53: a sender that loops stops here.
              PERFORM pg_advisory_xact_lock(hashtext('messaging.contact_reads'));
              IF (SELECT count(*) FROM messaging.contact_reads r WHERE r.created_at > clock_timestamp() - interval '1 hour') >= 600 THEN
                RAISE EXCEPTION 'too many contact reads in the last hour' USING ERRCODE = '53400';
              END IF;
              INSERT INTO messaging.contact_reads (outbox_id) VALUES (o.id);
              PERFORM audit.append('system', NULL, NULL, 'contact.resolved', o.case_id, 'messaging.notification_outbox:' || o.id::text,
                jsonb_build_object('channel', o.channel), NULL);

              RETURN QUERY SELECT v.contact_enc, v.key_id, v.wrapped_dek;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.notification_contact(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION identity.notification_contact(uuid) TO gms_worker',

            // When try number p_tries + 1 may go: 5 minutes after the last, doubling each time, quiet hours kept.
            <<<'SQL'
            CREATE FUNCTION messaging.retry_time(p_channel text, p_tries integer, p_at timestamptz) RETURNS timestamptz
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT messaging.notice_time(p_channel, p_at + interval '5 minutes' * power(2, p_tries - 1))
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.retry_time(text, integer, timestamptz) FROM PUBLIC',

            // One try, and what it means for the notice.
            <<<'SQL'
            CREATE FUNCTION messaging.record_attempt(p_outbox uuid, p_provider text, p_accepted boolean, p_provider_message_id text, p_error_code text)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              o messaging.notification_outbox;
              tries integer;
              moment timestamptz := clock_timestamp();
              retry_at timestamptz;
            BEGIN
              IF p_accepted IS NULL THEN
                RAISE EXCEPTION 'say whether the provider accepted it' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              SELECT * INTO o FROM messaging.notification_outbox n WHERE n.id = p_outbox FOR UPDATE;
              IF o.id IS NULL OR o.status <> 'sending' THEN
                RAISE EXCEPTION 'only a notice being sent takes a try' USING ERRCODE = '55000';
              END IF;

              SELECT count(*) + 1 INTO tries FROM messaging.delivery_attempts a WHERE a.outbox_id = o.id;
              INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, provider_message_id, outcome, error_code)
              VALUES (o.id, tries, p_provider, p_provider_message_id,
                CASE WHEN p_accepted THEN 'accepted' ELSE 'failed' END,
                CASE WHEN p_accepted THEN NULL ELSE p_error_code END);

              IF p_accepted THEN
                UPDATE messaging.notification_outbox SET status = 'sent' WHERE id = o.id;
                RETURN 'sent';
              END IF;

              -- Within 24 hours of the notice, or not at all.
              retry_at := messaging.retry_time(o.channel, tries, moment);
              IF retry_at > o.created_at + interval '24 hours' THEN
                UPDATE messaging.notification_outbox SET status = 'failed' WHERE id = o.id;
                RETURN 'failed';
              END IF;
              UPDATE messaging.notification_outbox SET status = 'queued', available_at = retry_at
              WHERE id = o.id;
              RETURN 'queued';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.record_attempt(uuid, text, boolean, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_attempt(uuid, text, boolean, text, text) TO gms_worker',

            // No runtime role reads or writes these tables directly.
            'ALTER TABLE messaging.delivery_attempts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.contact_reads ENABLE ROW LEVEL SECURITY',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.record_attempt(uuid, text, boolean, text, text)',
            'DROP FUNCTION messaging.retry_time(text, integer, timestamptz)',
            'DROP FUNCTION identity.notification_contact(uuid)',
            'DROP FUNCTION messaging.claim_notices(integer, text[])',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_notice() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'notices are cancelled, never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.channel, NEW.template_key, NEW.locale, NEW.created_at, NEW.available_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.channel, OLD.template_key, OLD.locale, OLD.created_at, OLD.available_at)
                 OR NOT (NEW.events @> OLD.events) THEN
                RAISE EXCEPTION 'a notice only gains events' USING ERRCODE = '55000';
              END IF;
              IF NEW.status <> OLD.status AND NOT (OLD.status, NEW.status) IN
                   (('queued', 'sending'), ('queued', 'cancelled'), ('sending', 'sent'), ('sending', 'failed'), ('sending', 'queued')) THEN
                RAISE EXCEPTION 'a notice goes from % to % only by the outbox rules', OLD.status, NEW.status USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'queued' AND NEW.status = 'sending'
                 AND NOT messaging.notice_allowed(NEW.case_id, NEW.channel, NEW.template_key) THEN
                RAISE EXCEPTION 'this notice is no longer allowed; cancel it' USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'cancelled' AND NEW.events <> OLD.events THEN
                RAISE EXCEPTION 'a cancelled notice is never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'DROP TABLE messaging.contact_reads',
            'DROP TABLE messaging.delivery_attempts',
            'DROP FUNCTION messaging.guard_sender_log()',
            'DROP INDEX messaging.notification_outbox_sending_idx',
            'ALTER TABLE messaging.notification_outbox DROP COLUMN claimed_at',
        ]);
    }
};
