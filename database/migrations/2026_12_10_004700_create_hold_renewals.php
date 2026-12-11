<?php

use App\Database\OwnerMigration;

/*
| Renewing a hold's review date (issue #180; Q61; domain-model.md S6;
| sla-escalation.md §1 "On-hold review", §5.1 L1 row). Module M3, Lane 2.
|
| - cases.renew_hold: the people who place a hold (a supervisor or the
|   queue handler) give an open hold a later review date, with a public
|   note to the citizen in the case thread. The date is after today,
|   after the current review date, and at most 30 days ahead.
| - The case stays on_hold and its pause continues. The open hold ends
|   with the new outcome "renewed", and a new hold with the same reason
|   code, the note and the new date takes its place. Holds are never
|   changed (guard_hold), so every review date stays on record.
| - Everything that reads the open hold's review date follows: the
|   review-due queue, the notification centre and the L1 escalation, which
|   returns the case to L0 at its next step.
| - Audited as hold.renewed.
| - Rolling back fails while renewed holds exist, as holds are never
|   changed or removed.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE cases.holds DROP CONSTRAINT holds_outcome_check',
            "ALTER TABLE cases.holds ADD CONSTRAINT holds_outcome_check CHECK (outcome IN ('resumed', 'case_closed', 'renewed'))",
            "COMMENT ON TABLE cases.holds IS 'One per T9, and one per renewal (domain-model.md S6; issue #180). The public reason is message_id, in the case thread. Ends once: when the case leaves on_hold, or when renewed.'",

            <<<'SQL'
            CREATE FUNCTION cases.renew_hold(
                p_case_id uuid, p_public_note text, p_language text, p_review_on date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']);
              today date := sla.local_day(clock_timestamp());
              h cases.holds;
              note uuid;
              hold uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor or the queue handler renews a hold' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO h FROM cases.holds WHERE case_id = c.id AND ended_at IS NULL FOR UPDATE;
              IF c.state <> 'on_hold' OR h.id IS NULL THEN
                RAISE EXCEPTION 'only a case on hold has a hold to renew' USING ERRCODE = '55000';
              END IF;
              IF p_public_note IS NULL OR btrim(p_public_note, E' \t\r\n') = '' THEN
                RAISE EXCEPTION 'a renewal needs its public note' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_review_on IS NULL OR p_review_on <= today OR p_review_on <= h.review_on OR p_review_on > today + 30 THEN
                RAISE EXCEPTION 'the new review date is after today and the current one, and at most 30 days ahead' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              note := messaging.append(c, 'staff', actor, actor_role, p_public_note, p_language, p_source_ip);
              UPDATE cases.holds SET ended_at = clock_timestamp(), outcome = 'renewed' WHERE id = h.id;
              INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by)
              VALUES (c.id, h.reason_code, note, p_review_on, actor)
              RETURNING id INTO hold;

              PERFORM audit.append('staff', actor, actor_role, 'hold.renewed', c.id, 'cases.holds:' || hold::text,
                jsonb_build_object('previous_hold', h.id, 'from', h.review_on, 'to', p_review_on), p_source_ip);
              RETURN hold;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.renew_hold(uuid, text, text, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.renew_hold(uuid, text, text, date, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.renew_hold(uuid, text, text, date, inet)',
            "COMMENT ON TABLE cases.holds IS 'One per T9 (domain-model.md S6). The public reason is message_id, in the case thread. Ends once, when the case leaves on_hold.'",
            'ALTER TABLE cases.holds DROP CONSTRAINT holds_outcome_check',
            "ALTER TABLE cases.holds ADD CONSTRAINT holds_outcome_check CHECK (outcome IN ('resumed', 'case_closed'))",
        ]);
    }
};
