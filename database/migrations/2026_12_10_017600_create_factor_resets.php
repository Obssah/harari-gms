<?php

use App\Database\OwnerMigration;

/*
| A staff member who lost their authenticator app, part a (ASVS V6.4.4,
| V6.4.6; ADR-0034; Q229; issue #803).
|
| - access.factor_resets: one administrator asks to reset another active
|   account that has a password, with a reason, after a step-up
|   (access.factor_reset_request); never their own; one pending per
|   account. A second administrator, never the one who asked and never the
|   person, approves or rejects it after their own step-up
|   (access.factor_reset_approve); a rejection needs a reason.
| - Approving, in one transaction: the account's password hash, its
|   authenticator secret and confirmation, its recovery codes, its lock and
|   failed sign-ins are cleared, sessions_valid_after moves to now, and a
|   one-use 24-hour invitation to the account's own address is made, sealed
|   for the sender as for a new account (ADR-0033). Roles stay.
| - access.staff_invitations gains factor_reset_id: each invitation is for
|   exactly one account request or one reset.
| - access.staff_invitation_states lists account requests only;
|   access.resend_invitation and the invitations_not_delivered alert look
|   at the account's newest invitation, whichever made it.
| - Events: access.factor_reset_requested, access.factor_reset,
|   access.factor_reset_rejected. None holds the address or the token.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.factor_resets (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                request_step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id),
                decision text CHECK (decision IN ('approved', 'rejected')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                decision_reason text CHECK (char_length(btrim(decision_reason)) BETWEEN 10 AND 2000),
                decide_step_up_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT factor_resets_not_own CHECK (requested_by <> staff_user_id),
                CONSTRAINT factor_resets_four_eyes CHECK (decided_by <> requested_by AND decided_by <> staff_user_id),
                CONSTRAINT factor_resets_decision_complete CHECK (
                  (decision IS NULL) = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)
                  AND (decided_at IS NULL) = (decide_step_up_id IS NULL)),
                CONSTRAINT factor_resets_rejected_has_reason CHECK (decision IS DISTINCT FROM 'rejected' OR decision_reason IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE access.factor_resets IS 'D12: a reset of a staff member who lost their authenticator, asked for by one administrator and decided by a second (ASVS V6.4.4; ADR-0034).'",
            'CREATE UNIQUE INDEX factor_resets_one_pending ON access.factor_resets (staff_user_id) WHERE decision IS NULL',
            'ALTER TABLE access.factor_resets ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.factor_resets FORCE ROW LEVEL SECURITY',
            'CREATE POLICY administrators_read ON access.factor_resets FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON access.factor_resets TO gms_staff',

            'ALTER TABLE access.staff_invitations ADD COLUMN factor_reset_id uuid REFERENCES access.factor_resets (id)',
            'ALTER TABLE access.staff_invitations ALTER COLUMN account_request_id DROP NOT NULL',
            'ALTER TABLE access.staff_invitations ADD CONSTRAINT staff_invitations_one_reason CHECK (num_nonnulls(account_request_id, factor_reset_id) = 1)',
            'CREATE INDEX staff_invitations_factor_reset_id_idx ON access.staff_invitations (factor_reset_id)',

            <<<'SQL'
            CREATE FUNCTION access.request_factor_reset(p_staff uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              account access.staff_users;
              grant_id uuid;
              made uuid;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator asks for a reset' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_staff = actor THEN
                RAISE EXCEPTION 'an administrator cannot reset their own account' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason)) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'a reset needs a reason of 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.id = p_staff FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such staff account' USING ERRCODE = 'no_data_found';
              END IF;
              IF account.status <> 'active' OR account.password_hash IS NULL THEN
                RAISE EXCEPTION 'the account is disabled or has no password yet' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF EXISTS (SELECT 1 FROM access.factor_resets f WHERE f.staff_user_id = p_staff AND f.decision IS NULL) THEN
                RAISE EXCEPTION 'a reset of this account is waiting already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              grant_id := access.use_step_up('access.factor_reset_request', NULL);

              INSERT INTO access.factor_resets (staff_user_id, reason, requested_by, request_step_up_id)
              VALUES (p_staff, btrim(p_reason), actor, grant_id)
              RETURNING id INTO made;

              PERFORM audit.append('staff', actor, 'administrator', 'access.factor_reset_requested', NULL,
                'access.factor_resets:' || made::text, jsonb_build_object('staff_user_id', p_staff), p_source_ip);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.request_factor_reset(uuid, text, inet) IS 'D12: an administrator asks to reset another staff member who lost their authenticator, after a step-up (ADR-0034; Q229).'",
            'REVOKE EXECUTE ON FUNCTION access.request_factor_reset(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.request_factor_reset(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.decide_factor_reset(p_reset uuid, p_approve boolean, p_reason text,
                                                       p_token_hash text, p_wrapped_dek text, p_contact_enc text, p_token_enc text,
                                                       p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              rst access.factor_resets;
              account access.staff_users;
              grant_id uuid;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator decides a reset' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_approve IS NULL OR (NOT p_approve AND (p_reason IS NULL OR char_length(btrim(p_reason)) NOT BETWEEN 10 AND 2000)) THEN
                RAISE EXCEPTION 'a decision, and a reason of 10 to 2000 characters to reject' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_approve AND (p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL) THEN
                RAISE EXCEPTION 'an approval needs the invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO rst FROM access.factor_resets f WHERE f.id = p_reset AND f.decision IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such pending reset' USING ERRCODE = 'no_data_found';
              END IF;
              IF actor = rst.requested_by OR actor = rst.staff_user_id THEN
                RAISE EXCEPTION 'a second administrator, not the requester and not the person, decides' USING ERRCODE = 'insufficient_privilege';
              END IF;

              grant_id := access.use_step_up('access.factor_reset_approve', NULL);

              IF p_approve THEN
                SELECT * INTO account FROM access.staff_users s WHERE s.id = rst.staff_user_id FOR UPDATE;
                IF account.status <> 'active' THEN
                  RAISE EXCEPTION 'the account is disabled' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;

                UPDATE access.staff_users
                   SET password_hash = NULL, app_authentication_secret_enc = NULL, mfa_confirmed_at = NULL,
                       locked_at = NULL, failed_sign_ins = 0, sessions_valid_after = clock_timestamp()
                 WHERE id = account.id;
                DELETE FROM access.mfa_recovery_codes c WHERE c.staff_user_id = account.id;

                INSERT INTO access.staff_invitations (staff_user_id, factor_reset_id, token_hash, created_at, expires_at,
                                                      wrapped_dek, contact_enc, token_enc)
                VALUES (account.id, rst.id, p_token_hash, made_at, made_at + interval '24 hours',
                        p_wrapped_dek, p_contact_enc, p_token_enc)
                RETURNING id INTO invited;
              END IF;

              UPDATE access.factor_resets
                 SET decision = CASE WHEN p_approve THEN 'approved' ELSE 'rejected' END,
                     decided_by = actor, decided_at = clock_timestamp(), decision_reason = nullif(btrim(p_reason), ''),
                     decide_step_up_id = grant_id
               WHERE id = rst.id;

              PERFORM audit.append('staff', actor, 'administrator',
                CASE WHEN p_approve THEN 'access.factor_reset' ELSE 'access.factor_reset_rejected' END, NULL,
                'access.factor_resets:' || rst.id::text,
                jsonb_build_object('staff_user_id', rst.staff_user_id, 'invitation_id', invited, 'requested_by', rst.requested_by),
                p_source_ip);

              RETURN invited;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.decide_factor_reset(uuid, boolean, text, text, text, text, text, inet) IS 'D12: a second administrator approves (clearing the password, authenticator and recovery codes and making a 24-hour invitation) or rejects a reset, after a step-up (ADR-0034; Q229).'",
            'REVOKE EXECUTE ON FUNCTION access.decide_factor_reset(uuid, boolean, text, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.decide_factor_reset(uuid, boolean, text, text, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE OR REPLACE FUNCTION access.staff_invitation_states()
            RETURNS TABLE (account_request_id uuid, state text, expires_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator reads the invitations' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
              SELECT DISTINCT ON (i.account_request_id) i.account_request_id,
                     CASE
                       WHEN i.used_at IS NOT NULL THEN 'used'
                       WHEN i.given_up_at IS NOT NULL THEN 'given_up'
                       WHEN i.expires_at <= clock_timestamp() THEN 'expired'
                       WHEN i.sent_at IS NOT NULL THEN 'sent'
                       ELSE 'waiting'
                     END,
                     i.expires_at
                FROM access.staff_invitations i
               WHERE i.account_request_id IS NOT NULL
               ORDER BY i.account_request_id, i.created_at DESC, i.id DESC;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION access.resend_invitation(p_request uuid, p_token_hash text, p_wrapped_dek text, p_contact_enc text,
                                                     p_token_enc text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              req access.account_requests;
              account access.staff_users;
              newest access.staff_invitations;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator resends an invitation' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_request IS NULL OR p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL THEN
                RAISE EXCEPTION 'a resend needs the request and the new invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.account_requests r WHERE r.id = p_request AND r.decision = 'approved' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such approved account request' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.id = req.staff_user_id FOR UPDATE;
              IF account.status <> 'active' OR account.password_hash IS NOT NULL THEN
                RAISE EXCEPTION 'the account is disabled or has its password already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT * INTO newest FROM access.staff_invitations i
               WHERE i.staff_user_id = account.id
               ORDER BY i.created_at DESC, i.id DESC
               LIMIT 1
               FOR UPDATE;
              IF FOUND AND newest.used_at IS NULL AND newest.given_up_at IS NULL AND newest.expires_at > made_at THEN
                RAISE EXCEPTION 'the invitation can still be used' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM access.use_step_up('access.invitation_resend', NULL);

              INSERT INTO access.staff_invitations (staff_user_id, account_request_id, token_hash, created_at, expires_at,
                                                    wrapped_dek, contact_enc, token_enc)
              VALUES (account.id, req.id, p_token_hash, made_at, made_at + interval '24 hours',
                      p_wrapped_dek, p_contact_enc, p_token_enc)
              RETURNING id INTO invited;

              PERFORM audit.append('staff', actor, 'administrator', 'access.invitation_resent', NULL,
                'access.staff_invitations:' || invited::text,
                jsonb_build_object('account_request_id', req.id, 'staff_user_id', account.id, 'replaces', newest.id),
                p_source_ip);

              RETURN invited;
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
              UNION ALL
              SELECT 'invitations_not_delivered', max(n.given_up_at), NULL, NULL, NULL, count(*)::integer, NULL
              FROM (SELECT DISTINCT ON (i.staff_user_id) i.staff_user_id, i.given_up_at
                    FROM access.staff_invitations i
                    WHERE i.created_at <= p_at
                    ORDER BY i.staff_user_id, i.created_at DESC, i.id DESC) n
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
            <<<'SQL'
            CREATE OR REPLACE FUNCTION access.resend_invitation(p_request uuid, p_token_hash text, p_wrapped_dek text, p_contact_enc text,
                                                     p_token_enc text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              req access.account_requests;
              account access.staff_users;
              newest access.staff_invitations;
              invited uuid;
              made_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator resends an invitation' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_request IS NULL OR p_token_hash IS NULL OR p_wrapped_dek IS NULL OR p_contact_enc IS NULL OR p_token_enc IS NULL THEN
                RAISE EXCEPTION 'a resend needs the request and the new invitation' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.account_requests r WHERE r.id = p_request AND r.decision = 'approved' FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such approved account request' USING ERRCODE = 'no_data_found';
              END IF;

              SELECT * INTO account FROM access.staff_users s WHERE s.id = req.staff_user_id FOR UPDATE;
              IF account.status <> 'active' OR account.password_hash IS NOT NULL THEN
                RAISE EXCEPTION 'the account is disabled or has its password already' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              SELECT * INTO newest FROM access.staff_invitations i
               WHERE i.account_request_id = req.id
               ORDER BY i.created_at DESC, i.id DESC
               LIMIT 1
               FOR UPDATE;
              IF FOUND AND newest.used_at IS NULL AND newest.given_up_at IS NULL AND newest.expires_at > made_at THEN
                RAISE EXCEPTION 'the invitation can still be used' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM access.use_step_up('access.invitation_resend', NULL);

              INSERT INTO access.staff_invitations (staff_user_id, account_request_id, token_hash, created_at, expires_at,
                                                    wrapped_dek, contact_enc, token_enc)
              VALUES (account.id, req.id, p_token_hash, made_at, made_at + interval '24 hours',
                      p_wrapped_dek, p_contact_enc, p_token_enc)
              RETURNING id INTO invited;

              PERFORM audit.append('staff', actor, 'administrator', 'access.invitation_resent', NULL,
                'access.staff_invitations:' || invited::text,
                jsonb_build_object('account_request_id', req.id, 'staff_user_id', account.id, 'replaces', newest.id),
                p_source_ip);

              RETURN invited;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE OR REPLACE FUNCTION access.staff_invitation_states()
            RETURNS TABLE (account_request_id uuid, state text, expires_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator reads the invitations' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
              SELECT DISTINCT ON (i.account_request_id) i.account_request_id,
                     CASE
                       WHEN i.used_at IS NOT NULL THEN 'used'
                       WHEN i.given_up_at IS NOT NULL THEN 'given_up'
                       WHEN i.expires_at <= clock_timestamp() THEN 'expired'
                       WHEN i.sent_at IS NOT NULL THEN 'sent'
                       ELSE 'waiting'
                     END,
                     i.expires_at
                FROM access.staff_invitations i
               ORDER BY i.account_request_id, i.created_at DESC, i.id DESC;
            END
            $$
            SQL,
            'DROP FUNCTION access.decide_factor_reset(uuid, boolean, text, text, text, text, text, inet)',
            'DROP FUNCTION access.request_factor_reset(uuid, text, inet)',
            'DROP INDEX access.staff_invitations_factor_reset_id_idx',
            'ALTER TABLE access.staff_invitations DROP CONSTRAINT staff_invitations_one_reason',
            'DELETE FROM access.staff_invitations WHERE factor_reset_id IS NOT NULL',
            'ALTER TABLE access.staff_invitations ALTER COLUMN account_request_id SET NOT NULL',
            'ALTER TABLE access.staff_invitations DROP COLUMN factor_reset_id',
            'DROP TABLE access.factor_resets',
        ]);
    }
};
