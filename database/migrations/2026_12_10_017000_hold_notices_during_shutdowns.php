<?php

use App\Database\OwnerMigration;

/*
| Citizen notices wait during a declared shutdown, then go as one per case
| and channel (issue #741; notifications.md §7 point 4; Q205).
|
| - messaging.channel_held(channel, at): true while a declared shutdown
|   stops that channel. An SMS shutdown stops SMS; an internet shutdown,
|   or both, stops every channel, because each notice sends the citizen
|   to the site and email and push need the internet. Only the owner's
|   functions call it, so no runtime role may.
| - messaging.claim_notices claims nothing on a held channel. Its notices
|   stay queued; it still cancels those no longer allowed. When the
|   shutdown ends they are due at once and go in the sender's batches.
| - messaging.queue_notice adds an event to any notice of the case and
|   channel still queued, not only one not yet due, so a case gets one
|   notice for everything that happened while it was held.
| - down() restores both functions as 003300 and 003400 made them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION messaging.channel_held(p_channel text, p_at timestamptz) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM sla.shutdown_declarations s
                WHERE s.started_at <= p_at AND (s.ended_at IS NULL OR s.ended_at > p_at)
                  AND (s.kind IN ('internet', 'both') OR (s.kind = 'sms' AND p_channel = 'sms'))
              )
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.channel_held(text, timestamptz) FROM PUBLIC',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.claim_notices(p_limit integer, p_channels text[])
            RETURNS TABLE (id uuid, case_id uuid, channel text, template_key text, locale text, notice_tag text, attempts integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := clock_timestamp();
              open_channels text[];
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 500 THEN
                RAISE EXCEPTION 'claim 1 to 500 notices' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_channels IS NULL OR cardinality(p_channels) = 0 OR NOT (p_channels <@ ARRAY['sms', 'email', 'push']::text[]) THEN
                RAISE EXCEPTION 'claim on sms, email or push' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- A declared shutdown holds the channels it stops (#741, Q205).
              open_channels := ARRAY(SELECT x FROM unnest(p_channels) x WHERE NOT messaging.channel_held(x, moment));

              UPDATE messaging.notification_outbox o SET status = 'cancelled'
              FROM cases.cases c
              WHERE c.id = o.case_id AND o.status = 'queued' AND o.available_at <= moment AND o.channel = ANY (p_channels)
                AND (c.tombstoned_at IS NOT NULL OR NOT messaging.notice_allowed(o.case_id, o.channel, o.template_key));

              RETURN QUERY
                WITH due AS (
                  SELECT o.id FROM messaging.notification_outbox o
                  WHERE o.channel = ANY (open_channels)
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
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.queue_notice(p_case uuid, p_event text) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              prefs messaging.notice_preferences;
              ch text;
              joined uuid;
              at timestamptz;
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case;
              SELECT * INTO prefs FROM messaging.notice_preferences WHERE case_id = p_case;
              IF c.id IS NULL OR c.tombstoned_at IS NOT NULL OR prefs.case_id IS NULL THEN
                RETURN 0;
              END IF;

              FOREACH ch IN ARRAY prefs.channels LOOP
                -- A notice made in the last 15 minutes, or any notice still queued
                -- (not yet due, or held by a shutdown), takes the event (#741).
                SELECT o.id INTO joined FROM messaging.notification_outbox o
                WHERE o.case_id = p_case AND o.channel = ch AND o.status <> 'cancelled'
                  AND (o.created_at > moment - interval '15 minutes' OR o.status = 'queued')
                ORDER BY o.created_at DESC
                LIMIT 1;

                IF joined IS NOT NULL THEN
                  UPDATE messaging.notification_outbox SET events = events || p_event
                  WHERE id = joined AND NOT (p_event = ANY (events));
                  CONTINUE;
                END IF;

                at := messaging.notice_time(ch, moment);
                IF (SELECT count(*) FROM messaging.notification_outbox o
                    WHERE o.case_id = p_case AND o.channel = ch AND o.status <> 'cancelled'
                      AND sla.local_day(o.available_at) = sla.local_day(at)) >= 3 THEN
                  at := ((sla.local_day(at) + 1) + time '07:00') AT TIME ZONE 'Africa/Addis_Ababa';
                END IF;

                INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
                VALUES (p_case, ch,
                  CASE WHEN coalesce(prefs.discreet, c.sensitivity IN ('sensitive', 'sea_sh'))
                    THEN 'citizen.notice.discreet' ELSE 'citizen.notice.generic' END,
                  coalesce(c.locale, 'am'), ARRAY[p_event], moment, at);
              END LOOP;

              RETURN cardinality(prefs.channels);
            END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.queue_notice(p_case uuid, p_event text) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              prefs messaging.notice_preferences;
              ch text;
              joined uuid;
              at timestamptz;
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case;
              SELECT * INTO prefs FROM messaging.notice_preferences WHERE case_id = p_case;
              IF c.id IS NULL OR c.tombstoned_at IS NOT NULL OR prefs.case_id IS NULL THEN
                RETURN 0;
              END IF;

              FOREACH ch IN ARRAY prefs.channels LOOP
                -- A notice made in the last 15 minutes, or one still waiting, takes the event.
                SELECT o.id INTO joined FROM messaging.notification_outbox o
                WHERE o.case_id = p_case AND o.channel = ch AND o.status <> 'cancelled'
                  AND (o.created_at > moment - interval '15 minutes' OR (o.status = 'queued' AND o.available_at > moment))
                ORDER BY o.created_at DESC
                LIMIT 1;

                IF joined IS NOT NULL THEN
                  UPDATE messaging.notification_outbox SET events = events || p_event
                  WHERE id = joined AND NOT (p_event = ANY (events));
                  CONTINUE;
                END IF;

                at := messaging.notice_time(ch, moment);
                IF (SELECT count(*) FROM messaging.notification_outbox o
                    WHERE o.case_id = p_case AND o.channel = ch AND o.status <> 'cancelled'
                      AND sla.local_day(o.available_at) = sla.local_day(at)) >= 3 THEN
                  at := ((sla.local_day(at) + 1) + time '07:00') AT TIME ZONE 'Africa/Addis_Ababa';
                END IF;

                INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
                VALUES (p_case, ch,
                  CASE WHEN coalesce(prefs.discreet, c.sensitivity IN ('sensitive', 'sea_sh'))
                    THEN 'citizen.notice.discreet' ELSE 'citizen.notice.generic' END,
                  coalesce(c.locale, 'am'), ARRAY[p_event], moment, at);
              END LOOP;

              RETURN cardinality(prefs.channels);
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.claim_notices(p_limit integer, p_channels text[])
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
            'DROP FUNCTION messaging.channel_held(text, timestamptz)',
        ]);
    }
};
