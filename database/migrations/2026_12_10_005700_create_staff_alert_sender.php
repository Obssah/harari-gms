<?php

use App\Database\OwnerMigration;

/*
| The staff alert sender in the database (issue #204; notifications.md
| §5.3, §6; Q68-Q70). Module M5, Lane 2. The last of three slices of the
| external staff alerts (`staff.alert`): choices (#200), the queue (#202),
| then this.
|
| - messaging.staff_alerts gains the sender's columns: when it was claimed,
|   the tries, when a failed try may go again, the provider's name and
|   message id, the last error code, when it ended, and why it was
|   cancelled. Still no contact and no text.
| - messaging.claim_staff_alerts(limit, channel), for gms_worker, runs
|   messaging.claim_staff_alerts_at(limit, channel, now()) (owner only, so
|   tests can choose the time), which:
|     1. cancels the due alerts on that channel that may no longer go: the
|        person opted out (opted_out), changed channel or cadence
|        (choice_changed), was disabled (account_disabled), or the alert
|        was queued more than 6 hours ago (stale);
|     2. claims the due ones, queued to sending, skipping rows another
|        worker holds; a claim older than 15 minutes is taken again (the
|        alert id is the provider's client reference). No SMS is claimed
|        from 21:00 to 07:00 local;
|     3. returns each with the person's current language and contact: the
|        number they chose for SMS, or their account address for email.
| - messaging.record_staff_alert_attempt(...), for gms_worker: accepted is
|   sent; a failure goes back to the queue after 10, then 20 minutes, and
|   is failed after the third try.
| - The guard now lets the sender move an alert along those steps only,
|   and keeps what was queued as it was. Alerts are still never deleted.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_status_check',
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_status_check CHECK (status IN ('queued', 'empty', 'sending', 'sent', 'failed', 'cancelled'))",
            'ALTER TABLE messaging.staff_alerts ADD COLUMN claimed_at timestamptz',
            'ALTER TABLE messaging.staff_alerts ADD COLUMN attempts smallint NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 3)',
            'ALTER TABLE messaging.staff_alerts ADD COLUMN retry_at timestamptz',
            "ALTER TABLE messaging.staff_alerts ADD COLUMN provider text CHECK (provider ~ '^[a-z][a-z0-9_]{0,39}$')",
            'ALTER TABLE messaging.staff_alerts ADD COLUMN provider_message_id text CHECK (char_length(provider_message_id) BETWEEN 1 AND 200)',
            "ALTER TABLE messaging.staff_alerts ADD COLUMN error_code text CHECK (error_code ~ '^[A-Za-z0-9_.:-]{1,64}$')",
            'ALTER TABLE messaging.staff_alerts ADD COLUMN ended_at timestamptz',
            "ALTER TABLE messaging.staff_alerts ADD COLUMN cancel_reason text CHECK (cancel_reason IN ('opted_out', 'choice_changed', 'account_disabled', 'stale'))",
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_ended CHECK ((status IN ('sent', 'failed', 'cancelled')) = (ended_at IS NOT NULL))",
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_cancelled CHECK ((status = 'cancelled') = (cancel_reason IS NOT NULL))",
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_claimed CHECK (status <> 'sending' OR claimed_at IS NOT NULL)",
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_sent CHECK (status <> 'sent' OR provider IS NOT NULL)",
            "CREATE INDEX staff_alerts_sending_idx ON messaging.staff_alerts (claimed_at) WHERE status = 'sending'",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_staff_alert() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'staff alerts are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.staff_user_id, NEW.cadence, NEW.channel, NEW.locale, NEW.case_count, NEW.newest_item_at, NEW.queued_at)
                 IS DISTINCT FROM (OLD.id, OLD.staff_user_id, OLD.cadence, OLD.channel, OLD.locale, OLD.case_count, OLD.newest_item_at, OLD.queued_at) THEN
                RAISE EXCEPTION 'a staff alert keeps what was queued' USING ERRCODE = '55000';
              END IF;
              IF NEW.attempts < OLD.attempts THEN
                RAISE EXCEPTION 'a staff alert only gains tries' USING ERRCODE = '55000';
              END IF;
              IF NOT ((OLD.status, NEW.status) IN (('queued', 'sending'), ('queued', 'cancelled'), ('sending', 'sending'),
                  ('sending', 'sent'), ('sending', 'queued'), ('sending', 'failed'), ('sending', 'cancelled'))) THEN
                RAISE EXCEPTION 'a staff alert goes from % to % only by the sender''s rules', OLD.status, NEW.status USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION messaging.claim_staff_alerts_at(p_limit integer, p_channel text, p_at timestamptz)
            RETURNS TABLE (id uuid, channel text, locale text, case_count integer, attempts smallint, contact text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              local_time time := (p_at AT TIME ZONE 'Africa/Addis_Ababa')::time;
            BEGIN
              IF p_at IS NULL THEN
                RAISE EXCEPTION 'give the time to claim at' USING ERRCODE = '22023';
              END IF;
              IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 500 THEN
                RAISE EXCEPTION 'claim 1 to 500 staff alerts' USING ERRCODE = '22023';
              END IF;
              IF p_channel IS NULL OR p_channel NOT IN ('sms', 'email') THEN
                RAISE EXCEPTION 'claim on sms or email' USING ERRCODE = '22023';
              END IF;

              UPDATE messaging.staff_alerts s
              SET status = 'cancelled', ended_at = clock_timestamp(),
                  cancel_reason = CASE
                    WHEN u.status <> 'active' THEN 'account_disabled'
                    WHEN ch.staff_user_id IS NULL THEN 'opted_out'
                    WHEN ch.channel <> s.channel OR ch.cadence <> s.cadence THEN 'choice_changed'
                    ELSE 'stale' END
              FROM access.staff_users u
              LEFT JOIN access.staff_alert_choices ch ON ch.staff_user_id = u.id
              WHERE u.id = s.staff_user_id AND s.channel = p_channel
                AND (s.status = 'queued' OR (s.status = 'sending' AND s.claimed_at < p_at - interval '15 minutes'))
                AND (u.status <> 'active' OR ch.staff_user_id IS NULL OR ch.channel <> s.channel OR ch.cadence <> s.cadence
                     OR s.queued_at < p_at - interval '6 hours');

              IF p_channel = 'sms' AND (local_time >= time '21:00' OR local_time < time '07:00') THEN
                RETURN;
              END IF;

              RETURN QUERY
              WITH due AS (
                SELECT s.id FROM messaging.staff_alerts s
                WHERE s.channel = p_channel
                  AND ((s.status = 'queued' AND (s.retry_at IS NULL OR s.retry_at <= p_at))
                    OR (s.status = 'sending' AND s.claimed_at < p_at - interval '15 minutes'))
                ORDER BY s.queued_at, s.id
                LIMIT p_limit
                FOR UPDATE SKIP LOCKED
              ), claimed AS (
                UPDATE messaging.staff_alerts s
                SET status = 'sending', claimed_at = clock_timestamp()
                FROM due WHERE s.id = due.id
                RETURNING s.id, s.staff_user_id, s.channel, s.case_count, s.attempts, s.queued_at
              )
              SELECT c.id, c.channel, ch.locale, c.case_count, c.attempts,
                     CASE c.channel WHEN 'sms' THEN ch.phone ELSE u.email END
              FROM claimed c
              JOIN access.staff_alert_choices ch ON ch.staff_user_id = c.staff_user_id
              JOIN access.staff_users u ON u.id = c.staff_user_id
              ORDER BY c.queued_at, c.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_staff_alerts_at(integer, text, timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.claim_staff_alerts(p_limit integer, p_channel text)
            RETURNS TABLE (id uuid, channel text, locale text, case_count integer, attempts smallint, contact text)
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT * FROM messaging.claim_staff_alerts_at(p_limit, p_channel, now())
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_staff_alerts(integer, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_staff_alerts(integer, text) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION messaging.record_staff_alert_attempt(p_alert uuid, p_provider text, p_accepted boolean, p_provider_message_id text, p_error_code text)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              a messaging.staff_alerts;
            BEGIN
              IF p_accepted IS NULL THEN
                RAISE EXCEPTION 'say whether the provider accepted it' USING ERRCODE = '22023';
              END IF;
              IF NOT p_accepted AND p_error_code IS NULL THEN
                RAISE EXCEPTION 'a failed try needs its error code' USING ERRCODE = '22023';
              END IF;

              SELECT * INTO a FROM messaging.staff_alerts s WHERE s.id = p_alert FOR UPDATE;
              IF NOT FOUND OR a.status <> 'sending' THEN
                RAISE EXCEPTION 'only a staff alert being sent takes a try' USING ERRCODE = '55000';
              END IF;

              IF p_accepted THEN
                UPDATE messaging.staff_alerts
                SET status = 'sent', attempts = a.attempts + 1, provider = p_provider,
                    provider_message_id = p_provider_message_id, error_code = NULL, retry_at = NULL,
                    ended_at = clock_timestamp()
                WHERE id = p_alert;
                RETURN 'sent';
              END IF;

              IF a.attempts + 1 >= 3 THEN
                UPDATE messaging.staff_alerts
                SET status = 'failed', attempts = a.attempts + 1, provider = p_provider,
                    provider_message_id = p_provider_message_id, error_code = p_error_code, retry_at = NULL,
                    ended_at = clock_timestamp()
                WHERE id = p_alert;
                RETURN 'failed';
              END IF;

              UPDATE messaging.staff_alerts
              SET status = 'queued', attempts = a.attempts + 1, provider = p_provider,
                  provider_message_id = p_provider_message_id, error_code = p_error_code,
                  retry_at = clock_timestamp() + interval '10 minutes' * (a.attempts + 1)
              WHERE id = p_alert;
              RETURN 'queued';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.record_staff_alert_attempt(uuid, text, boolean, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_staff_alert_attempt(uuid, text, boolean, text, text) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.record_staff_alert_attempt(uuid, text, boolean, text, text)',
            'DROP FUNCTION messaging.claim_staff_alerts(integer, text)',
            'DROP FUNCTION messaging.claim_staff_alerts_at(integer, text, timestamptz)',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.guard_staff_alert() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'staff alerts are only queued; the sender changes them' USING ERRCODE = '55000';
            END
            $$
            SQL,

            'DROP INDEX messaging.staff_alerts_sending_idx',
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_sent',
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_claimed',
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_cancelled',
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_ended',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN cancel_reason',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN ended_at',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN error_code',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN provider_message_id',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN provider',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN retry_at',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN attempts',
            'ALTER TABLE messaging.staff_alerts DROP COLUMN claimed_at',
            'ALTER TABLE messaging.staff_alerts DROP CONSTRAINT staff_alerts_status_check',
            "ALTER TABLE messaging.staff_alerts ADD CONSTRAINT staff_alerts_status_check CHECK (status IN ('queued', 'empty'))",
        ]);
    }
};
