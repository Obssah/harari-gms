<?php

use App\Database\OwnerMigration;

/*
| Retaliation check-ins after closure (issue #327; screen-index.md A24;
| domain-model.md §1.2; sla-escalation.md; LEG-45; Q124). Module M5, Lane 1.
|
| - cases.retaliation_checkins: for a closed case whose filer chose them,
|   one check-in 30, 90 and 180 days after the Addis Ababa date it closed.
|   Each is asked once (the worker's notice), answered once ("no" or
|   "yes"), and never changed or deleted after that.
| - citizen.choose_retaliation_checkins(case, proof): within 30 days of
|   closure, once, for any closure but a merge (the primary goes on).
| - citizen.retaliation_checkins(case, proof): the check-ins, with which
|   are open (due and not answered) and the follow-up case of a "yes".
| - citizen.answer_retaliation_checkin(case, proof, days, answer, text,
|   language): a due check-in. A "yes" says what happened (10 to 20000
|   characters) and opens a follow-up case: registered, urgent, of
|   senior-official sensitivity, so only the independent queue sees it
|   (cases.staff_can_see), on the original's category, with the original's
|   filer, receipts, exclusions and notice choices. A confidential filer's
|   sealed name stays with the original case (Q124).
| - cases.retaliation_origin(case): for staff who see a follow-up case,
|   the case it follows. The original office never sees the follow-up.
| - cases.ask_retaliation_checkins(), for gms_worker, daily: a notice
|   (event "retaliation_checkin") for each check-in that has come due.
| - Audit: retaliation_checkin.chosen, .asked and .answered carry no case
|   id, so the original case's timeline never shows them;
|   case.retaliation_reported on the follow-up case.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.retaliation_checkins (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                after_days integer NOT NULL CHECK (after_days IN (30, 90, 180)),
                due_on date NOT NULL,
                chosen_at timestamptz NOT NULL,
                asked_at timestamptz,
                answered_at timestamptz,
                answer text CHECK (answer IN ('no', 'yes')),
                follow_up_case_id uuid UNIQUE REFERENCES cases.cases (id),
                UNIQUE (case_id, after_days),
                CONSTRAINT retaliation_checkins_answered CHECK ((answer IS NULL) = (answered_at IS NULL)),
                CONSTRAINT retaliation_checkins_follow_up CHECK ((follow_up_case_id IS NOT NULL) = (answer IS NOT DISTINCT FROM 'yes'))
            )
            SQL,
            "COMMENT ON TABLE cases.retaliation_checkins IS 'A24: check-ins a filer chose after closure, 30, 90 and 180 days on; a yes opens a follow-up case for the independent queue (LEG-45; Q124).'",
            'ALTER TABLE cases.retaliation_checkins ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.retaliation_checkins FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION cases.guard_retaliation_checkin() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'a check-in is never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.after_days, NEW.due_on, NEW.chosen_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.after_days, OLD.due_on, OLD.chosen_at)
                 OR (OLD.asked_at IS NOT NULL AND NEW.asked_at IS DISTINCT FROM OLD.asked_at)
                 OR (OLD.answered_at IS NOT NULL AND (NEW.answered_at, NEW.answer, NEW.follow_up_case_id)
                       IS DISTINCT FROM (OLD.answered_at, OLD.answer, OLD.follow_up_case_id)) THEN
                RAISE EXCEPTION 'a check-in is asked once and answered once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.guard_retaliation_checkin() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER guard_retaliation_checkin BEFORE UPDATE OR DELETE ON cases.retaliation_checkins
            FOR EACH ROW EXECUTE FUNCTION cases.guard_retaliation_checkin()
            SQL,

            <<<'SQL'
            CREATE FUNCTION citizen.choose_retaliation_checkins(p_case_id uuid, p_proof text)
            RETURNS date[]
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              moment timestamptz := clock_timestamp();
              closed_on date;
              first_id uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state <> 'closed' OR c.closure_reason = 'merged' THEN
                RAISE EXCEPTION 'check-ins follow a closed case' USING ERRCODE = '55000';
              END IF;
              closed_on := sla.local_day(c.closed_at);
              IF sla.local_day(moment) > closed_on + 30 THEN
                RAISE EXCEPTION 'check-ins are chosen within 30 days of closure' USING ERRCODE = '55000';
              END IF;
              IF EXISTS (SELECT 1 FROM cases.retaliation_checkins r WHERE r.case_id = c.id) THEN
                RAISE EXCEPTION 'check-ins are chosen once' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at)
              SELECT c.id, d, closed_on + d, moment FROM unnest(ARRAY[30, 90, 180]) AS d;
              SELECT r.id INTO first_id FROM cases.retaliation_checkins r WHERE r.case_id = c.id AND r.after_days = 30;

              PERFORM audit.append('citizen', NULL, NULL, 'retaliation_checkin.chosen', NULL,
                'cases.retaliation_checkins:' || first_id::text, jsonb_build_object('after_days', jsonb_build_array(30, 90, 180)), NULL);

              RETURN ARRAY[closed_on + 30, closed_on + 90, closed_on + 180];
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.choose_retaliation_checkins(uuid, text) IS 'A24: the filer of a closed case chooses check-ins 30, 90 and 180 days on, within 30 days of closure (Q124).'",
            'REVOKE EXECUTE ON FUNCTION citizen.choose_retaliation_checkins(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.choose_retaliation_checkins(uuid, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.retaliation_checkins(p_case_id uuid, p_proof text)
            RETURNS TABLE (after_days integer, due_on date, is_open boolean, answered_at timestamptz, answer text, follow_up_case_id uuid, follow_up_reference text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              RETURN QUERY
                SELECT r.after_days, r.due_on, r.answered_at IS NULL AND r.due_on <= sla.local_day(clock_timestamp()),
                       r.answered_at, r.answer, f.id, f.reference
                FROM cases.retaliation_checkins r
                LEFT JOIN cases.cases f ON f.id = r.follow_up_case_id
                WHERE r.case_id = p_case_id
                ORDER BY r.after_days;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.retaliation_checkins(uuid, text) IS 'A24: a closed case''s check-ins, which are open, and the follow-up case of a yes (Q124).'",
            'REVOKE EXECUTE ON FUNCTION citizen.retaliation_checkins(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.retaliation_checkins(uuid, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.answer_retaliation_checkin(
                p_case_id uuid, p_proof text, p_after_days integer, p_answer text, p_description text, p_language text)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              r cases.retaliation_checkins;
              moment timestamptz := clock_timestamp();
              description text := btrim(p_description, E' \t\r\n');
              follow_up uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              IF p_after_days IS NULL OR p_after_days NOT IN (30, 90, 180) OR p_answer IS NULL OR p_answer NOT IN ('no', 'yes') THEN
                RAISE EXCEPTION 'a check-in is 30, 90 or 180 days on, and answered no or yes' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_answer = 'no' AND p_description IS NOT NULL THEN
                RAISE EXCEPTION 'a no says nothing more' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_answer = 'yes' AND (description IS NULL OR char_length(description) NOT BETWEEN 10 AND 20000
                   OR p_language IS NULL OR p_language NOT IN ('har', 'om', 'am', 'en', 'und')) THEN
                RAISE EXCEPTION 'a yes says what happened in 10 to 20000 characters, in a known language' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO r FROM cases.retaliation_checkins q
              WHERE q.case_id = p_case_id AND q.after_days = p_after_days FOR UPDATE;
              IF r.id IS NULL OR r.answered_at IS NOT NULL OR r.due_on > sla.local_day(moment) THEN
                RAISE EXCEPTION 'this check-in is not open' USING ERRCODE = '55000';
              END IF;

              IF p_answer = 'yes' THEN
                SELECT * INTO c FROM cases.cases WHERE id = p_case_id;

                INSERT INTO cases.cases (
                  reference, notice_tag, channel, filed_by, identity_mode, filer_ref, locale, category_id,
                  description, description_language, is_urgent, sensitivity, created_at, updated_at)
                VALUES (
                  cases.next_reference(moment), cases.new_notice_tag(), 'web', c.filed_by, c.identity_mode, c.filer_ref,
                  c.locale, c.category_id, description, p_language, true, 'senior_official', moment, moment)
                RETURNING id INTO follow_up;

                INSERT INTO cases.case_exclusions (case_id, staff_id, source)
                SELECT follow_up, x.staff_id, x.source FROM cases.case_exclusions x WHERE x.case_id = c.id;
                INSERT INTO identity.receipt_cases (receipt_id, case_id)
                SELECT rc.receipt_id, follow_up FROM identity.receipt_cases rc WHERE rc.case_id = c.id;
                INSERT INTO messaging.notice_preferences (case_id, channels, discreet)
                SELECT follow_up, n.channels, n.discreet FROM messaging.notice_preferences n WHERE n.case_id = c.id;

                PERFORM audit.append('citizen', NULL, NULL, 'case.retaliation_reported', follow_up, 'cases.cases:' || follow_up::text,
                  jsonb_build_object('from', c.id::text, 'after_days', p_after_days), NULL);
              END IF;

              UPDATE cases.retaliation_checkins SET answered_at = moment, answer = p_answer, follow_up_case_id = follow_up
              WHERE id = r.id;
              PERFORM audit.append('citizen', NULL, NULL, 'retaliation_checkin.answered', NULL,
                'cases.retaliation_checkins:' || r.id::text, jsonb_build_object('after_days', p_after_days, 'answer', p_answer), NULL);

              RETURN follow_up;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.answer_retaliation_checkin(uuid, text, integer, text, text, text) IS 'A24: the filer answers a due check-in; a yes opens a follow-up case for the independent queue (LEG-45; Q124).'",
            'REVOKE EXECUTE ON FUNCTION citizen.answer_retaliation_checkin(uuid, text, integer, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.answer_retaliation_checkin(uuid, text, integer, text, text, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION cases.retaliation_origin(p_case_id uuid)
            RETURNS TABLE (case_id uuid, reference text, lead_office_id uuid, closure_reason text, closed_on date, after_days integer, reported_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              PERFORM sla.visible_case(p_case_id);

              RETURN QUERY
                SELECT o.id, o.reference, o.lead_office_id, o.closure_reason, r.due_on - r.after_days, r.after_days, r.answered_at
                FROM cases.retaliation_checkins r
                JOIN cases.cases o ON o.id = r.case_id
                WHERE r.follow_up_case_id = p_case_id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.retaliation_origin(uuid) IS 'A24: for staff who see a retaliation follow-up case, the case it follows (Q124).'",
            'REVOKE EXECUTE ON FUNCTION cases.retaliation_origin(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.retaliation_origin(uuid) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.ask_retaliation_checkins() RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r record;
              moment timestamptz := clock_timestamp();
              asked integer := 0;
            BEGIN
              FOR r IN
                SELECT q.id, q.case_id, q.after_days
                FROM cases.retaliation_checkins q
                JOIN cases.cases c ON c.id = q.case_id
                WHERE q.asked_at IS NULL AND q.answered_at IS NULL AND q.due_on <= sla.local_day(moment)
                  AND c.tombstoned_at IS NULL
                ORDER BY q.due_on, q.id
                FOR UPDATE OF q SKIP LOCKED
              LOOP
                PERFORM messaging.queue_notice(r.case_id, 'retaliation_checkin');
                UPDATE cases.retaliation_checkins SET asked_at = moment WHERE id = r.id;
                PERFORM audit.append('system', NULL, NULL, 'retaliation_checkin.asked', NULL,
                  'cases.retaliation_checkins:' || r.id::text, jsonb_build_object('after_days', r.after_days), NULL);
                asked := asked + 1;
              END LOOP;
              RETURN asked;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.ask_retaliation_checkins() IS 'A24: daily on the worker, a notice for each check-in that has come due (Q124).'",
            'REVOKE EXECUTE ON FUNCTION cases.ask_retaliation_checkins() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.ask_retaliation_checkins() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.ask_retaliation_checkins()',
            'DROP FUNCTION cases.retaliation_origin(uuid)',
            'DROP FUNCTION citizen.answer_retaliation_checkin(uuid, text, integer, text, text, text)',
            'DROP FUNCTION citizen.retaliation_checkins(uuid, text)',
            'DROP FUNCTION citizen.choose_retaliation_checkins(uuid, text)',
            'DROP TABLE cases.retaliation_checkins',
            'DROP FUNCTION cases.guard_retaliation_checkin()',
        ]);
    }
};
