<?php

use App\Database\OwnerMigration;

/*
| Administrators and the DPO are told when the sender reached the cap on
| contact reads (issue #671; threat model §6.7 and §11 item 5;
| notifications.md §6; Q189).
|
| - identity.notification_contact refuses (53400) once 600 contacts were
|   read in the past hour, and SendNotices stops its batch there: that is
|   the pause. Nobody was told.
| - messaging.staff_system_alerts_at gains contact_reads_capped: one
|   alert, dated at the last read in the 24 hours up to the time asked at
|   which the hour up to it, (read - 1 hour, read], held 600 reads, the
|   same window as the cap. tries is the reads in those 24 hours. It names
|   no case and no contact; the audit log lists each read as
|   contact.resolved.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.staff_system_alerts_at(p_at timestamptz)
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
              UNION ALL
              SELECT 'otp_budget_spent', b.at, NULL, NULL, 'sms', b.n, NULL
              FROM (SELECT count(*)::integer AS n,
                           (array_agg(q.requested_at ORDER BY q.requested_at, q.id))[2000] AS at
                    FROM identity.otp_challenges q
                    WHERE q.requested_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                      AND q.requested_at <= p_at) b
              WHERE b.n >= 2000
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              UNION ALL
              SELECT 'exclusion_drift', k.checked_at, NULL, NULL, NULL, k.cases_checked, k.cases_repaired
              FROM cases.exclusion_checks k
              WHERE k.cases_repaired > 0 AND k.checked_at > p_at - interval '7 days' AND k.checked_at <= p_at
                AND sla.staff_acts_as(ARRAY['dpo']) IS NOT NULL
              UNION ALL
              SELECT 'contact_reads_capped', c.at, NULL, NULL, NULL, c.n, NULL
              FROM (SELECT max(w.created_at) FILTER (WHERE w.in_hour >= 600 AND w.created_at > p_at - interval '24 hours') AS at,
                           (count(*) FILTER (WHERE w.created_at > p_at - interval '24 hours'))::integer AS n
                    FROM (SELECT r.created_at,
                                 count(*) OVER (ORDER BY r.created_at
                                   RANGE BETWEEN interval '59 minutes 59.999999 seconds' PRECEDING AND CURRENT ROW) AS in_hour
                          FROM messaging.contact_reads r
                          WHERE r.created_at > p_at - interval '25 hours' AND r.created_at <= p_at) w) c
              WHERE c.at IS NOT NULL
                AND sla.staff_acts_as(ARRAY['administrator', 'dpo']) IS NOT NULL
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION messaging.staff_system_alerts_at(p_at timestamptz)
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
              UNION ALL
              SELECT 'otp_budget_spent', b.at, NULL, NULL, 'sms', b.n, NULL
              FROM (SELECT count(*)::integer AS n,
                           (array_agg(q.requested_at ORDER BY q.requested_at, q.id))[2000] AS at
                    FROM identity.otp_challenges q
                    WHERE q.requested_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                      AND q.requested_at <= p_at) b
              WHERE b.n >= 2000
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              UNION ALL
              SELECT 'exclusion_drift', k.checked_at, NULL, NULL, NULL, k.cases_checked, k.cases_repaired
              FROM cases.exclusion_checks k
              WHERE k.cases_repaired > 0 AND k.checked_at > p_at - interval '7 days' AND k.checked_at <= p_at
                AND sla.staff_acts_as(ARRAY['dpo']) IS NOT NULL
            $$
            SQL,
        ]);
    }
};
