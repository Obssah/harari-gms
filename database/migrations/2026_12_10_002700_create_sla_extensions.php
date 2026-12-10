<?php

use App\Database\OwnerMigration;

/*
| Interim replies and extensions (issue #125; sla-escalation.md §1.3, §3;
| FM-035; data-model.md §3.3). Module M4, Lane 2.
|
| - sla.interim_replies: before any extension, an officer sends the citizen
|   a reason code, a public explanation in the case language and the new
|   expected date (at most extension_max_days later). One open reply per
|   clock at a time.
| - sla.extensions: approved by someone other than the officer who sent
|   the reply. The first by a supervisor; later ones by the office head,
|   with step-up; beyond extension_max_count only by the Grievance Office
|   head (level l3), with step-up. An extension without an interim reply
|   cannot exist (NOT NULL, UNIQUE).
| - An extension moves the clock's due_at. original_due_at and met_original
|   never move, so reports count "met the original deadline" (met_original)
|   and "met the extended deadline" (stopped_at <= due_at) apart
|   (sla-escalation.md §3.4, FM-080).
| - The resolution clock only, in the MVP.
| - The explanation is cleared when the case is tombstoned (#84).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE sla.interim_replies (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                clock_id uuid NOT NULL REFERENCES sla.case_clocks (id),
                reason_code text NOT NULL CHECK (reason_code IN
                  ('waiting_other_office', 'field_visit_needed', 'complex_matter', 'legal_advice_needed', 'high_volume')),
                explanation text CHECK (explanation IS NULL OR char_length(btrim(explanation)) BETWEEN 10 AND 2000),
                explanation_language text CHECK (explanation_language IN ('har', 'om', 'am', 'en')),
                new_due_date date NOT NULL,
                sent_by uuid NOT NULL REFERENCES access.staff_users (id),
                sent_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT interim_replies_explained CHECK ((explanation IS NULL) = (explanation_language IS NULL))
            )
            SQL,
            "COMMENT ON TABLE sla.interim_replies IS 'Sent to the citizen before any extension (sla-escalation.md §3). The explanation is public text; it is cleared when the case is tombstoned.'",
            'CREATE INDEX interim_replies_clock_idx ON sla.interim_replies (clock_id)',

            <<<'SQL'
            CREATE TABLE sla.extensions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                clock_id uuid NOT NULL REFERENCES sla.case_clocks (id),
                interim_reply_id uuid NOT NULL UNIQUE REFERENCES sla.interim_replies (id),
                seq smallint NOT NULL CHECK (seq >= 1),
                days smallint NOT NULL CHECK (days >= 1),
                approved_by uuid NOT NULL REFERENCES access.staff_users (id),
                approver_level text NOT NULL CHECK (approver_level IN ('supervisor', 'office_head', 'l3')),
                step_up_grant_id uuid REFERENCES access.step_up_grants (id),
                approved_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (clock_id, seq),
                CONSTRAINT extensions_level CHECK (
                  (seq = 1 AND approver_level = 'supervisor') OR (seq > 1 AND approver_level IN ('office_head', 'l3'))),
                CONSTRAINT extensions_step_up CHECK (seq = 1 OR step_up_grant_id IS NOT NULL)
            )
            SQL,

            // The policy's limits hold at the database (data-model.md §11 item 12).
            <<<'SQL'
            CREATE FUNCTION sla.check_extension() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              k sla.case_clocks;
              v sla.sla_policy_versions;
              r sla.interim_replies;
            BEGIN
              SELECT * INTO k FROM sla.case_clocks WHERE id = NEW.clock_id;
              SELECT * INTO v FROM sla.sla_policy_versions WHERE id = k.policy_version_id;
              SELECT * INTO r FROM sla.interim_replies WHERE id = NEW.interim_reply_id;

              IF r.clock_id <> NEW.clock_id THEN
                RAISE EXCEPTION 'the interim reply is for another clock' USING ERRCODE = '23514';
              END IF;
              IF k.stopped_at IS NOT NULL THEN
                RAISE EXCEPTION 'a stopped clock is not extended' USING ERRCODE = '55000';
              END IF;
              IF NEW.seq > v.extension_max_count AND NEW.approver_level <> 'l3' THEN
                RAISE EXCEPTION 'after % extensions only the Grievance Office head extends', v.extension_max_count
                  USING ERRCODE = '42501';
              END IF;
              IF NEW.days > v.extension_max_days THEN
                RAISE EXCEPTION 'an extension is at most % days', v.extension_max_days USING ERRCODE = '23514';
              END IF;
              IF NEW.approved_by = r.sent_by THEN
                RAISE EXCEPTION 'the officer who sent the interim reply does not approve it' USING ERRCODE = '42501';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER check_extension BEFORE INSERT ON sla.extensions FOR EACH ROW EXECUTE FUNCTION sla.check_extension()',
            'CREATE TRIGGER extensions_never_change BEFORE UPDATE OR DELETE ON sla.extensions FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',

            // Only the tombstone may clear the explanation; nothing else changes.
            <<<'SQL'
            CREATE FUNCTION sla.guard_interim_reply() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'UPDATE' AND NEW.explanation IS NULL AND NEW.explanation_language IS NULL
                 AND (NEW.id, NEW.case_id, NEW.clock_id, NEW.reason_code, NEW.new_due_date, NEW.sent_by, NEW.sent_at)
                     IS NOT DISTINCT FROM (OLD.id, OLD.case_id, OLD.clock_id, OLD.reason_code, OLD.new_due_date, OLD.sent_by, OLD.sent_at) THEN
                RETURN NEW;
              END IF;
              RAISE EXCEPTION 'interim replies are never changed or deleted' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER guard_interim_reply BEFORE UPDATE OR DELETE ON sla.interim_replies FOR EACH ROW EXECUTE FUNCTION sla.guard_interim_reply()',

            <<<'SQL'
            CREATE FUNCTION sla.case_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE sla.interim_replies SET explanation = NULL, explanation_language = NULL
                WHERE case_id = NEW.id AND explanation IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER sla_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION sla.case_tombstoned()
            SQL,

            // The signed-in staff member's case, if they may see it.
            <<<'SQL'
            CREATE FUNCTION sla.visible_case(p_case uuid) RETURNS cases.cases
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case;
              IF NOT FOUND OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              RETURN c;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.visible_case(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION sla.send_interim_reply(
                p_case uuid, p_reason_code text, p_explanation text, p_language text, p_new_due_date date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['case_officer', 'supervisor', 'independent_queue_handler']);
              c cases.cases;
              k sla.case_clocks;
              v sla.sla_policy_versions;
              due date;
              reply uuid;
            BEGIN
              IF actor IS NULL OR actor_role IS NULL THEN
                RAISE EXCEPTION 'only a case officer or supervisor sends an interim reply' USING ERRCODE = '42501';
              END IF;
              c := sla.visible_case(p_case);
              IF actor_role = 'independent_queue_handler' AND c.sensitivity <> 'senior_official' THEN
                RAISE EXCEPTION 'the independent queue handles senior-official cases only' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO k FROM sla.case_clocks
                WHERE case_id = p_case AND kind = 'resolution' AND stopped_at IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'the case has no running resolution clock' USING ERRCODE = '55000';
              END IF;
              IF EXISTS (SELECT 1 FROM sla.interim_replies r WHERE r.clock_id = k.id
                         AND NOT EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id)) THEN
                RAISE EXCEPTION 'an interim reply is already waiting for approval' USING ERRCODE = '55000';
              END IF;

              SELECT * INTO v FROM sla.sla_policy_versions WHERE id = k.policy_version_id;
              due := sla.local_day(k.due_at);
              IF p_new_due_date IS NULL OR p_new_due_date <= due OR p_new_due_date > due + v.extension_max_days THEN
                RAISE EXCEPTION 'the new date is 1 to % days after %', v.extension_max_days, due USING ERRCODE = '22023';
              END IF;

              INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, explanation, explanation_language, new_due_date, sent_by)
              VALUES (p_case, k.id, p_reason_code, btrim(p_explanation), p_language, p_new_due_date, actor)
              RETURNING id INTO reply;

              PERFORM audit.append('staff', actor, actor_role, 'sla.interim_reply_sent', p_case,
                'sla.interim_replies:' || reply::text,
                jsonb_build_object('reason_code', p_reason_code, 'new_due_date', p_new_due_date, 'language', p_language),
                p_source_ip);

              RETURN reply;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.send_interim_reply(uuid, text, text, text, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.send_interim_reply(uuid, text, text, text, date, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION sla.approve_extension(p_reply uuid, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              r sla.interim_replies;
              k sla.case_clocks;
              v sla.sla_policy_versions;
              next_seq smallint;
              level text;
              actor_role text;
              grant_id uuid;
              add_days integer;
              ext uuid;
            BEGIN
              IF actor IS NULL THEN
                RAISE EXCEPTION 'approving needs a signed-in staff member' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO r FROM sla.interim_replies WHERE id = p_reply;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such interim reply' USING ERRCODE = 'P0002';
              END IF;
              PERFORM sla.visible_case(r.case_id);

              SELECT * INTO k FROM sla.case_clocks WHERE id = r.clock_id FOR UPDATE;
              IF k.stopped_at IS NOT NULL OR EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id) THEN
                RAISE EXCEPTION 'this interim reply can no longer be approved' USING ERRCODE = '55000';
              END IF;
              SELECT * INTO v FROM sla.sla_policy_versions WHERE id = k.policy_version_id;
              next_seq := coalesce((SELECT max(seq) FROM sla.extensions WHERE clock_id = k.id), 0) + 1;

              -- Who approves (sla-escalation.md §1.3, §3.2).
              IF next_seq = 1 THEN
                actor_role := sla.staff_acts_as(ARRAY['supervisor']);
                level := 'supervisor';
              ELSIF next_seq <= v.extension_max_count THEN
                actor_role := sla.staff_acts_as(ARRAY['office_head', 'grievance_office_head']);
                level := CASE actor_role WHEN 'office_head' THEN 'office_head' ELSE 'l3' END;
              ELSE
                actor_role := sla.staff_acts_as(ARRAY['grievance_office_head']);
                level := 'l3';
              END IF;
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'extension % needs another approver', next_seq USING ERRCODE = '42501';
              END IF;
              IF actor = r.sent_by THEN
                RAISE EXCEPTION 'the officer who sent the interim reply does not approve it' USING ERRCODE = '42501';
              END IF;
              IF next_seq > 1 THEN
                grant_id := access.use_step_up('sla.extension_approve', r.case_id);
              END IF;

              add_days := r.new_due_date - sla.local_day(k.due_at);
              IF add_days < 1 THEN
                RAISE EXCEPTION 'the deadline is already % or later', r.new_due_date USING ERRCODE = '55000';
              END IF;

              INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level, step_up_grant_id)
              VALUES (k.id, r.id, next_seq, add_days, actor, level, grant_id)
              RETURNING id INTO ext;

              UPDATE sla.case_clocks
                SET extension_days = extension_days + add_days,
                    due_at = greatest(due_at, sla.end_of_day(r.new_due_date))
                WHERE id = k.id;

              PERFORM audit.append('staff', actor, actor_role, 'sla.extension_approved', r.case_id,
                'sla.extensions:' || ext::text,
                jsonb_strip_nulls(jsonb_build_object('seq', next_seq, 'days', add_days, 'level', level,
                  'new_due_date', r.new_due_date, 'step_up_grant_id', grant_id::text)),
                p_source_ip);

              RETURN ext;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.approve_extension(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.approve_extension(uuid, inet) TO gms_staff',

            'ALTER TABLE sla.interim_replies ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.extensions ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON sla.interim_replies FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'CREATE POLICY case_visible ON sla.extensions FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM sla.case_clocks k WHERE k.id = clock_id))',
            'CREATE POLICY worker_reads ON sla.interim_replies FOR SELECT TO gms_worker USING (true)',
            'CREATE POLICY worker_reads ON sla.extensions FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON sla.interim_replies, sla.extensions TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.approve_extension(uuid, inet)',
            'DROP FUNCTION sla.send_interim_reply(uuid, text, text, text, date, inet)',
            'DROP FUNCTION sla.visible_case(uuid)',
            'DROP TRIGGER sla_tombstone ON cases.cases',
            'DROP FUNCTION sla.case_tombstoned()',
            'DROP TABLE sla.extensions',
            'DROP TABLE sla.interim_replies',
            'DROP FUNCTION sla.guard_interim_reply()',
            'DROP FUNCTION sla.check_extension()',
        ]);
    }
};
