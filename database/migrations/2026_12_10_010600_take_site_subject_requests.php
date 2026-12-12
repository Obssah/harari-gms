<?php

use App\Database\OwnerMigration;

/*
| A filer's own data-rights request, from the citizen site (issue #325;
| screen-index.md A27b; staff-console-map.md C21; DPIA §7; Q120; Q123).
| Module M12, Lane 1.
|
| - audit.data_subject_requests takes a request with no staff recorder:
|   one a case's filer made on the site (channel site, requester
|   case_filer). Every other request still names the DPO who recorded it.
| - citizen.request_data_rights(case, proof, rights, summary), for
|   gms_citizen: the filer, proving control of the case with its proof,
|   asks for one or more rights with a summary of 10 to 2000 characters.
|   One open site request per case at a time (55000). It is due 30 days
|   after its Addis Ababa date, as any request (Q120, ⚠ LQ-01), and the DPO
|   handles it on C21 like the rest.
| - citizen.data_rights_requests(case, proof): the filer's requests about
|   the case, newest first, with the date a reply is due (after any
|   extension) and, once closed, the outcome. Never the summary of a
|   request the DPO recorded, nor the DPO's note or reason.
| - Audit: subject_request.recorded with actor citizen and no reference,
|   as the DPO's: the channel, the requester kind, the rights and the due
|   date; no case id, no summary, no address.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE audit.data_subject_requests ALTER COLUMN recorded_by DROP NOT NULL',
            <<<'SQL'
            ALTER TABLE audit.data_subject_requests ADD CONSTRAINT subject_requests_recorded
                CHECK (recorded_by IS NOT NULL OR (channel = 'site' AND requester_kind = 'case_filer'))
            SQL,
            "COMMENT ON COLUMN audit.data_subject_requests.recorded_by IS 'The DPO who recorded the request; NULL for one a filer made on the citizen site (Q123).'",

            <<<'SQL'
            CREATE FUNCTION citizen.request_data_rights(p_case_id uuid, p_proof text, p_rights text[], p_summary text)
            RETURNS date
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := clock_timestamp();
              rights text[];
              summary text := btrim(p_summary);
              due date;
              request uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              PERFORM 1 FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              -- A NULL right is never contained, so <@ refuses it too.
              IF coalesce(cardinality(p_rights), 0) = 0
                 OR NOT p_rights <@ ARRAY['information', 'access', 'rectification', 'erasure', 'restriction', 'objection', 'portability'] THEN
                RAISE EXCEPTION 'a request names one or more known rights' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF summary IS NULL OR char_length(summary) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'a request says what is asked in 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF EXISTS (SELECT 1 FROM audit.data_subject_requests q
                         WHERE q.case_id = p_case_id AND q.channel = 'site' AND q.closed_at IS NULL) THEN
                RAISE EXCEPTION 'a request about this case is still open' USING ERRCODE = '55000';
              END IF;

              SELECT array_agg(DISTINCT r ORDER BY r) INTO rights FROM unnest(p_rights) AS r;
              due := (moment AT TIME ZONE 'Africa/Addis_Ababa')::date + 30;

              INSERT INTO audit.data_subject_requests
                (received_at, channel, requester_kind, case_id, rights, summary, due_on, recorded_by, recorded_at)
              VALUES (moment, 'site', 'case_filer', p_case_id, rights, summary, due, NULL, moment)
              RETURNING id INTO request;

              PERFORM audit.append('citizen', NULL, NULL, 'subject_request.recorded', NULL,
                'audit.data_subject_requests:' || request::text,
                jsonb_build_object('channel', 'site', 'requester_kind', 'case_filer', 'rights', to_jsonb(rights),
                  'due_on', due), NULL);

              RETURN due;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.request_data_rights(uuid, text, text[], text) IS 'A27b: a filer asks for their data rights about a case, with its proof; the DPO handles it on C21 (Q123).'",
            'REVOKE EXECUTE ON FUNCTION citizen.request_data_rights(uuid, text, text[], text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.request_data_rights(uuid, text, text[], text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.data_rights_requests(p_case_id uuid, p_proof text)
            RETURNS TABLE (received_at timestamptz, rights text[], due_on date, closed_at timestamptz, outcome text)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              RETURN QUERY
                SELECT q.received_at, q.rights, coalesce(q.extended_to, q.due_on), q.closed_at, q.outcome
                FROM audit.data_subject_requests q
                WHERE q.case_id = p_case_id  -- only a case filer's request names a case
                ORDER BY q.received_at DESC, q.id DESC;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.data_rights_requests(uuid, text) IS 'A27b: the filer''s data-rights requests about a case, with the due date and the outcome (Q123).'",
            'REVOKE EXECUTE ON FUNCTION citizen.data_rights_requests(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.data_rights_requests(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.data_rights_requests(uuid, text)',
            'DROP FUNCTION citizen.request_data_rights(uuid, text, text[], text)',
            'COMMENT ON COLUMN audit.data_subject_requests.recorded_by IS NULL',
            'ALTER TABLE audit.data_subject_requests DROP CONSTRAINT subject_requests_recorded',
            'ALTER TABLE audit.data_subject_requests ALTER COLUMN recorded_by SET NOT NULL',
        ]);
    }
};
