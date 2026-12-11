<?php

use App\Database\OwnerMigration;

/*
| Staff alert choices and one shared feed (issue #200; notifications.md
| §5.3, §6; Q68). Module M5, Lane 2. The first of three slices of the
| external staff alerts (`staff.alert`): choices, then the queue, then the
| sender.
|
| - messaging.staff_notice_items(day): the notification centre's items for
|   the person in app.staff_id, as ListStaffNotices showed them (#172,
|   #182). Each item's case passes cases.staff_can_see inside the function,
|   so the same items can be counted for a person outside their own RLS
|   context (the queue, next slice), and a case they are excluded from is
|   never counted. ListStaffNotices now reads it.
| - access.staff_alert_choices: each person's own choice of channel (SMS
|   or email), cadence (a daily digest or immediate alerts) and language.
|   Email goes to the person's account address; SMS to a mobile number
|   kept here, and only for SMS. No row: no external alert (the centre in
|   the staff site still lists everything).
| - access.set_staff_alerts(channel, cadence, locale, phone, ip) sets or,
|   with a NULL channel, removes the signed-in person's choice. Audited as
|   staff.alerts_changed, without the number. Staff read their own row.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION messaging.staff_notice_items(p_day date)
            RETURNS TABLE (kind text, case_id uuid, reference text, at timestamptz, level smallint)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT n.kind, n.case_id, n.reference, n.at, n.level
              FROM (
                SELECT 'escalation' AS kind, c.id AS case_id, c.reference, e.occurred_at AS at, a.at_level AS level
                FROM sla.escalation_alerts a
                JOIN sla.escalation_events e ON e.id = a.event_id
                JOIN cases.cases c ON c.id = e.case_id
                WHERE a.staff_id = access.current_staff_id() AND cases.staff_can_see(c)
                UNION ALL
                SELECT 'assignment', c.id, c.reference, x.assigned_at, NULL
                FROM cases.assignments x
                JOIN cases.cases c ON c.id = x.case_id
                WHERE x.ended_at IS NULL AND x.officer_id IS NULL AND cases.staff_can_see(c)
                  AND EXISTS (SELECT 1 FROM access.role_assignments r
                    WHERE r.staff_user_id = access.current_staff_id() AND r.role = 'case_officer'
                      AND r.scope_id = x.office_id
                      AND now() <@ tstzrange(r.valid_from, r.valid_to))
                UNION ALL
                SELECT 'information_answered', c.id, c.reference, q.ended_at, NULL
                FROM messaging.information_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.outcome = 'answered' AND cases.staff_can_see(c)
                  AND (q.requested_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments h
                      WHERE h.case_id = c.id AND h.ended_at IS NULL AND h.officer_id = access.current_staff_id()))
                UNION ALL
                SELECT 'hold_review_due', c.id, c.reference, h.review_on::timestamp AT TIME ZONE 'Africa/Addis_Ababa', NULL
                FROM cases.holds h
                JOIN cases.cases c ON c.id = h.case_id
                WHERE h.ended_at IS NULL AND h.review_on <= p_day AND cases.staff_can_see(c)
                  AND (h.placed_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments o
                      WHERE o.case_id = c.id AND o.ended_at IS NULL AND o.officer_id = access.current_staff_id()))
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, p.proposed_at, NULL
                FROM cases.resolution_proposals p
                JOIN cases.cases c ON c.id = p.case_id
                WHERE p.decision IS NULL AND p.proposed_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, r.sent_at, NULL
                FROM sla.interim_replies r
                JOIN sla.case_clocks k ON k.id = r.clock_id
                JOIN cases.cases c ON c.id = r.case_id
                WHERE k.stopped_at IS NULL AND r.sent_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND NOT EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id)
                  AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL
              ) n
              -- Items show for 30 days; a due hold review and a waiting approval for as long as they last.
              WHERE n.kind IN ('hold_review_due', 'approval_waiting') OR n.at >= now() - interval '30 days'
            $$
            SQL,
            "COMMENT ON FUNCTION messaging.staff_notice_items(date) IS 'The staff notification centre''s items for app.staff_id (notifications.md §6; #172, #182, #200). Visibility is checked inside, so callers outside the staff RLS context count the same items.'",
            'REVOKE EXECUTE ON FUNCTION messaging.staff_notice_items(date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.staff_notice_items(date) TO gms_staff',

            <<<'SQL'
            CREATE TABLE access.staff_alert_choices (
                staff_user_id uuid PRIMARY KEY REFERENCES access.staff_users (id),
                channel text NOT NULL CHECK (channel IN ('sms', 'email')),
                cadence text NOT NULL CHECK (cadence IN ('daily', 'immediate')),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                phone text CHECK (phone ~ '^\+251[79][0-9]{8}$'),
                chosen_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT staff_alert_choices_phone_for_sms CHECK ((channel = 'sms') = (phone IS NOT NULL))
            )
            SQL,
            "COMMENT ON TABLE access.staff_alert_choices IS 'How each person gets the content-free staff.alert outside the staff site (notifications.md §6; Q68). Email goes to the account address; the phone is kept only for SMS.'",
            'ALTER TABLE access.staff_alert_choices ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.staff_alert_choices FORCE ROW LEVEL SECURITY',
            'CREATE POLICY own_choice ON access.staff_alert_choices FOR SELECT TO gms_staff USING (staff_user_id = access.current_staff_id())',
            'GRANT SELECT ON access.staff_alert_choices TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.set_staff_alerts(p_channel text, p_cadence text, p_locale text, p_phone text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              me uuid := access.current_staff_id();
            BEGIN
              IF me IS NULL THEN
                RAISE EXCEPTION 'no signed-in staff member' USING ERRCODE = '42501';
              END IF;

              IF p_channel IS NULL THEN
                DELETE FROM access.staff_alert_choices WHERE staff_user_id = me;
                IF FOUND THEN
                  PERFORM audit.append('staff', me, NULL, 'staff.alerts_changed', NULL,
                    'access.staff_users:' || me::text, '{"channel": null}'::jsonb, p_source_ip);
                END IF;
                RETURN;
              END IF;

              IF p_channel NOT IN ('sms', 'email') OR p_cadence IS NULL OR p_cadence NOT IN ('daily', 'immediate')
                 OR p_locale IS NULL OR p_locale NOT IN ('har', 'om', 'am', 'en') THEN
                RAISE EXCEPTION 'choose sms or email, daily or immediate, and har, om, am or en' USING ERRCODE = '22023';
              END IF;
              IF p_channel = 'sms' AND (p_phone IS NULL OR p_phone !~ '^\+251[79][0-9]{8}$') THEN
                RAISE EXCEPTION 'SMS needs an Ethiopian mobile number, as +2519… or +2517…' USING ERRCODE = '22023';
              END IF;

              INSERT INTO access.staff_alert_choices AS s (staff_user_id, channel, cadence, locale, phone)
              VALUES (me, p_channel, p_cadence, p_locale, CASE WHEN p_channel = 'sms' THEN p_phone END)
              ON CONFLICT (staff_user_id) DO UPDATE
                SET channel = EXCLUDED.channel, cadence = EXCLUDED.cadence, locale = EXCLUDED.locale,
                    phone = EXCLUDED.phone, chosen_at = clock_timestamp();

              PERFORM audit.append('staff', me, NULL, 'staff.alerts_changed', NULL, 'access.staff_users:' || me::text,
                jsonb_build_object('channel', p_channel, 'cadence', p_cadence, 'locale', p_locale), p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION access.set_staff_alerts(text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.set_staff_alerts(text, text, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.set_staff_alerts(text, text, text, text, inet)',
            'DROP TABLE access.staff_alert_choices',
            'DROP FUNCTION messaging.staff_notice_items(date)',
        ]);
    }
};
