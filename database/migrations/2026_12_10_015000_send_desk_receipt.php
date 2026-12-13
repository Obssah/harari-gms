<?php

use App\Database\OwnerMigration;

/*
| The receipt of a desk filing reaches the citizen by SMS only (screen
| C14; ADR-0027, proposed; issue #566; Q83; Q141; Q174). Module M1, Lane 1.
|
| - The clerk never sees the receipt (staff-console-map.md C14). With the
|   filing, the staff site seals the citizen's phone and the receipt with
|   contact-kek, which it can wrap with but not unwrap, and queues one
|   receipt copy (messaging.receipt_copies, #362). The receipt sender
|   opens and sends it, retries it, and wipes it as for A15.
| - intake.send_desk_receipt(case, sealed fields, address): for the
|   clerk who filed the case, within 10 minutes, never in discreet mode,
|   once per case (the table's key). Audited as receipt_copy.requested,
|   naming the clerk.
| - intake.desk_receipt_state(case): 'sending', 'sent' or 'not_sent', for
|   the clerk who filed the case, within a day; NULL for anyone else. The
|   clerk can tell the citizen whether the text went, never what it said.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION intake.send_desk_receipt(p_case_id uuid, p_wrapped_dek text, p_contact_enc text, p_receipt_enc text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              a intake.assisted_intakes;
              c cases.cases;
            BEGIN
              SELECT * INTO a FROM intake.assisted_intakes
              WHERE case_id = p_case_id AND clerk_id = staff AND recorded_at > clock_timestamp() - interval '10 minutes';
              IF a.id IS NULL THEN
                RAISE EXCEPTION 'only the clerk who filed the case sends its receipt, at once' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF messaging.discreet_now(p_case_id) THEN
                RAISE EXCEPTION 'no receipt copy in discreet mode' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;

              INSERT INTO messaging.receipt_copies (case_id, channel, locale, wrapped_dek, contact_enc, receipt_enc)
              VALUES (p_case_id, 'sms', coalesce(c.locale, 'en'), p_wrapped_dek, p_contact_enc, p_receipt_enc);

              PERFORM audit.append('staff', staff, a.clerk_role, 'receipt_copy.requested', p_case_id,
                'messaging.receipt_copies:' || p_case_id::text, jsonb_build_object('channel', 'sms', 'at', 'desk'), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION intake.send_desk_receipt(uuid, text, text, text, inet) IS 'C14: queues the one SMS that carries a desk filing''s receipt to the citizen, sealed; for the filing clerk, within 10 minutes (ADR-0027; Q174).'",
            'REVOKE EXECUTE ON FUNCTION intake.send_desk_receipt(uuid, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.send_desk_receipt(uuid, text, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION intake.desk_receipt_state(p_case_id uuid) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE
                       WHEN q.sent_at IS NOT NULL THEN 'sent'
                       WHEN q.given_up_at IS NOT NULL THEN 'not_sent'
                       ELSE 'sending'
                     END
              FROM intake.assisted_intakes a
              JOIN messaging.receipt_copies q ON q.case_id = a.case_id
              WHERE a.case_id = p_case_id
                AND a.clerk_id = access.current_staff_id()
                AND a.recorded_at > clock_timestamp() - interval '1 day'
            $$
            SQL,
            "COMMENT ON FUNCTION intake.desk_receipt_state(uuid) IS 'C14: whether the receipt SMS of a desk filing went, for the filing clerk within a day; never its content (ADR-0027; Q174).'",
            'REVOKE EXECUTE ON FUNCTION intake.desk_receipt_state(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION intake.desk_receipt_state(uuid) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION intake.desk_receipt_state(uuid)',
            'DROP FUNCTION intake.send_desk_receipt(uuid, text, text, text, inet)',
        ]);
    }
};
