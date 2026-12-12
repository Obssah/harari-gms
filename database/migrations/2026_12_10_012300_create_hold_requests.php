<?php

use App\Database\OwnerMigration;

/*
| An officer asks for a hold; a supervisor approves or declines it (issue
| #364; staff-console-map.md T9 "PutOnHold → supervisor ApproveHold";
| domain-model.md S6; Q142). Module M3, Lane 1.
|
| - cases.hold_requests: what the officer asks for, with the same details
|   as a hold (reason code, public reason and its language, review date),
|   at most one waiting per case. It is decided once: approved (the hold
|   it placed), declined (with an internal reason), or lapsed when the
|   case left investigation before anyone decided.
| - cases.request_hold: a case officer who sees a case in investigation
|   asks, with the checks of cases.put_on_hold. Audited hold.requested.
| - cases.decide_hold_request: a supervisor or the queue handler, never
|   the person who asked (four eyes). Approving places the hold through
|   cases.put_on_hold, with the requested review date or a new one, so a
|   request decided some days later can still be approved. Declining needs
|   a reason of 10 to 2000 characters, which the citizen never sees.
|   Audited hold.request_approved and hold.request_declined.
| - The public reason reaches the citizen only once approved, as the
|   hold's message. At the tombstone both texts are wiped.
| - messaging.staff_notice_items: a waiting request is an approval
|   waiting, for supervisors (and the queue handler on a senior-official
|   case), never the person who asked. The staff alerts count it as they
|   count every approval waiting.
| - down() puts messaging.staff_notice_items back as 2026_12_10_011500
|   left it.
*/

return new class extends OwnerMigration
{
    private const STANDING_ITEMS = "'hold_review_due', 'approval_waiting', 'translation_waiting'";

    private const TRANSLATIONS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'translation_waiting', NULL::uuid, NULL::text, q.requested_at, NULL
                FROM cases.translation_queue() q
            SQL;

    private const HANDOVERS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'case_handed_over', c.id, c.reference, h.handed_at, NULL
                FROM cases.officer_handovers h
                JOIN cases.assignments x ON x.id = h.to_assignment_id
                JOIN cases.cases c ON c.id = h.case_id
                WHERE x.ended_at IS NULL AND x.officer_id = access.current_staff_id() AND cases.staff_can_see(c)
            SQL;

    private const REPORTS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'report_ready', NULL::uuid, NULL::text, r.built_at, NULL
                FROM analytics.my_reports() r
                WHERE r.status = 'built'
            SQL;

    private const TASKS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'task_assigned', c.id, c.reference, t.created_at, NULL
                FROM cases.tasks t
                JOIN cases.cases c ON c.id = t.case_id
                WHERE t.status = 'open' AND t.assignee_staff_id = access.current_staff_id()
                  AND t.created_by <> access.current_staff_id() AND cases.staff_can_see(c)
                UNION ALL
                SELECT 'task_due', c.id, c.reference, t.due_on::timestamp AT TIME ZONE 'Africa/Addis_Ababa', NULL
                FROM cases.tasks t
                JOIN cases.cases c ON c.id = t.case_id
                WHERE t.status = 'open' AND t.assignee_staff_id = access.current_staff_id()
                  AND t.due_on <= p_day AND cases.staff_can_see(c)
            SQL;

    private const HELPS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'help_waiting', NULL::uuid, NULL::text, q.asked_at, NULL
                FROM cases.help_inbox() q
                WHERE q.status = 'open'
                UNION ALL
                SELECT 'help_replied', c.id, c.reference, h.closed_at, NULL
                FROM cases.help_requests h
                JOIN cases.cases c ON c.id = h.case_id
                WHERE h.status IN ('answered', 'declined') AND cases.staff_can_see(c)
                  AND (h.asked_by = access.current_staff_id()
                    OR EXISTS (SELECT 1 FROM cases.assignments o
                      WHERE o.case_id = c.id AND o.ended_at IS NULL AND o.officer_id = access.current_staff_id()))
            SQL;

    // Waiting hold requests (#364): for a supervisor, or the queue handler on a senior-official case.
    private const HOLD_REQUESTS = "\n".<<<'SQL'
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, q.requested_at, NULL
                FROM cases.hold_requests q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.decision IS NULL AND q.requested_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL
                    OR (c.sensitivity = 'senior_official' AND sla.staff_acts_as(ARRAY['independent_queue_handler']) IS NOT NULL))
            SQL;

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.hold_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                reason_code text NOT NULL CHECK (reason_code IN ('court_case', 'statutory_process')),
                public_reason text CHECK (public_reason IS NULL OR char_length(public_reason) BETWEEN 1 AND 4000),
                language text NOT NULL CHECK (language IN ('har', 'om', 'am', 'en', 'und')),
                review_on date NOT NULL,
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                decision text CHECK (decision IN ('approved', 'declined', 'lapsed')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                decline_reason text CHECK (decline_reason IS NULL OR char_length(decline_reason) BETWEEN 10 AND 2000),
                hold_id uuid UNIQUE REFERENCES cases.holds (id),
                CONSTRAINT hold_requests_decided CHECK ((decision IS NULL) = (decided_at IS NULL)),
                CONSTRAINT hold_requests_decided_by CHECK (coalesce(decision IN ('approved', 'declined'), false) = (decided_by IS NOT NULL)),
                CONSTRAINT hold_requests_decided_after CHECK (decided_at IS NULL OR decided_at >= requested_at),
                CONSTRAINT hold_requests_decline_reason CHECK (decline_reason IS NULL OR decision = 'declined'),
                CONSTRAINT hold_requests_hold CHECK (hold_id IS NULL OR decision = 'approved'),
                CONSTRAINT hold_requests_review_within_30_days CHECK (review_on <= (requested_at AT TIME ZONE 'Africa/Addis_Ababa')::date + 30)
            )
            SQL,
            "COMMENT ON TABLE cases.hold_requests IS 'An officer''s request for a hold (T9), decided once by a supervisor or the queue handler (Q142).'",
            'CREATE INDEX hold_requests_case_idx ON cases.hold_requests (case_id)',
            'CREATE UNIQUE INDEX hold_requests_one_waiting ON cases.hold_requests (case_id) WHERE decision IS NULL',

            // Never deleted. The details never change; the decision is made
            // once, the hold is set once, and the texts may only be wiped.
            <<<'SQL'
            CREATE FUNCTION cases.guard_hold_request() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'hold requests are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.reason_code, NEW.language, NEW.review_on, NEW.requested_by, NEW.requested_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.reason_code, OLD.language, OLD.review_on, OLD.requested_by, OLD.requested_at)
                 OR (NEW.public_reason IS DISTINCT FROM OLD.public_reason AND NEW.public_reason IS NOT NULL)
                 OR (OLD.decision IS NOT NULL
                   AND ((NEW.decision, NEW.decided_by, NEW.decided_at) IS DISTINCT FROM (OLD.decision, OLD.decided_by, OLD.decided_at)
                     OR (NEW.decline_reason IS DISTINCT FROM OLD.decline_reason AND NEW.decline_reason IS NOT NULL)))
                 OR (OLD.hold_id IS NOT NULL AND NEW.hold_id IS DISTINCT FROM OLD.hold_id) THEN
                RAISE EXCEPTION 'a hold request is decided once and never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_hold_request BEFORE UPDATE OR DELETE ON cases.hold_requests FOR EACH ROW EXECUTE FUNCTION cases.guard_hold_request()',

            // A request nobody decided lapses when the case leaves investigation.
            <<<'SQL'
            CREATE FUNCTION cases.lapse_hold_requests() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.hold_requests q
              SET decision = 'lapsed', decided_at = clock_timestamp()
              WHERE q.case_id = NEW.id AND q.decision IS NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.lapse_hold_requests() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER cases_hold_requests_lapse AFTER UPDATE OF state ON cases.cases FOR EACH ROW
            WHEN (OLD.state = 'investigation' AND NEW.state <> 'investigation')
            EXECUTE FUNCTION cases.lapse_hold_requests()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.hold_requests_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.hold_requests
              SET public_reason = NULL, decline_reason = NULL
              WHERE case_id = NEW.id AND (public_reason IS NOT NULL OR decline_reason IS NOT NULL);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.hold_requests_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER hold_requests_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.hold_requests_tombstoned()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.request_hold(
                p_case_id uuid, p_reason_code text, p_public_reason text, p_language text, p_review_on date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['case_officer']);
              today date := sla.local_day(clock_timestamp());
              request uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a case officer asks for a hold' USING ERRCODE = '42501';
              END IF;
              IF c.state <> 'investigation' THEN
                RAISE EXCEPTION 'a hold is asked for a case in investigation' USING ERRCODE = '55000';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.hold_requests q WHERE q.case_id = c.id AND q.decision IS NULL) THEN
                RAISE EXCEPTION 'a hold request is already waiting on this case' USING ERRCODE = '55000';
              END IF;
              IF p_reason_code IS NULL OR p_reason_code NOT IN ('court_case', 'statutory_process') THEN
                RAISE EXCEPTION 'a hold is for a court case or a statutory process' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_public_reason IS NULL OR char_length(btrim(p_public_reason, E' \t\r\n')) NOT BETWEEN 1 AND 4000 THEN
                RAISE EXCEPTION 'a hold needs its public reason, at most 4000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_language IS NULL OR p_language NOT IN ('har', 'om', 'am', 'en', 'und') THEN
                RAISE EXCEPTION 'the public reason needs its language' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_review_on IS NULL OR p_review_on <= today OR p_review_on > today + 30 THEN
                RAISE EXCEPTION 'the review date is after today and at most 30 days ahead' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO cases.hold_requests (case_id, reason_code, public_reason, language, review_on, requested_by)
              VALUES (c.id, p_reason_code, btrim(p_public_reason, E' \t\r\n'), p_language, p_review_on, actor)
              RETURNING id INTO request;

              PERFORM audit.append('staff', actor, actor_role, 'hold.requested', c.id, 'cases.hold_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code, 'review_on', p_review_on), p_source_ip);
              RETURN request;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.request_hold(uuid, text, text, text, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.request_hold(uuid, text, text, text, date, inet) TO gms_staff',

            // Returns the hold placed, or NULL when declined.
            <<<'SQL'
            CREATE FUNCTION cases.decide_hold_request(
                p_request_id uuid, p_approve boolean, p_review_on date, p_decline_reason text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']);
              q cases.hold_requests;
              c cases.cases;
              reason text := btrim(p_decline_reason, E' \t\r\n');
              hold uuid;
            BEGIN
              SELECT * INTO q FROM cases.hold_requests r WHERE r.id = p_request_id;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such hold request' USING ERRCODE = 'no_data_found';
              END IF;
              c := sla.visible_case(q.case_id);
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor or the queue handler decides a hold request' USING ERRCODE = '42501';
              END IF;
              IF q.requested_by = actor THEN
                RAISE EXCEPTION 'a hold request is decided by someone other than the person who asked' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO q FROM cases.hold_requests r WHERE r.id = p_request_id FOR UPDATE;
              IF q.decision IS NOT NULL THEN
                RAISE EXCEPTION 'this hold request is already decided' USING ERRCODE = '55000';
              END IF;
              IF p_approve IS NULL THEN
                RAISE EXCEPTION 'approve or decline' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF NOT p_approve THEN
                IF reason IS NULL OR char_length(reason) NOT BETWEEN 10 AND 2000 THEN
                  RAISE EXCEPTION 'a declined request needs its reason, 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                UPDATE cases.hold_requests
                SET decision = 'declined', decided_by = actor, decided_at = clock_timestamp(), decline_reason = reason
                WHERE id = q.id;
                PERFORM audit.append('staff', actor, actor_role, 'hold.request_declined', c.id, 'cases.hold_requests:' || q.id::text,
                  '{}'::jsonb, p_source_ip);
                RETURN NULL;
              END IF;

              -- Decided first, so the case leaving investigation does not lapse it.
              UPDATE cases.hold_requests SET decision = 'approved', decided_by = actor, decided_at = clock_timestamp() WHERE id = q.id;
              hold := cases.put_on_hold(c.id, q.reason_code, q.public_reason, q.language, coalesce(p_review_on, q.review_on), p_source_ip);
              UPDATE cases.hold_requests SET hold_id = hold WHERE id = q.id;
              PERFORM audit.append('staff', actor, actor_role, 'hold.request_approved', c.id, 'cases.hold_requests:' || q.id::text,
                jsonb_build_object('hold', hold, 'review_on', coalesce(p_review_on, q.review_on)), p_source_ip);
              RETURN hold;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.decide_hold_request(uuid, boolean, date, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.decide_hold_request(uuid, boolean, date, text, inet) TO gms_staff',

            'ALTER TABLE cases.hold_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.hold_requests FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.hold_requests FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = hold_requests.case_id))',
            'GRANT SELECT ON cases.hold_requests TO gms_staff',

            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS.self::HELPS.self::HOLD_REQUESTS, self::STANDING_ITEMS.", 'task_due', 'help_waiting'"),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::noticeItems(self::TRANSLATIONS.self::HANDOVERS.self::REPORTS.self::TASKS.self::HELPS, self::STANDING_ITEMS.", 'task_due', 'help_waiting'"),
            'DROP FUNCTION cases.decide_hold_request(uuid, boolean, date, text, inet)',
            'DROP FUNCTION cases.request_hold(uuid, text, text, text, date, inet)',
            'DROP TRIGGER hold_requests_tombstone ON cases.cases',
            'DROP FUNCTION cases.hold_requests_tombstoned()',
            'DROP TRIGGER cases_hold_requests_lapse ON cases.cases',
            'DROP FUNCTION cases.lapse_hold_requests()',
            'DROP TABLE cases.hold_requests',
            'DROP FUNCTION cases.guard_hold_request()',
        ]);
    }

    /** messaging.staff_notice_items as in 2026_12_10_011500, with $extra after its last branch and $standing the kinds kept while they last. */
    private static function noticeItems(string $extra, string $standing): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION messaging.staff_notice_items(p_day date)
            RETURNS TABLE (kind text, case_id uuid, reference text, at timestamptz, level smallint)
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$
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
                UNION ALL
                SELECT 'approval_waiting', c.id, c.reference, u.created_at, NULL
                FROM identity.unseal_requests u
                JOIN cases.cases c ON c.id = u.case_id
                WHERE u.status = 'pending' AND u.requested_by <> access.current_staff_id() AND cases.staff_can_see(c)
                  AND NOT EXISTS (SELECT 1 FROM identity.unseal_approvals d
                    WHERE d.request_id = u.id AND d.approver_staff_id = access.current_staff_id())
                  AND EXISTS (SELECT 1 FROM unnest(ARRAY['supervisor', 'dpo']) AS r (role)
                    WHERE sla.staff_acts_as(ARRAY[r.role]) IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM identity.unseal_approvals d
                        WHERE d.request_id = u.id AND d.role = r.role)){$extra}
              ) n
              -- Items show for 30 days; a due hold review and a waiting approval for as long as they last.
              WHERE n.kind IN ({$standing}) OR n.at >= now() - interval '30 days'
            \$\$
            SQL;
    }
};
