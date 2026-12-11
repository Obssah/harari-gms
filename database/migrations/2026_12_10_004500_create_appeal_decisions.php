<?php

use App\Database\OwnerMigration;

/*
| Recording the appeal decision and its reasons (issue #176; Q60;
| domain-model.md T17, T18; data-model.md §3.1 cases.appeals). Module M3,
| Lane 2.
|
| - cases.appeals gets decision_language, the language of the written
|   reasons, and the rules that keep a decision whole: decided together
|   with its time, by the officer who claimed it, and never changed
|   afterwards. The tombstone may still clear the reasons
|   (2026_12_10_001900).
| - cases.decide_appeal: the appellate officer who claimed the appeal
|   (#174) upholds it (T17: reason code and new lead office) or dismisses
|   it (T18). Written reasons are required for a dismissal and optional
|   for an upheld appeal (Q60). The decision is recorded on the appeal
|   in the same transaction as the transition, and audited
|   (appeal.decided, without the reasons' text).
| - cases.staff_transition refuses uphold_appeal and dismiss_appeal and
|   points to cases.decide_appeal, as it does for T7 and T9.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "ALTER TABLE cases.appeals ADD COLUMN decision_language text CHECK (decision_language IN ('har', 'om', 'am', 'en'))",
            'ALTER TABLE cases.appeals ADD CONSTRAINT appeals_reasons_have_language CHECK (decision_reasons IS NULL OR decision_language IS NOT NULL)',
            'ALTER TABLE cases.appeals ADD CONSTRAINT appeals_reasons_length CHECK (char_length(decision_reasons) BETWEEN 1 AND 5000)',
            'ALTER TABLE cases.appeals ADD CONSTRAINT appeals_decided_whole CHECK ((decision IS NULL) = (decided_at IS NULL))',
            'ALTER TABLE cases.appeals ADD CONSTRAINT appeals_decided_by_officer CHECK (decision IS NULL OR appellate_officer_id IS NOT NULL)',
            'ALTER TABLE cases.appeals ADD CONSTRAINT appeals_reasons_after_decision CHECK (decision IS NOT NULL OR (decision_reasons IS NULL AND decision_language IS NULL))',

            <<<'SQL'
            CREATE FUNCTION cases.appeal_decision_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              -- Only the tombstone touches a decided appeal: it clears the free text.
              IF OLD.decided_at IS NOT NULL AND (
                   NEW.decision IS DISTINCT FROM OLD.decision
                OR NEW.decided_at IS DISTINCT FROM OLD.decided_at
                OR NEW.appellate_officer_id IS DISTINCT FROM OLD.appellate_officer_id
                OR NEW.decision_language IS DISTINCT FROM OLD.decision_language
                OR (NEW.decision_reasons IS NOT NULL AND NEW.decision_reasons IS DISTINCT FROM OLD.decision_reasons)) THEN
                RAISE EXCEPTION 'an appeal decision is never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.appeal_decision_guard() FROM PUBLIC',
            'CREATE TRIGGER appeal_decision_guard BEFORE UPDATE ON cases.appeals FOR EACH ROW EXECUTE FUNCTION cases.appeal_decision_guard()',

            <<<'SQL'
            CREATE FUNCTION cases.decide_appeal(
                p_case_id uuid, p_decision text, p_reason_code text, p_reasons text, p_language text, p_office_id uuid, p_source_ip inet)
            RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              a cases.appeals;
              reasons text := nullif(btrim(p_reasons, E' \t\r\n'), '');
              code text;
            BEGIN
              SELECT * INTO a FROM cases.appeals WHERE case_id = c.id FOR UPDATE;
              IF c.state <> 'appeal' THEN
                RAISE EXCEPTION 'only an appeal under review is decided' USING ERRCODE = '55000';
              END IF;
              IF a.appellate_officer_id IS DISTINCT FROM actor THEN
                RAISE EXCEPTION 'only the appellate officer who claimed the appeal decides it' USING ERRCODE = '42501';
              END IF;
              IF p_decision IS NULL OR p_decision NOT IN ('upheld', 'dismissed') THEN
                RAISE EXCEPTION 'an appeal is upheld or dismissed' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_decision = 'dismissed' AND reasons IS NULL THEN
                RAISE EXCEPTION 'a dismissal needs its written reasons' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF reasons IS NOT NULL AND (p_language IS NULL OR p_language NOT IN ('har', 'om', 'am', 'en')) THEN
                RAISE EXCEPTION 'the written reasons need their language' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF char_length(reasons) > 5000 THEN
                RAISE EXCEPTION 'the written reasons are at most 5000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              code := cases.apply_transition(c.id, CASE p_decision WHEN 'upheld' THEN 'uphold_appeal' ELSE 'dismiss_appeal' END,
                'staff', actor, 'appellate_officer', p_reason_code,
                CASE p_decision WHEN 'dismissed' THEN 'appeal_dismissed' END, p_office_id, NULL, p_source_ip);

              UPDATE cases.appeals
              SET decision = p_decision, decision_reasons = reasons,
                  decision_language = CASE WHEN reasons IS NOT NULL THEN p_language END, decided_at = clock_timestamp()
              WHERE id = a.id;
              PERFORM audit.append('staff', actor, 'appellate_officer', 'appeal.decided', c.id, 'cases.appeals:' || a.id::text,
                jsonb_build_object('decision', p_decision, 'reason_code', p_reason_code, 'written_reasons', reasons IS NOT NULL),
                p_source_ip);
              RETURN code;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.decide_appeal(uuid, text, text, text, text, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.decide_appeal(uuid, text, text, text, text, uuid, inet) TO gms_staff',

            // T17 and T18 only through cases.decide_appeal; everything else is as in 004400.
            self::staffTransition(<<<'SQL'
              IF p_action IN ('uphold_appeal', 'dismiss_appeal') THEN
                RAISE EXCEPTION 'an appeal decision needs its written reasons: use cases.decide_appeal' USING ERRCODE = 'invalid_parameter_value';
              END IF;

            SQL),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::staffTransition(<<<'SQL'
              IF p_action IN ('uphold_appeal', 'dismiss_appeal') THEN
                PERFORM sla.visible_case(p_case_id);
                IF NOT EXISTS (SELECT 1 FROM cases.appeals a
                               WHERE a.case_id = p_case_id AND a.appellate_officer_id = access.current_staff_id()) THEN
                  RAISE EXCEPTION 'only the appellate officer who claimed the appeal decides it' USING ERRCODE = '42501';
                END IF;
              END IF;

            SQL),
            'DROP FUNCTION cases.decide_appeal(uuid, text, text, text, text, uuid, inet)',
            'DROP TRIGGER appeal_decision_guard ON cases.appeals',
            'DROP FUNCTION cases.appeal_decision_guard()',
            'ALTER TABLE cases.appeals DROP CONSTRAINT appeals_reasons_after_decision',
            'ALTER TABLE cases.appeals DROP CONSTRAINT appeals_decided_by_officer',
            'ALTER TABLE cases.appeals DROP CONSTRAINT appeals_decided_whole',
            'ALTER TABLE cases.appeals DROP CONSTRAINT appeals_reasons_length',
            'ALTER TABLE cases.appeals DROP CONSTRAINT appeals_reasons_have_language',
            'ALTER TABLE cases.appeals DROP COLUMN decision_language',
        ]);
    }

    /** cases.staff_transition as in 003700, with $extra before the call to apply_transition. */
    private static function staffTransition(string $extra): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION cases.staff_transition(
                p_case_id uuid,
                p_action text,
                p_role text,
                p_reason_code text DEFAULT NULL,
                p_closure_reason text DEFAULT NULL,
                p_office_id uuid DEFAULT NULL,
                p_primary_case_id uuid DEFAULT NULL,
                p_source_ip inet DEFAULT NULL
            ) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF p_action = 'request_information' THEN
                RAISE EXCEPTION 'an information request needs its question: use messaging.request_information' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_action = 'put_on_hold' THEN
                RAISE EXCEPTION 'a hold needs its public reason and review date: use cases.put_on_hold' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- T20 only after the no-reply period, and the reminders (issue #150).
              IF p_action = 'close_no_response' THEN
                PERFORM sla.visible_case(p_case_id);
                IF NOT messaging.no_reply_due(p_case_id) THEN
                  RAISE EXCEPTION 'the no-reply period has not passed, or the reminders have not gone' USING ERRCODE = '55000';
                END IF;
              END IF;
            {$extra}
              RETURN cases.apply_transition(p_case_id, p_action, 'staff', access.current_staff_id(), p_role,
                p_reason_code, p_closure_reason, p_office_id, p_primary_case_id, p_source_ip);
            END
            \$\$
            SQL;
    }
};
