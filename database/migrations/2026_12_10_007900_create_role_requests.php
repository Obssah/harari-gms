<?php

use App\Database\OwnerMigration;

/*
| Granting and ending staff roles (issue #250; staff-console-map.md D11;
| data-model.md §3.7, §5.2; domain-model.md §7; ADR-0023; Q92). Module
| M10, Lane 1.
|
| - access.role_catalogue: each role, the scope kinds it may have, and
|   whether it gives a case scope (access.staff_scopes).
| - access.role_requests: a grant asked for by one administrator and
|   approved or rejected by another, never the person it is for. An
|   approved request makes the role assignment, in force from then on,
|   with granted_by the requester and approved_by the approver.
| - access.role_ends: who ended an assignment, when, and why. Ending sets
|   the assignment's valid_to; one administrator ends a role.
| - access.refresh_staff_scopes(staff): staff_scopes derived from the
|   person's assignments in force, in the same transaction as each grant
|   and end: a region role that gives a case scope gives a regional scope,
|   an office or unit role the office.
| - Every change needs a fresh step-up (ADR-0023): access.role_request,
|   access.role_approve (to approve or reject) and access.role_end. Each
|   is on the audit chain.
| - Requests and ends are read by administrators only; their reasons may
|   be about a person's conduct.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE access.role_catalogue (
                role text PRIMARY KEY CHECK (role ~ '^[a-z][a-z_]*$'),
                scope_kinds text[] NOT NULL CHECK (cardinality(scope_kinds) > 0
                    AND scope_kinds <@ ARRAY['region', 'office', 'unit', 'locale', 'independent_queue']),
                gives_case_scope boolean NOT NULL
            )
            SQL,
            "COMMENT ON TABLE access.role_catalogue IS 'D11: the roles of domain-model.md §7, the scopes each may have, and whether it gives a case scope (Q92).'",
            <<<'SQL'
            INSERT INTO access.role_catalogue (role, scope_kinds, gives_case_scope) VALUES
              ('administrator',             ARRAY['region'],            false),
              ('content_owner',             ARRAY['region'],            false),
              ('translator',                ARRAY['locale'],            false),
              ('language_reviewer',         ARRAY['locale'],            false),
              ('shutdown_deputy',           ARRAY['region'],            false),
              ('independent_queue_handler', ARRAY['independent_queue'], false),
              ('intake_clerk',              ARRAY['office'],            true),
              ('triage_officer',            ARRAY['region'],            true),
              ('case_officer',              ARRAY['office', 'unit'],    true),
              ('supervisor',                ARRAY['office', 'unit'],    true),
              ('office_head',               ARRAY['office'],            true),
              ('grievance_office_head',     ARRAY['region'],            true),
              ('appellate_officer',         ARRAY['region', 'office'],  true),
              ('president_office_viewer',   ARRAY['region'],            true),
              ('auditor',                   ARRAY['region'],            true),
              ('dpo',                       ARRAY['region'],            true)
            SQL,
            'ALTER TABLE access.role_catalogue ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON access.role_catalogue FOR SELECT TO gms_staff USING (true)',
            'GRANT SELECT ON access.role_catalogue TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.staff_administers() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.role_assignments r
                JOIN access.staff_users s ON s.id = r.staff_user_id
                WHERE r.staff_user_id = access.current_staff_id()
                  AND s.status = 'active'
                  AND r.role = 'administrator'
                  AND now() <@ tstzrange(r.valid_from, r.valid_to))
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION access.staff_administers() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.staff_administers() TO gms_staff',

            <<<'SQL'
            CREATE TABLE access.role_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                role text NOT NULL REFERENCES access.role_catalogue (role),
                scope_kind text NOT NULL CHECK (scope_kind IN ('region', 'office', 'unit', 'locale', 'independent_queue')),
                scope_id uuid,
                scope_locale text CHECK (scope_locale IN ('har', 'om', 'am', 'en')),
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                requested_by uuid NOT NULL REFERENCES access.staff_users (id),
                requested_at timestamptz NOT NULL DEFAULT now(),
                request_step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id),
                decision text CHECK (decision IN ('approved', 'rejected')),
                decided_by uuid REFERENCES access.staff_users (id),
                decided_at timestamptz,
                decision_reason text CHECK (char_length(btrim(decision_reason)) BETWEEN 10 AND 2000),
                decide_step_up_id uuid REFERENCES access.step_up_grants (id),
                assignment_id uuid UNIQUE REFERENCES access.role_assignments (id),
                CONSTRAINT role_requests_scope_id CHECK ((scope_kind IN ('office', 'unit')) = (scope_id IS NOT NULL)),
                CONSTRAINT role_requests_scope_locale CHECK ((scope_kind = 'locale') = (scope_locale IS NOT NULL)),
                CONSTRAINT role_requests_not_for_self CHECK (requested_by <> staff_user_id),
                CONSTRAINT role_requests_four_eyes CHECK (decided_by <> requested_by AND decided_by <> staff_user_id),
                CONSTRAINT role_requests_decision_complete CHECK (
                  (decision IS NULL) = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)
                  AND (decided_at IS NULL) = (decide_step_up_id IS NULL)),
                CONSTRAINT role_requests_approved_has_assignment CHECK ((decision = 'approved') = (assignment_id IS NOT NULL)),
                CONSTRAINT role_requests_rejected_has_reason CHECK (decision IS DISTINCT FROM 'rejected' OR decision_reason IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE access.role_requests IS 'D11: a role grant asked for by one administrator and decided by another, never the person it is for (data-model.md §3.7; Q92).'",
            "CREATE UNIQUE INDEX role_requests_one_pending ON access.role_requests (staff_user_id, role, scope_kind, coalesce(scope_id::text, scope_locale, '')) WHERE decision IS NULL",
            'CREATE INDEX role_requests_staff_user_id_idx ON access.role_requests (staff_user_id)',

            <<<'SQL'
            CREATE TABLE access.role_ends (
                assignment_id uuid PRIMARY KEY REFERENCES access.role_assignments (id),
                ended_by uuid NOT NULL REFERENCES access.staff_users (id),
                ended_at timestamptz NOT NULL,
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id)
            )
            SQL,
            "COMMENT ON TABLE access.role_ends IS 'D11: who ended a role assignment, when and why (Q92).'",

            'ALTER TABLE access.role_requests ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE access.role_ends ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY administrators_read ON access.role_requests FOR SELECT TO gms_staff USING (access.staff_administers())',
            'CREATE POLICY administrators_read ON access.role_ends FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON access.role_requests, access.role_ends TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.refresh_staff_scopes(p_staff uuid) RETURNS void
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              DELETE FROM access.staff_scopes WHERE staff_user_id = p_staff;

              INSERT INTO access.staff_scopes (staff_user_id, office_id)
              SELECT DISTINCT p_staff, CASE a.scope_kind WHEN 'office' THEN a.scope_id WHEN 'unit' THEN u.office_id END
              FROM access.role_assignments a
              JOIN access.role_catalogue c ON c.role = a.role AND c.gives_case_scope
              LEFT JOIN directory.units u ON a.scope_kind = 'unit' AND u.id = a.scope_id
              WHERE a.staff_user_id = p_staff
                AND a.scope_kind IN ('region', 'office', 'unit')
                AND a.valid_from <= now()
                AND (a.valid_to IS NULL OR a.valid_to > clock_timestamp());
            $$
            SQL,
            "COMMENT ON FUNCTION access.refresh_staff_scopes(uuid) IS 'D11: derives access.staff_scopes from the person''s assignments in force (data-model.md §5.2; Q92). Not granted.'",
            'REVOKE EXECUTE ON FUNCTION access.refresh_staff_scopes(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION access.request_role(p_staff uuid, p_role text, p_scope_kind text, p_scope_id uuid, p_scope_locale text,
                                                p_reason text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              kinds text[];
              grant_id uuid;
              made access.role_requests;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator asks for a role' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_staff = actor THEN
                RAISE EXCEPTION 'nobody asks for a role for themselves' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT c.scope_kinds INTO kinds FROM access.role_catalogue c WHERE c.role = p_role;
              IF kinds IS NULL OR p_scope_kind IS NULL OR NOT p_scope_kind = ANY (kinds) THEN
                RAISE EXCEPTION 'role % does not take a % scope', p_role, p_scope_kind USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF (p_scope_kind = 'office' AND NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_scope_id AND o.active))
                 OR (p_scope_kind = 'unit' AND NOT EXISTS (
                   SELECT 1 FROM directory.units u JOIN directory.offices o ON o.id = u.office_id
                   WHERE u.id = p_scope_id AND u.active AND o.active)) THEN
                RAISE EXCEPTION 'no such active % to scope the role to', p_scope_kind USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM access.staff_users s WHERE s.id = p_staff AND s.status = 'active') THEN
                RAISE EXCEPTION 'no such active staff member' USING ERRCODE = 'no_data_found';
              END IF;
              IF EXISTS (
                SELECT 1 FROM access.role_assignments a
                WHERE a.staff_user_id = p_staff AND a.role = p_role AND a.scope_kind = p_scope_kind
                  AND a.scope_id IS NOT DISTINCT FROM p_scope_id AND a.scope_locale IS NOT DISTINCT FROM p_scope_locale
                  AND now() <@ tstzrange(a.valid_from, a.valid_to)) THEN
                RAISE EXCEPTION 'the person already holds that role there' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              grant_id := access.use_step_up('access.role_request', NULL);

              INSERT INTO access.role_requests (staff_user_id, role, scope_kind, scope_id, scope_locale, reason, requested_by, request_step_up_id)
              VALUES (p_staff, p_role, p_scope_kind, p_scope_id, p_scope_locale, btrim(p_reason), actor, grant_id)
              RETURNING * INTO made;

              PERFORM audit.append('staff', actor, 'administrator', 'access.role_requested', NULL,
                'access.role_requests:' || made.id::text,
                jsonb_build_object('staff_user_id', p_staff, 'role', p_role, 'scope_kind', p_scope_kind,
                  'scope_id', p_scope_id, 'scope_locale', p_scope_locale),
                p_source_ip);

              RETURN made.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.request_role(uuid, text, text, uuid, text, text, inet) IS 'D11: an administrator asks for a role for someone else, after a step-up (Q92).'",
            'REVOKE EXECUTE ON FUNCTION access.request_role(uuid, text, text, uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.request_role(uuid, text, text, uuid, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.decide_role_request(p_request uuid, p_approve boolean, p_reason text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              req access.role_requests;
              grant_id uuid;
              made uuid;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator decides a role request' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_approve IS NULL OR (NOT p_approve AND (p_reason IS NULL OR btrim(p_reason) = '')) THEN
                RAISE EXCEPTION 'a decision, and a reason to reject' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO req FROM access.role_requests r WHERE r.id = p_request AND r.decision IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such pending role request' USING ERRCODE = 'no_data_found';
              END IF;
              IF actor = req.requested_by OR actor = req.staff_user_id THEN
                RAISE EXCEPTION 'a second administrator, not the requester or the person, decides' USING ERRCODE = 'insufficient_privilege';
              END IF;

              grant_id := access.use_step_up('access.role_approve', NULL);

              IF p_approve THEN
                IF NOT EXISTS (SELECT 1 FROM access.staff_users s WHERE s.id = req.staff_user_id AND s.status = 'active') THEN
                  RAISE EXCEPTION 'the person is no longer active' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
                IF EXISTS (
                  SELECT 1 FROM access.role_assignments a
                  WHERE a.staff_user_id = req.staff_user_id AND a.role = req.role AND a.scope_kind = req.scope_kind
                    AND a.scope_id IS NOT DISTINCT FROM req.scope_id AND a.scope_locale IS NOT DISTINCT FROM req.scope_locale
                    AND now() <@ tstzrange(a.valid_from, a.valid_to)) THEN
                  RAISE EXCEPTION 'the person already holds that role there' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;

                INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, scope_locale, granted_by, approved_by, valid_from)
                VALUES (req.staff_user_id, req.role, req.scope_kind, req.scope_id, req.scope_locale, req.requested_by, actor, now())
                RETURNING id INTO made;
                PERFORM access.refresh_staff_scopes(req.staff_user_id);
              END IF;

              UPDATE access.role_requests
                 SET decision = CASE WHEN p_approve THEN 'approved' ELSE 'rejected' END,
                     decided_by = actor, decided_at = now(), decision_reason = nullif(btrim(p_reason), ''),
                     decide_step_up_id = grant_id, assignment_id = made
               WHERE id = req.id;

              PERFORM audit.append('staff', actor, 'administrator',
                CASE WHEN p_approve THEN 'access.role_granted' ELSE 'access.role_request_rejected' END, NULL,
                'access.role_requests:' || req.id::text,
                jsonb_build_object('staff_user_id', req.staff_user_id, 'role', req.role, 'scope_kind', req.scope_kind,
                  'scope_id', req.scope_id, 'scope_locale', req.scope_locale, 'requested_by', req.requested_by,
                  'assignment_id', made),
                p_source_ip);

              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.decide_role_request(uuid, boolean, text, inet) IS 'D11: a second administrator approves or rejects a role request, after a step-up (Q92).'",
            'REVOKE EXECUTE ON FUNCTION access.decide_role_request(uuid, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.decide_role_request(uuid, boolean, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.end_role(p_assignment uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              held access.role_assignments;
              grant_id uuid;
              ended timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator ends a role' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO held FROM access.role_assignments a
              WHERE a.id = p_assignment AND a.valid_from <= now() AND (a.valid_to IS NULL OR a.valid_to > ended)
              FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such role in force' USING ERRCODE = 'no_data_found';
              END IF;

              grant_id := access.use_step_up('access.role_end', NULL);

              UPDATE access.role_assignments SET valid_to = ended, updated_at = now() WHERE id = held.id;
              INSERT INTO access.role_ends (assignment_id, ended_by, ended_at, reason, step_up_id)
              VALUES (held.id, actor, ended, btrim(p_reason), grant_id);
              PERFORM access.refresh_staff_scopes(held.staff_user_id);

              PERFORM audit.append('staff', actor, 'administrator', 'access.role_ended', NULL,
                'access.role_assignments:' || held.id::text,
                jsonb_build_object('staff_user_id', held.staff_user_id, 'role', held.role, 'scope_kind', held.scope_kind,
                  'scope_id', held.scope_id, 'scope_locale', held.scope_locale),
                p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.end_role(uuid, text, inet) IS 'D11: an administrator ends a role assignment now, after a step-up (Q92).'",
            'REVOKE EXECUTE ON FUNCTION access.end_role(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.end_role(uuid, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.end_role(uuid, text, inet)',
            'DROP FUNCTION access.decide_role_request(uuid, boolean, text, inet)',
            'DROP FUNCTION access.request_role(uuid, text, text, uuid, text, text, inet)',
            'DROP FUNCTION access.refresh_staff_scopes(uuid)',
            'DROP TABLE access.role_ends',
            'DROP TABLE access.role_requests',
            'DROP FUNCTION access.staff_administers()',
            'DROP TABLE access.role_catalogue',
        ]);
    }
};
