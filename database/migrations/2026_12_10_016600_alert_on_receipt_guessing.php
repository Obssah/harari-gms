<?php

use App\Database\OwnerMigration;

/*
| Administrators are told when receipts are being guessed (issue #717;
| threat model §6.1 control 5, TM-3.1; Q199).
|
| - identity.receipt_guesses counts, per 5-minute bucket, the wrong PINs
|   checked on known receipts and the receipt lookups that matched
|   nothing. It holds counts only: no receipt, lookup hash, PIN or
|   address. Only the owner's functions reach it.
| - identity.count_receipt_guess adds one to the current bucket. It is
|   called inside citizen.receipt_attempt (a wrong PIN that was checked;
|   tries refused while locked are not PIN checks) and inside
|   citizen.receipt_lookup (no receipt found), so the citizen site makes
|   no extra call and the timing of a right and a wrong PIN is unchanged.
| - messaging.staff_system_alerts_at gains receipt_guessing, for
|   administrators: a bucket in the past hour whose wrong PINs and
|   unknown receipts together reach five times the usual 5 minutes (the
|   7 days before, up to an hour ago) and at least 20. Dated at the
|   latest such bucket; tries is its wrong PINs, failed its unknown
|   receipts. The Alertmanager page to the on-call officer (control 5b)
|   waits for staging (Q30).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE identity.receipt_guesses (
                bucket timestamptz PRIMARY KEY CHECK (bucket = date_bin('5 minutes', bucket, timestamptz '2000-01-01 00:00:00+00')),
                wrong_pins integer NOT NULL DEFAULT 0 CHECK (wrong_pins >= 0),
                unknown_lookups integer NOT NULL DEFAULT 0 CHECK (unknown_lookups >= 0)
            )
            SQL,
            "COMMENT ON TABLE identity.receipt_guesses IS 'Wrong PINs and receipt lookups that matched nothing, per 5 minutes (threat model §6.1 control 5). Counts only.'",
            'ALTER TABLE identity.receipt_guesses ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE identity.receipt_guesses FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE FUNCTION identity.count_receipt_guess(p_unknown boolean)
            RETURNS void
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              INSERT INTO identity.receipt_guesses AS g (bucket, wrong_pins, unknown_lookups)
              VALUES (date_bin('5 minutes', clock_timestamp(), timestamptz '2000-01-01 00:00:00+00'),
                      CASE WHEN p_unknown THEN 0 ELSE 1 END, CASE WHEN p_unknown THEN 1 ELSE 0 END)
              ON CONFLICT (bucket) DO UPDATE
              SET wrong_pins = g.wrong_pins + EXCLUDED.wrong_pins,
                  unknown_lookups = g.unknown_lookups + EXCLUDED.unknown_lookups
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION identity.count_receipt_guess(boolean) FROM PUBLIC',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.receipt_lookup(p_lookup_hash text)
            RETURNS TABLE (receipt_id uuid, pin_hash text, locked_until timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RETURN QUERY
                SELECT r.id, r.pin_hash, CASE WHEN r.locked_until > clock_timestamp() THEN r.locked_until END
                FROM identity.receipts r
                WHERE r.lookup_hash = p_lookup_hash;
              IF NOT FOUND THEN
                PERFORM identity.count_receipt_guess(true);
              END IF;
            END
            $$
            SQL,

            // ADR-0017 control 4 and TM-3.3 as in 016200; control 5: each
            // wrong PIN checked is counted.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.receipt_attempt(p_receipt_id uuid, p_ok boolean)
            RETURNS TABLE (case_id uuid, proof text, expires_at timestamptz, locked_until timestamptz, failed_since_open integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r identity.receipts;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              SELECT * INTO r FROM identity.receipts WHERE id = p_receipt_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such receipt' USING ERRCODE = 'no_data_found';
              END IF;

              IF r.locked_until > moment THEN
                RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
                RETURN;
              END IF;

              IF p_ok THEN
                UPDATE identity.receipts
                SET failed_attempts = 0, lock_level = 0, locked_until = NULL, failed_since_open = 0
                WHERE id = r.id;
                RETURN QUERY
                  SELECT rc.case_id, identity.make_proof(r.id, rc.case_id, expiry), expiry, NULL::timestamptz, r.failed_since_open
                  FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id
                  ORDER BY rc.case_id;
                RETURN;
              END IF;

              PERFORM identity.count_receipt_guess(false);

              IF r.failed_attempts + 1 >= 5 THEN
                UPDATE identity.receipts
                SET failed_attempts = 0,
                    failed_since_open = least(r.failed_since_open + 1, 1000000),
                    lock_level = r.lock_level + 1,
                    locked_until = moment + least(interval '15 minutes' * power(2, r.lock_level), interval '24 hours')
                WHERE id = r.id
                RETURNING identity.receipts.locked_until INTO r.locked_until;
              ELSE
                UPDATE identity.receipts
                SET failed_attempts = r.failed_attempts + 1, failed_since_open = least(r.failed_since_open + 1, 1000000), locked_until = NULL
                WHERE id = r.id;
                r.locked_until := NULL;
              END IF;

              RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
            END
            $$
            SQL,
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
            $$
            SQL,

            // ADR-0017 control 4: 5 failures lock for 15 minutes, then each
            // further lock doubles, up to 24 hours. A success resets both.
            // While locked, even the right PIN is refused.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.receipt_attempt(p_receipt_id uuid, p_ok boolean)
            RETURNS TABLE (case_id uuid, proof text, expires_at timestamptz, locked_until timestamptz, failed_since_open integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r identity.receipts;
              moment timestamptz := clock_timestamp();
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              SELECT * INTO r FROM identity.receipts WHERE id = p_receipt_id FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such receipt' USING ERRCODE = 'no_data_found';
              END IF;

              IF r.locked_until > moment THEN
                RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
                RETURN;
              END IF;

              IF p_ok THEN
                UPDATE identity.receipts
                SET failed_attempts = 0, lock_level = 0, locked_until = NULL, failed_since_open = 0
                WHERE id = r.id;
                RETURN QUERY
                  SELECT rc.case_id, identity.make_proof(r.id, rc.case_id, expiry), expiry, NULL::timestamptz, r.failed_since_open
                  FROM identity.receipt_cases rc WHERE rc.receipt_id = r.id
                  ORDER BY rc.case_id;
                RETURN;
              END IF;

              IF r.failed_attempts + 1 >= 5 THEN
                UPDATE identity.receipts
                SET failed_attempts = 0,
                    failed_since_open = least(r.failed_since_open + 1, 1000000),
                    lock_level = r.lock_level + 1,
                    locked_until = moment + least(interval '15 minutes' * power(2, r.lock_level), interval '24 hours')
                WHERE id = r.id
                RETURNING identity.receipts.locked_until INTO r.locked_until;
              ELSE
                UPDATE identity.receipts
                SET failed_attempts = r.failed_attempts + 1, failed_since_open = least(r.failed_since_open + 1, 1000000), locked_until = NULL
                WHERE id = r.id;
                r.locked_until := NULL;
              END IF;

              RETURN QUERY SELECT NULL::uuid, NULL::text, NULL::timestamptz, r.locked_until, NULL::integer;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.receipt_lookup(p_lookup_hash text)
            RETURNS TABLE (receipt_id uuid, pin_hash text, locked_until timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT r.id, r.pin_hash, CASE WHEN r.locked_until > clock_timestamp() THEN r.locked_until END
              FROM identity.receipts r
              WHERE r.lookup_hash = p_lookup_hash
            $$
            SQL,
            'DROP FUNCTION identity.count_receipt_guess(boolean)',
            'DROP TABLE identity.receipt_guesses',
        ]);
    }
};
