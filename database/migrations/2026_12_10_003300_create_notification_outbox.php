<?php

use App\Database\OwnerMigration;

/*
| The notification outbox and the citizen's notice preferences (issue #141;
| notifications.md §1, §3, §4, §7; data-model.md §3.4, §5.3). Module M5,
| Lane 2.
|
| - messaging.notice_preferences: one row per case, made when the citizen
|   first chooses. SMS, email and push are off until chosen; SMS and email
|   need the sealed contact for that channel (identity.vault_contacts).
|   discreet NULL means the default: on for sensitive and sea_sh cases.
| - messaging.notification_outbox: one row per notice and channel. It holds
|   the template, the case locale, the events it covers, available_at and
|   the status; never a text and never a contact.
| - The notices are queued in the transaction of their cause, by a trigger
|   on the audit log: case.state_changed for the transitions of
|   notifications.md §4, and message.posted by staff. The audit event is
|   the one place that names the transition and the action, so
|   cases.apply_transition is not copied again.
| - Rules: a notice waits 15 minutes and later events join it, so a case
|   and channel get at most one notice in 15 minutes; at most 3 a local
|   day, the rest wait for the next day; no SMS from 21:00 to 07:00 local.
| - Turning a channel off, switching discreet mode on, or a case becoming
|   sensitive cancels the queued notices that are no longer allowed. A row
|   is claimed (queued to sending) only if it is still allowed.
| - Not here: the sending worker and delivery attempts, templates and the
|   linter, devices, reminders and the API.
*/

return new class extends OwnerMigration
{
    /** Events that queue the generic notice (notifications.md §4; issue #141). */
    private const EVENTS = "'t3', 't4', 't6', 't7', 't8', 't9', 't10', 't12', 't14', 't16', 't17', 't18', 't20', 't21', 't22', 'staff_message'";

    public function up(): void
    {
        $this->asOwner();

        $events = self::EVENTS;

        $this->run([
            // ---------------------------------------------------------------
            // Preferences (screen A26)
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE TABLE messaging.notice_preferences (
                case_id uuid PRIMARY KEY REFERENCES cases.cases (id),
                sms boolean NOT NULL DEFAULT false,
                email boolean NOT NULL DEFAULT false,
                push boolean NOT NULL DEFAULT false,
                discreet boolean,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE messaging.notice_preferences IS 'One per case (screen A26). External channels are off until chosen. discreet NULL: on for sensitive and sea_sh cases. Changed only through citizen.set_notice_preferences.'",

            // The settings in force for a case: the row, or the defaults.
            <<<'SQL'
            CREATE FUNCTION messaging.notice_settings(p_case cases.cases)
            RETURNS TABLE (sms boolean, email boolean, push boolean, discreet boolean, discreet_by_default boolean)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce(p.sms, false), coalesce(p.email, false), coalesce(p.push, false),
                     coalesce(p.discreet, p_case.sensitivity IN ('sensitive', 'sea_sh')),
                     p.discreet IS NULL
              FROM (SELECT 1) AS one
              LEFT JOIN messaging.notice_preferences p ON p.case_id = p_case.id
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.notice_settings(cases.cases) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.has_contact(p_case_id uuid, p_channel text) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (SELECT 1 FROM identity.vault_contacts v WHERE v.case_id = p_case_id AND v.channel = p_channel)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.has_contact(uuid, text) FROM PUBLIC',

            // A channel is open when it is chosen and, for SMS and email, the
            // sealed contact exists.
            <<<'SQL'
            CREATE FUNCTION messaging.channel_open(p_case cases.cases, p_channel text) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_channel
                       WHEN 'sms' THEN s.sms AND messaging.has_contact(p_case.id, 'sms')
                       WHEN 'email' THEN s.email AND messaging.has_contact(p_case.id, 'email')
                       WHEN 'push' THEN s.push
                       ELSE false
                     END
              FROM messaging.notice_settings(p_case) s
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.channel_open(cases.cases, text) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.guard_notice_preferences() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'notice preferences are never deleted' USING ERRCODE = '55000';
              END IF;
              IF TG_OP = 'UPDATE' AND NEW.case_id IS DISTINCT FROM OLD.case_id THEN
                RAISE EXCEPTION 'notice preferences belong to one case' USING ERRCODE = '55000';
              END IF;
              IF NEW.sms AND NOT messaging.has_contact(NEW.case_id, 'sms') THEN
                RAISE EXCEPTION 'SMS needs a sealed phone number for this case' USING ERRCODE = '55000';
              END IF;
              IF NEW.email AND NOT messaging.has_contact(NEW.case_id, 'email') THEN
                RAISE EXCEPTION 'email needs a sealed address for this case' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_notice_preferences BEFORE INSERT OR UPDATE OR DELETE ON messaging.notice_preferences FOR EACH ROW EXECUTE FUNCTION messaging.guard_notice_preferences()',

            // ---------------------------------------------------------------
            // The outbox
            // ---------------------------------------------------------------
            <<<SQL
            CREATE TABLE messaging.notification_outbox (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                channel text NOT NULL CHECK (channel IN ('sms', 'email', 'push')),
                template text NOT NULL CHECK (template IN ('citizen.notice.generic', 'citizen.notice.discreet')),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                events text[] NOT NULL CHECK (cardinality(events) >= 1 AND events <@ ARRAY[{$events}]::text[]),
                queued_at timestamptz NOT NULL,
                last_event_at timestamptz NOT NULL,
                available_at timestamptz NOT NULL,
                status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'sending', 'sent', 'failed', 'cancelled')),
                status_changed_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT notification_outbox_events_after CHECK (last_event_at >= queued_at),
                CONSTRAINT notification_outbox_waits CHECK (available_at >= queued_at + interval '15 minutes'),
                CONSTRAINT notification_outbox_status_time CHECK ((status = 'queued') OR status_changed_at IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE messaging.notification_outbox IS 'One row per notice and channel (notifications.md §7). No text and no contact: the sender renders the template and resolves the contact at send time.'",
            'CREATE UNIQUE INDEX notification_outbox_one_queued ON messaging.notification_outbox (case_id, channel) WHERE status = \'queued\'',
            'CREATE INDEX notification_outbox_case_day_idx ON messaging.notification_outbox (case_id, channel, available_at)',
            'CREATE INDEX notification_outbox_due_idx ON messaging.notification_outbox (available_at) WHERE status = \'queued\'',

            // Never deleted. Only the status moves, one way, and a queued row
            // only gains events or waits longer. A row goes in, or is claimed,
            // only while the case still allows it (data-model.md §5.4).
            <<<'SQL'
            CREATE FUNCTION messaging.guard_notification() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              allowed boolean;
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'notices are never deleted' USING ERRCODE = '55000';
              END IF;

              IF TG_OP = 'UPDATE' THEN
                IF (NEW.id, NEW.case_id, NEW.channel, NEW.template, NEW.locale, NEW.queued_at, NEW.created_at)
                     IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.channel, OLD.template, OLD.locale, OLD.queued_at, OLD.created_at) THEN
                  RAISE EXCEPTION 'a notice keeps its case, channel, template and locale' USING ERRCODE = '55000';
                END IF;
                IF OLD.status IN ('sent', 'failed', 'cancelled') THEN
                  RAISE EXCEPTION 'a % notice never changes', OLD.status USING ERRCODE = '55000';
                END IF;
                IF NEW.status <> OLD.status AND (OLD.status, NEW.status) NOT IN (
                     ('queued', 'sending'), ('queued', 'cancelled'),
                     ('sending', 'sent'), ('sending', 'failed'), ('sending', 'queued')) THEN
                  RAISE EXCEPTION 'a notice does not go from % to %', OLD.status, NEW.status USING ERRCODE = '55000';
                END IF;
                IF NOT (NEW.events @> OLD.events) OR NEW.last_event_at < OLD.last_event_at OR NEW.available_at < OLD.available_at THEN
                  RAISE EXCEPTION 'a notice only gains events and only waits longer' USING ERRCODE = '55000';
                END IF;
                IF OLD.status <> 'queued' AND (NEW.events, NEW.last_event_at) IS DISTINCT FROM (OLD.events, OLD.last_event_at) THEN
                  RAISE EXCEPTION 'only a queued notice gains events' USING ERRCODE = '55000';
                END IF;
                IF NEW.status <> 'queued' AND NEW.available_at <> OLD.available_at THEN
                  RAISE EXCEPTION 'only a queued notice waits longer' USING ERRCODE = '55000';
                END IF;
                IF NEW.status <> OLD.status AND NEW.status_changed_at IS NOT DISTINCT FROM OLD.status_changed_at THEN
                  RAISE EXCEPTION 'a status change carries its time' USING ERRCODE = '55000';
                END IF;
              END IF;

              -- Going in, or being claimed: the channel must still be open and
              -- the form must match discreet mode now.
              IF TG_OP = 'INSERT' OR (OLD.status = 'queued' AND NEW.status = 'sending') THEN
                SELECT * INTO c FROM cases.cases WHERE id = NEW.case_id;
                SELECT messaging.channel_open(c, NEW.channel)
                       AND (NEW.template = 'citizen.notice.discreet') = s.discreet
                INTO allowed
                FROM messaging.notice_settings(c) s;
                IF NOT coalesce(allowed, false) THEN
                  RAISE EXCEPTION 'this notice is no longer allowed for the case' USING ERRCODE = '55000';
                END IF;
              END IF;
              IF TG_OP = 'INSERT' AND NEW.status <> 'queued' THEN
                RAISE EXCEPTION 'a notice starts queued' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_notification BEFORE INSERT OR UPDATE OR DELETE ON messaging.notification_outbox FOR EACH ROW EXECUTE FUNCTION messaging.guard_notification()',

            // When a queued notice may go out (notifications.md §3, §4): no
            // SMS from 21:00 to 07:00 local; at most 3 notices a local day
            // per case and channel, the rest from the next day.
            <<<'SQL'
            CREATE FUNCTION messaging.notice_slot(p_case_id uuid, p_channel text, p_from timestamptz) RETURNS timestamptz
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              tz constant text := 'Africa/Addis_Ababa';
              slot timestamptz := p_from;
              local timestamp;
              day date;
            BEGIN
              FOR i IN 1..400 LOOP
                local := slot AT TIME ZONE tz;
                IF p_channel = 'sms' AND local::time >= time '21:00' THEN
                  slot := (local::date + 1 + time '07:00') AT TIME ZONE tz;
                ELSIF p_channel = 'sms' AND local::time < time '07:00' THEN
                  slot := (local::date + time '07:00') AT TIME ZONE tz;
                END IF;

                day := (slot AT TIME ZONE tz)::date;
                IF (SELECT count(*) FROM messaging.notification_outbox o
                    WHERE o.case_id = p_case_id AND o.channel = p_channel AND o.status <> 'cancelled'
                      AND o.available_at >= (day::timestamp AT TIME ZONE tz)
                      AND o.available_at < ((day + 1)::timestamp AT TIME ZONE tz)) < 3 THEN
                  RETURN slot;
                END IF;
                slot := (day + 1)::timestamp AT TIME ZONE tz;
              END LOOP;
              RAISE EXCEPTION 'no slot for a notice within 400 days' USING ERRCODE = '54000';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.notice_slot(uuid, text, timestamptz) FROM PUBLIC',

            // Queue one event on every open channel of the case: it joins the
            // queued notice, or starts one that waits 15 minutes for more.
            <<<'SQL'
            CREATE FUNCTION messaging.queue_notice(p_case_id uuid, p_event text, p_at timestamptz) RETURNS integer
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              s record;
              ch text;
              queued uuid;
              touched integer := 0;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF NOT FOUND THEN
                RETURN 0;
              END IF;
              SELECT * INTO s FROM messaging.notice_settings(c);

              FOREACH ch IN ARRAY ARRAY['sms', 'email', 'push'] LOOP
                CONTINUE WHEN NOT messaging.channel_open(c, ch);

                SELECT o.id INTO queued FROM messaging.notification_outbox o
                WHERE o.case_id = c.id AND o.channel = ch AND o.status = 'queued'
                FOR UPDATE;

                IF FOUND THEN
                  UPDATE messaging.notification_outbox
                  SET events = CASE WHEN p_event = ANY (events) THEN events ELSE events || p_event END,
                      last_event_at = greatest(last_event_at, p_at),
                      updated_at = clock_timestamp()
                  WHERE id = queued;
                ELSE
                  INSERT INTO messaging.notification_outbox
                    (case_id, channel, template, locale, events, queued_at, last_event_at, available_at)
                  VALUES (c.id, ch,
                    CASE WHEN s.discreet THEN 'citizen.notice.discreet' ELSE 'citizen.notice.generic' END,
                    coalesce(c.locale, 'am'), ARRAY[p_event], p_at, p_at,
                    messaging.notice_slot(c.id, ch, p_at + interval '15 minutes'));
                END IF;
                touched := touched + 1;
              END LOOP;
              RETURN touched;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.queue_notice(uuid, text, timestamptz) FROM PUBLIC',

            // The events of notifications.md §4, read from the audit event
            // written in the same transaction. T8 only when the officer
            // cancels; no notice for the citizen's own acts or T2, T5, T11,
            // T13, T15, T19.
            <<<'SQL'
            CREATE FUNCTION messaging.notice_for_event() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              ev text;
            BEGIN
              IF NEW.case_id IS NULL THEN
                RETURN NULL;
              END IF;
              IF NEW.action = 'case.state_changed' THEN
                ev := NEW.data->>'transition';
                IF ev = 't8' AND NEW.data->>'action' IS DISTINCT FROM 'cancel_request' THEN
                  RETURN NULL;
                END IF;
                IF ev IS NULL OR NOT (ev = ANY (ARRAY['t3', 't4', 't6', 't7', 't8', 't9', 't10', 't12', 't14', 't16', 't17', 't18', 't20', 't21', 't22'])) THEN
                  RETURN NULL;
                END IF;
              ELSIF NEW.action = 'message.posted' AND NEW.data->>'author_kind' = 'staff' THEN
                ev := 'staff_message';
              ELSE
                RETURN NULL;
              END IF;

              PERFORM messaging.queue_notice(NEW.case_id, ev, clock_timestamp());
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_notice_for_event AFTER INSERT ON audit.events FOR EACH ROW
            WHEN (NEW.action IN ('case.state_changed', 'message.posted'))
            EXECUTE FUNCTION messaging.notice_for_event()
            SQL,

            // Cancel the queued notices the case no longer allows: a channel
            // off or without its contact, or the generic form in discreet mode.
            <<<'SQL'
            CREATE FUNCTION messaging.cancel_disallowed_notices(p_case cases.cases) RETURNS integer
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              n integer;
            BEGIN
              UPDATE messaging.notification_outbox o
              SET status = 'cancelled', status_changed_at = clock_timestamp(), updated_at = clock_timestamp()
              FROM messaging.notice_settings(p_case) s
              WHERE o.case_id = p_case.id AND o.status = 'queued'
                AND (NOT messaging.channel_open(p_case, o.channel)
                     OR (s.discreet AND o.template <> 'citizen.notice.discreet'));
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.cancel_disallowed_notices(cases.cases) FROM PUBLIC',

            // A case that becomes sensitive or sea_sh goes discreet by default
            // at once: its queued generic notices are cancelled.
            <<<'SQL'
            CREATE FUNCTION messaging.sensitivity_changed() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM messaging.cancel_disallowed_notices(NEW);
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER messaging_notice_sensitivity AFTER UPDATE OF sensitivity ON cases.cases FOR EACH ROW
            WHEN (OLD.sensitivity IS DISTINCT FROM NEW.sensitivity)
            EXECUTE FUNCTION messaging.sensitivity_changed()
            SQL,

            // ---------------------------------------------------------------
            // The citizen (screen A26), with the proof of the case
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE FUNCTION messaging.preferences_view(p_case cases.cases)
            RETURNS TABLE (sms boolean, email boolean, push boolean, discreet boolean, discreet_by_default boolean,
                           has_sms_contact boolean, has_email_contact boolean)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT s.sms, s.email, s.push, s.discreet, s.discreet_by_default,
                     messaging.has_contact(p_case.id, 'sms'), messaging.has_contact(p_case.id, 'email')
              FROM messaging.notice_settings(p_case) s
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.preferences_view(cases.cases) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION citizen.notice_preferences(p_case_id uuid, p_proof text)
            RETURNS TABLE (sms boolean, email boolean, push boolean, discreet boolean, discreet_by_default boolean,
                           has_sms_contact boolean, has_email_contact boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              RETURN QUERY SELECT * FROM messaging.preferences_view(c);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.notice_preferences(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.notice_preferences(uuid, text) TO gms_citizen',

            // NULL keeps a setting. In the same transaction, the queued
            // notices the new setting no longer allows are cancelled.
            <<<'SQL'
            CREATE FUNCTION citizen.set_notice_preferences(
                p_case_id uuid, p_proof text, p_sms boolean, p_email boolean, p_push boolean, p_discreet boolean)
            RETURNS TABLE (sms boolean, email boolean, push boolean, discreet boolean, discreet_by_default boolean,
                           has_sms_contact boolean, has_email_contact boolean)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              p messaging.notice_preferences;
              cancelled integer;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              INSERT INTO messaging.notice_preferences AS t (case_id, sms, email, push, discreet)
              VALUES (c.id, coalesce(p_sms, false), coalesce(p_email, false), coalesce(p_push, false), p_discreet)
              ON CONFLICT (case_id) DO UPDATE SET
                sms = coalesce(p_sms, t.sms),
                email = coalesce(p_email, t.email),
                push = coalesce(p_push, t.push),
                discreet = coalesce(p_discreet, t.discreet),
                updated_at = clock_timestamp()
              RETURNING * INTO p;

              cancelled := messaging.cancel_disallowed_notices(c);

              PERFORM audit.append('citizen', NULL, NULL, 'notice.preferences_changed', c.id,
                'messaging.notice_preferences:' || c.id::text,
                jsonb_strip_nulls(jsonb_build_object('sms', p.sms, 'email', p.email, 'push', p.push,
                  'discreet', p.discreet, 'cancelled', cancelled)),
                NULL);

              RETURN QUERY SELECT * FROM messaging.preferences_view(c);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, boolean, boolean, boolean, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, boolean, boolean, boolean, boolean) TO gms_citizen',

            // The sender (a later slice) reads both tables; nobody writes
            // them directly.
            'ALTER TABLE messaging.notice_preferences ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY worker_reads ON messaging.notice_preferences FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON messaging.notice_preferences TO gms_worker',
            'ALTER TABLE messaging.notification_outbox ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY worker_reads ON messaging.notification_outbox FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON messaging.notification_outbox TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.set_notice_preferences(uuid, text, boolean, boolean, boolean, boolean)',
            'DROP FUNCTION citizen.notice_preferences(uuid, text)',
            'DROP FUNCTION messaging.preferences_view(cases.cases)',
            'DROP TRIGGER messaging_notice_sensitivity ON cases.cases',
            'DROP FUNCTION messaging.sensitivity_changed()',
            'DROP FUNCTION messaging.cancel_disallowed_notices(cases.cases)',
            'DROP TRIGGER messaging_notice_for_event ON audit.events',
            'DROP FUNCTION messaging.notice_for_event()',
            'DROP FUNCTION messaging.queue_notice(uuid, text, timestamptz)',
            'DROP FUNCTION messaging.notice_slot(uuid, text, timestamptz)',
            'DROP TABLE messaging.notification_outbox',
            'DROP FUNCTION messaging.guard_notification()',
            'DROP TABLE messaging.notice_preferences',
            'DROP FUNCTION messaging.guard_notice_preferences()',
            'DROP FUNCTION messaging.channel_open(cases.cases, text)',
            'DROP FUNCTION messaging.has_contact(uuid, text)',
            'DROP FUNCTION messaging.notice_settings(cases.cases)',
        ]);
    }
};
