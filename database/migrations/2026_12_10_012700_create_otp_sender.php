<?php

use App\Database\OwnerMigration;

/*
| Sending the phone OTP codes, part b (issue #372; notifications.md §9;
| threat model TM-3.5; Q145, Q146). Part a (#370) keeps the codes; this
| sends them, by SMS only.
|
| - messaging.claim_otp_codes(limit), for gms_worker: the live codes not
|   yet sent (under 5 minutes, not used, not spent), oldest first; a claim
|   left for a minute is taken back. OTPs ignore quiet hours and discreet
|   mode: the citizen has just asked (§9).
| - messaging.record_otp_code(challenge, sent), for gms_worker: sent wipes
|   the sealed number and code; a failure gives the code up and wipes them
|   too, as a retry would come too late; the citizen asks again.
| - config.message_template_variables: the outside template citizen.otp,
|   with :code only (D08; §5.3).
| - messaging.staff_system_alerts_at: otp_budget_spent, for
|   administrators, once 2000 codes were asked for in the day (Addis
|   Ababa), dated at the 2000th.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION messaging.claim_otp_codes(p_limit integer)
            RETURNS TABLE (id uuid, locale text, wrapped_dek text, phone_enc text, code_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            BEGIN
              RETURN QUERY
              WITH due AS (
                SELECT q.id FROM identity.otp_challenges q
                WHERE q.sent_at IS NULL AND q.given_up_at IS NULL AND q.used_at IS NULL AND q.wrong_tries < 5
                  AND q.wrapped_dek IS NOT NULL
                  AND q.requested_at > clock_timestamp() - interval '5 minutes'
                  AND (q.claimed_at IS NULL OR q.claimed_at < clock_timestamp() - interval '1 minute')
                ORDER BY q.requested_at, q.id
                LIMIT p_limit
                FOR UPDATE SKIP LOCKED
              )
              UPDATE identity.otp_challenges q SET claimed_at = clock_timestamp()
              FROM due WHERE q.id = due.id
              RETURNING q.id, q.locale, q.wrapped_dek, q.phone_enc, q.code_enc;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.claim_otp_codes(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.claim_otp_codes(integer) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION messaging.record_otp_code(p_challenge_id uuid, p_sent boolean) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              q identity.otp_challenges;
            BEGIN
              SELECT * INTO q FROM identity.otp_challenges WHERE id = p_challenge_id FOR UPDATE;
              IF NOT FOUND OR q.claimed_at IS NULL OR q.wrapped_dek IS NULL THEN
                RAISE EXCEPTION 'that code is not claimed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              IF p_sent THEN
                UPDATE identity.otp_challenges
                SET sent_at = clock_timestamp(), claimed_at = NULL, wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL
                WHERE id = q.id;
                PERFORM audit.append('system', NULL, NULL, 'otp.sent', NULL,
                  'identity.otp_challenges:' || q.id::text, '{}'::jsonb, NULL);
                RETURN 'sent';
              END IF;

              UPDATE identity.otp_challenges
              SET given_up_at = clock_timestamp(), claimed_at = NULL, phone_p2 = NULL,
                  wrapped_dek = NULL, phone_enc = NULL, code_enc = NULL
              WHERE id = q.id;
              PERFORM audit.append('system', NULL, NULL, 'otp.given_up', NULL,
                'identity.otp_challenges:' || q.id::text, '{}'::jsonb, NULL);
              RETURN 'failed';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.record_otp_code(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.record_otp_code(uuid, boolean) TO gms_worker',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'citizen.receipt_copy' THEN ARRAY['receipt']
                WHEN 'citizen.otp' THEN ARRAY['code']
                WHEN 'staff.alert' THEN ARRAY['count']
                WHEN 'letter.opening' THEN ARRAY['date', 'reference']
                WHEN 'letter.t4.redirected' THEN ARRAY['contact', 'referral']
                WHEN 'letter.t4.referral_hours' THEN ARRAY['hours']
                WHEN 'letter.appeal_by' THEN ARRAY['date']
                WHEN 'letter.rate_by' THEN ARRAY['date']
                WHEN 'letter.t4.not_accepted' THEN '{}'::text[]
                WHEN 'letter.t12' THEN '{}'::text[]
                WHEN 'letter.t12.corrective_action' THEN '{}'::text[]
                WHEN 'letter.t17' THEN '{}'::text[]
                WHEN 'letter.t18' THEN '{}'::text[]
                WHEN 'letter.t20' THEN '{}'::text[]
                WHEN 'letter.reasons' THEN '{}'::text[]
                WHEN 'letter.closing' THEN '{}'::text[]
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141, Q146). Keep in step with TemplateLinter::VARIABLES.'",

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
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'citizen.receipt_copy' THEN ARRAY['receipt']
                WHEN 'staff.alert' THEN ARRAY['count']
                WHEN 'letter.opening' THEN ARRAY['date', 'reference']
                WHEN 'letter.t4.redirected' THEN ARRAY['contact', 'referral']
                WHEN 'letter.t4.referral_hours' THEN ARRAY['hours']
                WHEN 'letter.appeal_by' THEN ARRAY['date']
                WHEN 'letter.rate_by' THEN ARRAY['date']
                WHEN 'letter.t4.not_accepted' THEN '{}'::text[]
                WHEN 'letter.t12' THEN '{}'::text[]
                WHEN 'letter.t12.corrective_action' THEN '{}'::text[]
                WHEN 'letter.t17' THEN '{}'::text[]
                WHEN 'letter.t18' THEN '{}'::text[]
                WHEN 'letter.t20' THEN '{}'::text[]
                WHEN 'letter.reasons' THEN '{}'::text[]
                WHEN 'letter.closing' THEN '{}'::text[]
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141). Keep in step with TemplateLinter::VARIABLES.'",
            'DROP FUNCTION messaging.record_otp_code(uuid, boolean)',
            'DROP FUNCTION messaging.claim_otp_codes(integer)',
        ]);
    }
};
