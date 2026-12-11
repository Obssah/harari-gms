<?php

use App\Database\OwnerMigration;

/*
| System alerts in the staff notification centre (issue #208;
| notifications.md §6; sla-escalation.md §6, §7; Q72). Module M5, Lane 2.
|
| - messaging.staff_system_alerts(), for gms_staff: the alerts about the
|   system itself, for app.staff_id, worked out when asked; nothing is
|   stored per alert. Each belongs to no case and carries no case data.
|   - holiday_calendar_missing, for administrators and content owners: an
|     Ethiopian year has no confirmed movable holiday. The next year is
|     checked from 60 days before its Meskerem 1, and the current year
|     always, as its Meskerem 1 has passed (sla-escalation.md §6).
|   - shutdown_still_declared, for the Grievance Office head and shutdown
|     deputies: the open shutdown started 7 or more days ago (a backdated
|     start counts from the start). Its time moves
|     on each day, so it is unread again daily (sla-escalation.md §7.4).
|   - delivery_failures, for administrators: in the past hour, one channel
|     had at least 10 tries at citizen notices and at least a quarter of
|     them failed (Q72).
| - messaging.staff_system_alerts_at(at), owner only, is the same at a
|   given time, so the tests do not depend on the clock.
| - Not here: the SMS gateway's failover (there is one gateway port for
|   now) and unseal requests waiting (a case item, next).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION messaging.staff_system_alerts_at(p_at timestamptz)
            RETURNS TABLE (kind text, at timestamptz, eth_year integer, days integer, channel text, tries integer, failed integer)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT 'holiday_calendar_missing',
                     (sla.gregorian_of(y.year, 1, 1) - CASE WHEN y.year > t.this_year THEN 60 ELSE 0 END)::timestamp AT TIME ZONE 'Africa/Addis_Ababa',
                     y.year, NULL::integer, NULL::text, NULL::integer, NULL::integer
              FROM (SELECT cases.ethiopian_year(p_at) AS this_year, (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date AS today) t
              CROSS JOIN LATERAL (VALUES (t.this_year), (t.this_year + 1)) AS y (year)
              WHERE t.today >= sla.gregorian_of(y.year, 1, 1) - 60
                AND NOT EXISTS (SELECT 1 FROM sla.holidays h
                  WHERE h.eth_year = y.year AND h.confirmed_at IS NOT NULL AND h.removed_at IS NULL)
                AND sla.staff_acts_as(ARRAY['administrator', 'content_owner']) IS NOT NULL
              UNION ALL
              SELECT 'shutdown_still_declared', s.started_at + make_interval(days => d.n), NULL, d.n, NULL, NULL, NULL
              FROM sla.shutdown_declarations s
              CROSS JOIN LATERAL (SELECT floor(extract(epoch FROM p_at - s.started_at) / 86400)::integer AS n) d
              WHERE s.ended_at IS NULL AND d.n >= 7
                AND sla.staff_acts_as(ARRAY['grievance_office_head', 'shutdown_deputy']) IS NOT NULL
              UNION ALL
              SELECT 'delivery_failures', max(a.created_at) FILTER (WHERE a.outcome = 'failed'), NULL, NULL, o.channel,
                     count(*)::integer, (count(*) FILTER (WHERE a.outcome = 'failed'))::integer
              FROM messaging.delivery_attempts a
              JOIN messaging.notification_outbox o ON o.id = a.outbox_id
              WHERE a.created_at > p_at - interval '1 hour' AND a.created_at <= p_at
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              GROUP BY o.channel
              HAVING count(*) >= 10 AND 4 * count(*) FILTER (WHERE a.outcome = 'failed') >= count(*)
            $$
            SQL,
            "COMMENT ON FUNCTION messaging.staff_system_alerts_at(timestamptz) IS 'The system alerts for app.staff_id at a given time (notifications.md §6; #208, Q72). Owner only; staff call messaging.staff_system_alerts().'",
            'REVOKE EXECUTE ON FUNCTION messaging.staff_system_alerts_at(timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION messaging.staff_system_alerts()
            RETURNS TABLE (kind text, at timestamptz, eth_year integer, days integer, channel text, tries integer, failed integer)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT * FROM messaging.staff_system_alerts_at(now()) $$
            SQL,
            "COMMENT ON FUNCTION messaging.staff_system_alerts() IS 'The staff notification centre''s system alerts for app.staff_id, now (notifications.md §6; #208, Q72).'",
            'REVOKE EXECUTE ON FUNCTION messaging.staff_system_alerts() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.staff_system_alerts() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.staff_system_alerts()',
            'DROP FUNCTION messaging.staff_system_alerts_at(timestamptz)',
        ]);
    }
};
