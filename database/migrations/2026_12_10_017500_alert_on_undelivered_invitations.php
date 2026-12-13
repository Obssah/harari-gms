<?php

use App\Database\OwnerMigration;

/*
| Administrators are told when a new staff account's invitation was not
| delivered (ADR-0033; Q228; issue #801).
|
| - messaging.staff_system_alerts_at gains invitations_not_delivered, for
|   administrators: the approved account requests whose newest invitation
|   the sender gave up on (three failed sends, or expired before it was
|   sent) while the account is still active with no password. One alert,
|   dated at the latest such give-up; tries is how many requests wait for
|   a resend. It stays until each is resent, used, or its account
|   disabled, and names no one: no address, name or token.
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
              UNION ALL
              SELECT 'evidence_quota_near', q.at, NULL, NULL, NULL, q.n, NULL
              FROM (SELECT min(w.occurred_at) FILTER (WHERE w.running * 10 >= evidence.citizen_daily_bytes() * 9) AS at,
                           count(*)::integer AS n
                    FROM (SELECT k.occurred_at,
                                 sum(e.size_bytes) OVER (ORDER BY k.occurred_at, k.id) AS running
                          FROM evidence.custody_events k
                          JOIN evidence.evidence_items e ON e.id = k.evidence_id
                          WHERE k.event = 'uploaded' AND k.actor_kind = 'citizen'
                            AND k.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                            AND k.occurred_at <= p_at) w) q
              WHERE q.at IS NOT NULL
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              UNION ALL
              SELECT 'case_views_unusual', max(v.at), NULL, NULL, NULL, count(*)::integer, max(v.n)::integer
              FROM (SELECT t.n, t.firsts[greatest(50, ceil(3 * coalesce(b.n, 0) / 7.0)::integer)] AS at
                    FROM (SELECT d.actor_ref, count(*) AS n, array_agg(d.first_at ORDER BY d.first_at) AS firsts
                          FROM (SELECT e.actor_ref, e.case_id, min(e.occurred_at) AS first_at
                                FROM audit.events e
                                WHERE e.action = 'case.viewed' AND e.actor_kind = 'staff'
                                  AND e.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                                  AND e.occurred_at <= p_at
                                GROUP BY e.actor_ref, e.case_id) d
                          GROUP BY d.actor_ref) t
                    LEFT JOIN (SELECT e.actor_ref,
                                      count(DISTINCT (e.case_id, (e.occurred_at AT TIME ZONE 'Africa/Addis_Ababa')::date)) AS n
                               FROM audit.events e
                               WHERE e.action = 'case.viewed' AND e.actor_kind = 'staff'
                                 AND e.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa') - interval '7 days'
                                 AND e.occurred_at < (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                               GROUP BY e.actor_ref) b ON b.actor_ref = t.actor_ref) v
              WHERE v.at IS NOT NULL
                AND sla.staff_acts_as(ARRAY['dpo']) IS NOT NULL
              HAVING count(*) > 0
              UNION ALL
              SELECT 'receipt_guessing', g.bucket, NULL, NULL, NULL, g.wrong_pins, g.unknown_lookups
              FROM (SELECT ceil(5 * coalesce(sum(b.wrong_pins + b.unknown_lookups), 0) / 2004.0) AS usual
                    FROM identity.receipt_guesses b
                    WHERE b.bucket > p_at - interval '7 days' AND b.bucket <= p_at - interval '1 hour') u
              CROSS JOIN LATERAL (SELECT k.bucket, k.wrong_pins, k.unknown_lookups
                    FROM identity.receipt_guesses k
                    WHERE k.bucket > p_at - interval '1 hour' AND k.bucket <= p_at
                      AND k.wrong_pins + k.unknown_lookups >= greatest(20, u.usual)
                    ORDER BY k.bucket DESC
                    LIMIT 1) g
              WHERE sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              UNION ALL
              SELECT 'invitations_not_delivered', max(n.given_up_at), NULL, NULL, NULL, count(*)::integer, NULL
              FROM (SELECT DISTINCT ON (i.account_request_id) i.staff_user_id, i.given_up_at
                    FROM access.staff_invitations i
                    WHERE i.created_at <= p_at
                    ORDER BY i.account_request_id, i.created_at DESC, i.id DESC) n
              JOIN access.staff_users s ON s.id = n.staff_user_id
              WHERE n.given_up_at IS NOT NULL AND n.given_up_at <= p_at
                AND s.status = 'active' AND s.password_hash IS NULL
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              HAVING count(*) > 0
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
              UNION ALL
              SELECT 'evidence_quota_near', q.at, NULL, NULL, NULL, q.n, NULL
              FROM (SELECT min(w.occurred_at) FILTER (WHERE w.running * 10 >= evidence.citizen_daily_bytes() * 9) AS at,
                           count(*)::integer AS n
                    FROM (SELECT k.occurred_at,
                                 sum(e.size_bytes) OVER (ORDER BY k.occurred_at, k.id) AS running
                          FROM evidence.custody_events k
                          JOIN evidence.evidence_items e ON e.id = k.evidence_id
                          WHERE k.event = 'uploaded' AND k.actor_kind = 'citizen'
                            AND k.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                            AND k.occurred_at <= p_at) w) q
              WHERE q.at IS NOT NULL
                AND sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
              UNION ALL
              SELECT 'case_views_unusual', max(v.at), NULL, NULL, NULL, count(*)::integer, max(v.n)::integer
              FROM (SELECT t.n, t.firsts[greatest(50, ceil(3 * coalesce(b.n, 0) / 7.0)::integer)] AS at
                    FROM (SELECT d.actor_ref, count(*) AS n, array_agg(d.first_at ORDER BY d.first_at) AS firsts
                          FROM (SELECT e.actor_ref, e.case_id, min(e.occurred_at) AS first_at
                                FROM audit.events e
                                WHERE e.action = 'case.viewed' AND e.actor_kind = 'staff'
                                  AND e.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                                  AND e.occurred_at <= p_at
                                GROUP BY e.actor_ref, e.case_id) d
                          GROUP BY d.actor_ref) t
                    LEFT JOIN (SELECT e.actor_ref,
                                      count(DISTINCT (e.case_id, (e.occurred_at AT TIME ZONE 'Africa/Addis_Ababa')::date)) AS n
                               FROM audit.events e
                               WHERE e.action = 'case.viewed' AND e.actor_kind = 'staff'
                                 AND e.occurred_at >= (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa') - interval '7 days'
                                 AND e.occurred_at < (date_trunc('day', p_at AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa')
                               GROUP BY e.actor_ref) b ON b.actor_ref = t.actor_ref) v
              WHERE v.at IS NOT NULL
                AND sla.staff_acts_as(ARRAY['dpo']) IS NOT NULL
              HAVING count(*) > 0
              UNION ALL
              SELECT 'receipt_guessing', g.bucket, NULL, NULL, NULL, g.wrong_pins, g.unknown_lookups
              FROM (SELECT ceil(5 * coalesce(sum(b.wrong_pins + b.unknown_lookups), 0) / 2004.0) AS usual
                    FROM identity.receipt_guesses b
                    WHERE b.bucket > p_at - interval '7 days' AND b.bucket <= p_at - interval '1 hour') u
              CROSS JOIN LATERAL (SELECT k.bucket, k.wrong_pins, k.unknown_lookups
                    FROM identity.receipt_guesses k
                    WHERE k.bucket > p_at - interval '1 hour' AND k.bucket <= p_at
                      AND k.wrong_pins + k.unknown_lookups >= greatest(20, u.usual)
                    ORDER BY k.bucket DESC
                    LIMIT 1) g
              WHERE sla.staff_acts_as(ARRAY['administrator']) IS NOT NULL
            $$
            SQL,
        ]);
    }
};
