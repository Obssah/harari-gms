<?php

use App\Database\OwnerMigration;

/*
| The staff alert queue (issue #202; notifications.md §6; Q68, Q69).
| Module M5, Lane 2. The second of three slices of the external staff
| alerts (`staff.alert`): choices (#200), then this queue, then the sender.
|
| - messaging.staff_alerts: one row per alert to send, kept apart from the
|   citizen outbox. It holds a count and no contact, case or text: the
|   sender reads the person's current choice when it sends. A daily check
|   that found nothing leaves an 'empty' row, so a person gets at most one
|   digest a day. Rows are never changed or deleted in this slice.
| - messaging.queue_staff_alerts_at(at) queues the alerts due at that time
|   for each active person with a choice, counting the cases among their
|   items in messaging.staff_notice_items (so exclusions and visibility
|   hold). Owner only, so tests can choose the time.
|     daily: from 07:00 local, once a local day; counts the cases with an
|       unread item or a standing item (an unaccepted assignment, a hold
|       review due, an approval waiting).
|     immediate: at most once an hour; counts the cases with unread items
|       newer than the last alert's newest item.
|     SMS: nothing is queued between 21:00 and 07:00 local.
| - messaging.queue_staff_alerts() runs it at now(), for gms_worker, every
|   15 minutes (gms:staff-alerts-queue).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.staff_alerts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                cadence text NOT NULL CHECK (cadence IN ('daily', 'immediate')),
                channel text NOT NULL CHECK (channel IN ('sms', 'email')),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                case_count integer NOT NULL CHECK (case_count >= 0),
                newest_item_at timestamptz,
                status text NOT NULL CHECK (status IN ('queued', 'empty')),
                queued_at timestamptz NOT NULL,
                CONSTRAINT staff_alerts_empty CHECK ((status = 'empty') = (case_count = 0)),
                CONSTRAINT staff_alerts_newest CHECK ((case_count = 0) = (newest_item_at IS NULL)),
                CONSTRAINT staff_alerts_empty_daily CHECK (status <> 'empty' OR cadence = 'daily')
            )
            SQL,
            "COMMENT ON TABLE messaging.staff_alerts IS 'Content-free staff.alert counts waiting for the sender (notifications.md §6; Q68, Q69). No contact, case or text; empty rows mark a daily check that found nothing.'",
            'CREATE INDEX staff_alerts_person_idx ON messaging.staff_alerts (staff_user_id, cadence, queued_at DESC)',
            "CREATE INDEX staff_alerts_queued_idx ON messaging.staff_alerts (queued_at) WHERE status = 'queued'",
            'ALTER TABLE messaging.staff_alerts ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.staff_alerts FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION messaging.guard_staff_alert() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'staff alerts are only queued; the sender changes them' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER guard_staff_alert BEFORE UPDATE OR DELETE ON messaging.staff_alerts FOR EACH ROW EXECUTE FUNCTION messaging.guard_staff_alert()',

            <<<'SQL'
            CREATE FUNCTION messaging.queue_staff_alerts_at(p_at timestamptz)
            RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              local_at timestamp := p_at AT TIME ZONE 'Africa/Addis_Ababa';
              today date := (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date;
              before text := current_setting('app.staff_id', true);
              ch record;
              seen timestamptz;
              since timestamptz;
              cases integer;
              newest timestamptz;
              queued integer := 0;
            BEGIN
              IF p_at IS NULL THEN
                RAISE EXCEPTION 'give the time to queue for' USING ERRCODE = '22023';
              END IF;
              PERFORM pg_advisory_xact_lock(hashtext('messaging.queue_staff_alerts'));

              FOR ch IN
                SELECT a.staff_user_id, a.channel, a.cadence, a.locale
                FROM access.staff_alert_choices a
                JOIN access.staff_users u ON u.id = a.staff_user_id
                WHERE u.status = 'active'
                ORDER BY a.staff_user_id
              LOOP
                CONTINUE WHEN ch.channel = 'sms' AND (local_at::time >= time '21:00' OR local_at::time < time '07:00');

                SELECT r.seen_until INTO seen FROM access.staff_notice_reads r WHERE r.staff_user_id = ch.staff_user_id;
                seen := coalesce(seen, '-infinity');

                IF ch.cadence = 'daily' THEN
                  CONTINUE WHEN local_at::time < time '07:00';
                  CONTINUE WHEN EXISTS (
                    SELECT 1 FROM messaging.staff_alerts s
                    WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'daily'
                      AND (s.queued_at AT TIME ZONE 'Africa/Addis_Ababa')::date = today);

                  PERFORM set_config('app.staff_id', ch.staff_user_id::text, true);
                  SELECT count(DISTINCT n.case_id), max(n.at) INTO cases, newest
                  FROM messaging.staff_notice_items(today) n
                  WHERE n.at > seen OR n.kind IN ('assignment', 'hold_review_due', 'approval_waiting');
                ELSE
                  CONTINUE WHEN EXISTS (
                    SELECT 1 FROM messaging.staff_alerts s
                    WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'immediate'
                      AND s.queued_at > p_at - interval '1 hour');

                  SELECT max(s.newest_item_at) INTO since
                  FROM messaging.staff_alerts s
                  WHERE s.staff_user_id = ch.staff_user_id AND s.cadence = 'immediate';

                  PERFORM set_config('app.staff_id', ch.staff_user_id::text, true);
                  SELECT count(DISTINCT n.case_id), max(n.at) INTO cases, newest
                  FROM messaging.staff_notice_items(today) n
                  WHERE n.at > greatest(seen, coalesce(since, '-infinity'));
                  CONTINUE WHEN cases = 0;
                END IF;

                INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at)
                VALUES (ch.staff_user_id, ch.cadence, ch.channel, ch.locale, cases, newest,
                        CASE WHEN cases = 0 THEN 'empty' ELSE 'queued' END, p_at);
                IF cases > 0 THEN
                  queued := queued + 1;
                END IF;
              END LOOP;

              PERFORM set_config('app.staff_id', coalesce(before, ''), true);
              RETURN queued;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.queue_staff_alerts_at(timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.queue_staff_alerts()
            RETURNS integer
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT messaging.queue_staff_alerts_at(now())
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.queue_staff_alerts() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.queue_staff_alerts() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.queue_staff_alerts()',
            'DROP FUNCTION messaging.queue_staff_alerts_at(timestamptz)',
            'DROP TABLE messaging.staff_alerts',
            'DROP FUNCTION messaging.guard_staff_alert()',
        ]);
    }
};
