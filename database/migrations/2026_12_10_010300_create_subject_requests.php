<?php

use App\Database\OwnerMigration;

/*
| The register of data-subject requests, the DPO queue (screen C21; issue
| #319; FM-068; DPIA §7; LEG-13; Q120).
|
| - audit.data_subject_requests: one request as the DPO records it: when
|   it was received and by which channel; who asked (a case's filer, who
|   proves control with the receipt and PIN, a staff member, a reported
|   official, or someone else) and the case or staff account concerned;
|   the rights asked for; and a summary. It is due 30 days after the
|   Addis Ababa date it was received (⚠ working value, LQ-01). The DPO may
|   extend it once, by at most 30 more days, with a reason, and closes it
|   with an outcome and a note. Nothing is deleted, and a closed request
|   never changes.
| - A request for erasure of a case under a legal hold is never closed as
|   fulfilled (DPIA §7: erasure respects legal holds).
| - audit.record_subject_request, audit.extend_subject_request and
|   audit.close_subject_request: the DPO in force only. Each is on the
|   audit chain without the summary, the reason or the note, and without
|   the case id, so the case's own timeline never shows that its filer
|   made a request.
| - Auditors and the DPO read the register; other staff see nothing.
|   audit.subject_request_case_reference gives them the reference of a
|   case a request names, which they cannot otherwise see.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE audit.data_subject_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                received_at timestamptz NOT NULL,
                channel text NOT NULL CHECK (channel IN ('site', 'in_person', 'letter', 'email', 'phone')),
                requester_kind text NOT NULL CHECK (requester_kind IN ('case_filer', 'staff_member', 'reported_official', 'other')),
                case_id uuid REFERENCES cases.cases (id),
                staff_user_id uuid REFERENCES access.staff_users (id),
                rights text[] NOT NULL CHECK (cardinality(rights) >= 1 AND array_position(rights, NULL) IS NULL
                    AND rights <@ ARRAY['information', 'access', 'rectification', 'erasure', 'restriction', 'objection', 'portability']),
                summary text NOT NULL CHECK (char_length(btrim(summary)) BETWEEN 10 AND 2000),
                due_on date NOT NULL,
                extended_to date,
                extension_reason text CHECK (char_length(btrim(extension_reason)) BETWEEN 10 AND 2000),
                recorded_by uuid NOT NULL REFERENCES access.staff_users (id),
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                outcome text CHECK (outcome IN ('fulfilled', 'partly_fulfilled', 'refused', 'withdrawn')),
                outcome_note text CHECK (char_length(btrim(outcome_note)) BETWEEN 10 AND 2000),
                closed_by uuid REFERENCES access.staff_users (id),
                closed_at timestamptz,
                CONSTRAINT subject_requests_received_before_recorded CHECK (received_at <= recorded_at),
                CONSTRAINT subject_requests_due CHECK (due_on = (received_at AT TIME ZONE 'Africa/Addis_Ababa')::date + 30),
                CONSTRAINT subject_requests_case_filer CHECK (requester_kind <> 'case_filer' OR (case_id IS NOT NULL AND staff_user_id IS NULL)),
                CONSTRAINT subject_requests_staff_member CHECK (requester_kind <> 'staff_member' OR (staff_user_id IS NOT NULL AND case_id IS NULL)),
                CONSTRAINT subject_requests_others CHECK (requester_kind IN ('case_filer', 'staff_member') OR staff_user_id IS NULL),
                CONSTRAINT subject_requests_extension_whole CHECK ((extended_to IS NULL) = (extension_reason IS NULL)),
                CONSTRAINT subject_requests_extension_span CHECK (extended_to > due_on AND extended_to <= due_on + 30),
                CONSTRAINT subject_requests_close_whole CHECK (
                    (closed_at IS NULL) = (closed_by IS NULL) AND (closed_at IS NULL) = (outcome IS NULL)
                    AND (closed_at IS NULL) = (outcome_note IS NULL))
            )
            SQL,
            "COMMENT ON TABLE audit.data_subject_requests IS 'C21 register of data-subject requests, the DPO queue (FM-068; DPIA §7; LEG-13; Q120). Due 30 days after receipt (working value, LQ-01), extendable once by 30. Never deleted; a closed request never changes.'",
            'CREATE INDEX data_subject_requests_open_idx ON audit.data_subject_requests (due_on) WHERE closed_at IS NULL',
            'CREATE INDEX data_subject_requests_case_idx ON audit.data_subject_requests (case_id) WHERE case_id IS NOT NULL',

            // The recorded facts never change; the extension and the
            // closing are each filled once, from empty; nothing changes
            // once closed.
            <<<'SQL'
            CREATE FUNCTION audit.guard_subject_request() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' OR OLD.closed_at IS NOT NULL
                 OR (NEW.id, NEW.received_at, NEW.channel, NEW.requester_kind, NEW.case_id, NEW.staff_user_id, NEW.rights,
                     NEW.summary, NEW.due_on, NEW.recorded_by, NEW.recorded_at)
                    IS DISTINCT FROM
                    (OLD.id, OLD.received_at, OLD.channel, OLD.requester_kind, OLD.case_id, OLD.staff_user_id, OLD.rights,
                     OLD.summary, OLD.due_on, OLD.recorded_by, OLD.recorded_at)
                 OR (OLD.extended_to IS NOT NULL
                     AND (NEW.extended_to, NEW.extension_reason) IS DISTINCT FROM (OLD.extended_to, OLD.extension_reason)) THEN
                RAISE EXCEPTION 'a data-subject request is only ever completed, once' USING ERRCODE = '55000';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION audit.guard_subject_request() FROM PUBLIC',
            'CREATE TRIGGER guard BEFORE UPDATE OR DELETE ON audit.data_subject_requests FOR EACH ROW EXECUTE FUNCTION audit.guard_subject_request()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON audit.data_subject_requests FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            'ALTER TABLE audit.data_subject_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.data_subject_requests FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.data_subject_requests FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.data_subject_requests TO gms_staff',

            // The DPO cannot see cases, but needs the reference of a case a
            // request names; nobody else gets a reference this way.
            <<<'SQL'
            CREATE FUNCTION audit.subject_request_case_reference(p_case uuid) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT c.reference FROM cases.cases c
              WHERE c.id = p_case AND audit.staff_reviews_audit()
                AND EXISTS (SELECT 1 FROM audit.data_subject_requests q WHERE q.case_id = p_case)
            $$
            SQL,
            "COMMENT ON FUNCTION audit.subject_request_case_reference(uuid) IS 'C21: the reference of a case named by a data-subject request, for the DPO and auditors only (Q120).'",
            'REVOKE EXECUTE ON FUNCTION audit.subject_request_case_reference(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.subject_request_case_reference(uuid) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.record_subject_request(
                p_received_at timestamptz, p_channel text, p_requester_kind text, p_case uuid, p_staff uuid,
                p_rights text[], p_summary text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              rights text[];
              due date;
              request uuid;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO keeps the register of data-subject requests' USING ERRCODE = '42501';
              END IF;
              IF p_received_at > clock_timestamp() THEN
                RAISE EXCEPTION 'a request is not received before it arrives' USING ERRCODE = '22023';
              END IF;
              IF p_case IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cases.cases WHERE id = p_case) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF p_staff IS NOT NULL AND NOT EXISTS (SELECT 1 FROM access.staff_users WHERE id = p_staff) THEN
                RAISE EXCEPTION 'no such staff member' USING ERRCODE = 'P0002';
              END IF;

              SELECT array_agg(DISTINCT r ORDER BY r) INTO rights FROM unnest(p_rights) AS r;
              due := (p_received_at AT TIME ZONE 'Africa/Addis_Ababa')::date + 30;

              INSERT INTO audit.data_subject_requests
                (received_at, channel, requester_kind, case_id, staff_user_id, rights, summary, due_on, recorded_by)
              VALUES (p_received_at, p_channel, p_requester_kind, p_case, p_staff, rights, btrim(p_summary), due, actor)
              RETURNING id INTO request;

              PERFORM audit.append('staff', actor, 'dpo', 'subject_request.recorded', NULL,
                'audit.data_subject_requests:' || request::text,
                jsonb_build_object('channel', p_channel, 'requester_kind', p_requester_kind, 'rights', to_jsonb(rights),
                  'due_on', due), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.record_subject_request(timestamptz, text, text, uuid, uuid, text[], text, inet) IS 'C21: the DPO records a data-subject request, due 30 days after its Addis Ababa date of receipt (Q120).'",
            'REVOKE EXECUTE ON FUNCTION audit.record_subject_request(timestamptz, text, text, uuid, uuid, text[], text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.record_subject_request(timestamptz, text, text, uuid, uuid, text[], text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.extend_subject_request(p_request uuid, p_to date, p_reason text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              r audit.data_subject_requests;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO keeps the register of data-subject requests' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO r FROM audit.data_subject_requests WHERE id = p_request FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such request' USING ERRCODE = 'P0002';
              END IF;
              IF r.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'the request is closed' USING ERRCODE = '55000';
              END IF;
              IF r.extended_to IS NOT NULL THEN
                RAISE EXCEPTION 'the request is already extended' USING ERRCODE = '55000';
              END IF;

              UPDATE audit.data_subject_requests SET extended_to = p_to, extension_reason = btrim(p_reason) WHERE id = p_request;

              PERFORM audit.append('staff', actor, 'dpo', 'subject_request.extended', NULL,
                'audit.data_subject_requests:' || p_request::text,
                jsonb_build_object('from', r.due_on, 'to', p_to), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.extend_subject_request(uuid, date, text, inet) IS 'C21: the DPO extends an open data-subject request once, by at most 30 days, with a reason (Q120).'",
            'REVOKE EXECUTE ON FUNCTION audit.extend_subject_request(uuid, date, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.extend_subject_request(uuid, date, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.close_subject_request(p_request uuid, p_outcome text, p_note text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              r audit.data_subject_requests;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['dpo']) IS NULL THEN
                RAISE EXCEPTION 'the DPO keeps the register of data-subject requests' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO r FROM audit.data_subject_requests WHERE id = p_request FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such request' USING ERRCODE = 'P0002';
              END IF;
              IF r.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'the request is closed' USING ERRCODE = '55000';
              END IF;
              IF p_outcome = 'fulfilled' AND 'erasure' = ANY (r.rights) AND r.case_id IS NOT NULL
                 AND audit.case_on_hold(r.case_id) THEN
                RAISE EXCEPTION 'a legal hold covers the case, so it cannot be erased' USING ERRCODE = '55000';
              END IF;

              UPDATE audit.data_subject_requests
                 SET outcome = p_outcome, outcome_note = btrim(p_note), closed_by = actor, closed_at = clock_timestamp()
               WHERE id = p_request;

              PERFORM audit.append('staff', actor, 'dpo', 'subject_request.closed', NULL,
                'audit.data_subject_requests:' || p_request::text,
                jsonb_build_object('outcome', p_outcome), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION audit.close_subject_request(uuid, text, text, inet) IS 'C21: the DPO closes a data-subject request with its outcome; erasure of a case under a legal hold is never fulfilled (Q120).'",
            'REVOKE EXECUTE ON FUNCTION audit.close_subject_request(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION audit.close_subject_request(uuid, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.close_subject_request(uuid, text, text, inet)',
            'DROP FUNCTION audit.extend_subject_request(uuid, date, text, inet)',
            'DROP FUNCTION audit.record_subject_request(timestamptz, text, text, uuid, uuid, text[], text, inet)',
            'DROP FUNCTION audit.subject_request_case_reference(uuid)',
            'DROP TABLE audit.data_subject_requests',
            'DROP FUNCTION audit.guard_subject_request()',
        ]);
    }
};
