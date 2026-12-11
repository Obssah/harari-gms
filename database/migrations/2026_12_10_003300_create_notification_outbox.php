<?php

use App\Database\OwnerMigration;

/*
| The notification outbox and the citizen's notice choices (issue #141;
| notifications.md §1, §3, §4, §7; data-model.md §3.4; screen A26).
| Module M5, Lane 2.
|
| - messaging.notice_preferences: one row per case, with the external
|   channels the citizen chose (sms, email, push) and discreet mode. No row
|   means no external notice: every channel is off until chosen. SMS and
|   email need a sealed contact for that channel. discreet NULL means the
|   default: on while the case is sensitive or sea_sh, read when a notice
|   is queued.
| - messaging.notification_outbox: one row per notice and channel, written
|   in the same transaction as its cause. It holds the template, the case
|   locale and the events it covers, never a text or a contact: the sender
|   renders the notice and resolves the contact when it sends.
| - Which events send a notice (notifications.md §4): T3, T4, T6, T7, T8
|   when the officer cancels, T9, T10, T12, T14, T16, T17, T18, T20, T21,
|   T22, and a staff message. Not T2, T5 (no stage change), T11, T13, T15,
|   T19 or the citizen's own answer to a request (the citizen has just
|   acted).
| - Coalescing: one notice per case and channel within 15 minutes; later
|   events join it, as they join a notice still waiting to go. At most 3 a
|   local day; the next waits for 07:00 the next day. No SMS between 21:00
|   and 07:00 local (A29): it waits for 07:00.
| - Turning a channel off cancels its queued notices; switching discreet
|   mode on, or a case becoming sensitive while discreet is the default,
|   cancels the queued generic ones (threat model §6.9). A row is
|   cancelled, never deleted, and is claimed (queued to sending) only while
|   its channel is chosen and its form matches discreet mode now.
| - The sender (status sending, sent, failed), delivery attempts,
|   templates, devices and reminders come in their own slices.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.notice_preferences (
                case_id uuid PRIMARY KEY REFERENCES cases.cases (id),
                channels text[] NOT NULL CHECK (channels <@ ARRAY['sms', 'email', 'push']::text[]),
                discreet boolean,
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE messaging.notice_preferences IS 'The external channels a citizen chose for a case, and discreet mode (notifications.md §3). No row: no external notice. discreet NULL: on while the case is sensitive or sea_sh.'",

            <<<'SQL'
            CREATE TABLE messaging.notification_outbox (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                channel text NOT NULL CHECK (channel IN ('sms', 'email', 'push')),
                template_key text NOT NULL CHECK (template_key IN ('citizen.notice.generic', 'citizen.notice.discreet')),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                events text[] NOT NULL CHECK (cardinality(events) >= 1),
                status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'sending', 'sent', 'failed', 'cancelled')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                available_at timestamptz NOT NULL,
                CONSTRAINT notification_outbox_after CHECK (available_at >= created_at)
            )
            SQL,
            "COMMENT ON TABLE messaging.notification_outbox IS 'Citizen notices to send (notifications.md §7). No text and no contact: the sender renders and resolves at send time. events: the causes this notice covers.'",
            'CREATE INDEX notification_outbox_case_idx ON messaging.notification_outbox (case_id, channel, created_at)',
            "CREATE INDEX notification_outbox_due_idx ON messaging.notification_outbox (available_at) WHERE status = 'queued'",

            // Discreet mode now: the citizen's choice, else on for sensitive and sea_sh cases.
            <<<'SQL'
            CREATE FUNCTION messaging.discreet_now(p_case uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(p.discreet, c.sensitivity IN ('sensitive', 'sea_sh'))
              FROM cases.cases c LEFT JOIN messaging.notice_preferences p ON p.case_id = c.id
              WHERE c.id = p_case
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.discreet_now(uuid) FROM PUBLIC',

            // A notice may still go: its channel is chosen and its form matches discreet mode now.
            <<<'SQL'
            CREATE FUNCTION messaging.notice_allowed(p_case uuid, p_channel text, p_template text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM messaging.notice_preferences p WHERE p.case_id = p_case AND p_channel = ANY (p.channels))
                 AND (p_template = 'citizen.notice.discreet') = messaging.discreet_now(p_case)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.notice_allowed(uuid, text, text) FROM PUBLIC',

            // Never deleted. Events only join; the rest is fixed, but for the status.
            <<<'SQL'
            CREATE FUNCTION messaging.guard_notice() RETURNS trigger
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
            'CREATE TRIGGER guard_notice BEFORE UPDATE OR DELETE ON messaging.notification_outbox FOR EACH ROW EXECUTE FUNCTION messaging.guard_notice()',

            // When a notice on this channel may go: no SMS between 21:00 and 07:00 local.
            <<<'SQL'
            CREATE FUNCTION messaging.notice_time(p_channel text, p_at timestamptz) RETURNS timestamptz
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              local_time time := (p_at AT TIME ZONE 'Africa/Addis_Ababa')::time;
            BEGIN
              IF p_channel <> 'sms' OR local_time >= time '07:00' AND local_time < time '21:00' THEN
                RETURN p_at;
              END IF;
              RETURN ((sla.local_day(p_at) + CASE WHEN local_time >= time '21:00' THEN 1 ELSE 0 END) + time '07:00')
                AT TIME ZONE 'Africa/Addis_Ababa';
            END
            $$
            SQL,

            // Queue the notice for one event on every channel the citizen chose.
            <<<'SQL'
            CREATE FUNCTION messaging.queue_notice(p_case uuid, p_event text) RETURNS integer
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
            'REVOKE EXECUTE ON FUNCTION messaging.queue_notice(uuid, text) FROM PUBLIC',

            // The citizen events of a case change (notifications.md §4).
            <<<'SQL'
            CREATE FUNCTION messaging.case_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              event text;
            BEGIN
              IF NEW.transfer_count > OLD.transfer_count THEN
                event := 't6';
              ELSIF NEW.state = OLD.state THEN
                RETURN NULL;
              ELSIF OLD.state = 'triage' AND NEW.state = 'assigned' THEN
                event := 't3';
              ELSIF NEW.state = 'closed' THEN
                event := CASE NEW.closure_reason
                  WHEN 'redirected' THEN 't4' WHEN 'not_accepted' THEN 't4'
                  WHEN 'appeal_dismissed' THEN 't18' WHEN 'no_response' THEN 't20' WHEN 'merged' THEN 't21'
                END;
              ELSIF NEW.state = 'awaiting_citizen' THEN
                event := 't7';
              ELSIF OLD.state = 'awaiting_citizen' AND NEW.state = 'investigation' THEN
                -- The officer cancelled; the citizen's own answer, which ends
                -- the latest request as answered, sends nothing.
                IF (SELECT r.outcome FROM messaging.information_requests r
                    WHERE r.case_id = NEW.id ORDER BY r.opened_at DESC LIMIT 1) IS DISTINCT FROM 'answered' THEN
                  event := 't8';
                END IF;
              ELSIF NEW.state = 'on_hold' THEN
                event := 't9';
              ELSIF OLD.state = 'on_hold' THEN
                event := 't10';
              ELSIF NEW.state = 'resolved' THEN
                event := 't12';
              ELSIF NEW.state = 'appeal' THEN
                event := CASE OLD.state WHEN 'closed' THEN 't16' ELSE 't14' END;
              ELSIF OLD.state = 'appeal' AND NEW.state = 'assigned' THEN
                event := 't17';
              ELSIF OLD.state = 'closed' THEN
                event := 't22';
              END IF;

              IF event IS NOT NULL THEN
                PERFORM messaging.queue_notice(NEW.id, event);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_case_notice AFTER UPDATE OF state, transfer_count ON cases.cases FOR EACH ROW
            EXECUTE FUNCTION messaging.case_notice()
            SQL,

            <<<'SQL'
            CREATE FUNCTION messaging.message_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM messaging.queue_notice(NEW.case_id, 'message');
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_message_notice AFTER INSERT ON messaging.messages FOR EACH ROW
            WHEN (NEW.author_kind = 'staff')
            EXECUTE FUNCTION messaging.message_notice()
            SQL,

            // A case that becomes sensitive or sea_sh goes discreet by default:
            // its queued generic notices are cancelled.
            <<<'SQL'
            CREATE FUNCTION messaging.sensitivity_notice() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF messaging.discreet_now(NEW.id) THEN
                UPDATE messaging.notification_outbox o SET status = 'cancelled'
                WHERE o.case_id = NEW.id AND o.status = 'queued' AND o.template_key <> 'citizen.notice.discreet';
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_sensitivity_notice AFTER UPDATE OF sensitivity ON cases.cases FOR EACH ROW
            WHEN (OLD.sensitivity IS DISTINCT FROM NEW.sensitivity)
            EXECUTE FUNCTION messaging.sensitivity_notice()
            SQL,

            // The citizen's choices (screen A26), with the proof of the case.
            <<<'SQL'
            CREATE FUNCTION citizen.set_notice_preferences(p_case_id uuid, p_proof text, p_channels text[], p_discreet boolean)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              old messaging.notice_preferences;
              chosen text[];
              discreet boolean;
              stored boolean;
              missing text;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              -- A NULL element is not contained in the list, so it is refused too.
              IF p_channels IS NULL OR NOT (p_channels <@ ARRAY['sms', 'email', 'push']::text[]) THEN
                RAISE EXCEPTION 'channels are sms, email and push' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              SELECT coalesce(array_agg(DISTINCT x ORDER BY x), '{}') INTO chosen FROM unnest(p_channels) x;

              SELECT x INTO missing FROM unnest(chosen) x
              WHERE x IN ('sms', 'email')
                AND NOT EXISTS (SELECT 1 FROM identity.vault_contacts v WHERE v.case_id = c.id AND v.channel = x)
              LIMIT 1;
              IF missing IS NOT NULL THEN
                RAISE EXCEPTION 'this case has no contact for %', missing USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO old FROM messaging.notice_preferences WHERE case_id = c.id;
              -- NULL keeps the default, which follows the case's sensitivity.
              stored := coalesce(p_discreet, old.discreet);
              discreet := coalesce(stored, c.sensitivity IN ('sensitive', 'sea_sh'));

              INSERT INTO messaging.notice_preferences (case_id, channels, discreet)
              VALUES (c.id, chosen, stored)
              ON CONFLICT (case_id) DO UPDATE SET channels = EXCLUDED.channels, discreet = EXCLUDED.discreet, updated_at = clock_timestamp();

              UPDATE messaging.notification_outbox o SET status = 'cancelled'
              WHERE o.case_id = c.id AND o.status = 'queued'
                AND (NOT (o.channel = ANY (chosen)) OR (discreet AND o.template_key <> 'citizen.notice.discreet'));

              PERFORM audit.append('citizen', NULL, NULL, 'notice.preferences_changed', c.id, 'messaging.notice_preferences:' || c.id::text,
                jsonb_build_object('channels', to_jsonb(chosen), 'discreet', discreet, 'discreet_by_default', stored IS NULL), NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, text[], boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, text[], boolean) TO gms_citizen',

            // What A26 shows: the choices, and which channels the case can use.
            <<<'SQL'
            CREATE FUNCTION citizen.notice_preferences(p_case_id uuid, p_proof text)
            RETURNS TABLE (channels text[], discreet boolean, available text[])
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              RETURN QUERY
                SELECT coalesce(p.channels, '{}'::text[]),
                       messaging.discreet_now(c.id),
                       ARRAY(SELECT x FROM unnest(ARRAY['sms', 'email', 'push']::text[]) WITH ORDINALITY u (x, n)
                             WHERE x = 'push' OR EXISTS (SELECT 1 FROM identity.vault_contacts v WHERE v.case_id = c.id AND v.channel = x)
                             ORDER BY n)
                FROM cases.cases c
                LEFT JOIN messaging.notice_preferences p ON p.case_id = c.id
                WHERE c.id = p_case_id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.notice_preferences(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.notice_preferences(uuid, text) TO gms_citizen',

            // No runtime role reads or writes the tables directly; the sender gets its own functions.
            'ALTER TABLE messaging.notice_preferences ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.notification_outbox ENABLE ROW LEVEL SECURITY',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.notice_preferences(uuid, text)',
            'DROP FUNCTION citizen.set_notice_preferences(uuid, text, text[], boolean)',
            'DROP TRIGGER messaging_sensitivity_notice ON cases.cases',
            'DROP FUNCTION messaging.sensitivity_notice()',
            'DROP TRIGGER messaging_message_notice ON messaging.messages',
            'DROP FUNCTION messaging.message_notice()',
            'DROP TRIGGER messaging_case_notice ON cases.cases',
            'DROP FUNCTION messaging.case_notice()',
            'DROP FUNCTION messaging.queue_notice(uuid, text)',
            'DROP FUNCTION messaging.notice_time(text, timestamptz)',
            'DROP TABLE messaging.notification_outbox',
            'DROP FUNCTION messaging.guard_notice()',
            'DROP FUNCTION messaging.notice_allowed(uuid, text, text)',
            'DROP FUNCTION messaging.discreet_now(uuid)',
            'DROP TABLE messaging.notice_preferences',
        ]);
    }
};
