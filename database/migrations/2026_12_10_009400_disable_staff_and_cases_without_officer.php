<?php

use App\Database\OwnerMigration;

/*
| Leavers and the cases they leave (screen D12; issue #297; domain-model.md
| §7; data-model.md §3.7, §5.2; Q92; Q109).
|
| - access.disable_staff(staff, reason, source_ip): an administrator in
|   force, never on their own account, with a reason of 10 to 2000
|   characters and a fresh step-up (`access.staff_disable`, ADR-0023),
|   disables an active account. In one transaction, every role in force
|   ends now (an access.role_ends row each, with the same reason and
|   step-up), the person's case scopes are rebuilt (none are left), and
|   the existing triggers end their sessions. The link to an official
|   stays, so exclusions about that official still hold. On the audit
|   chain as access.staff_disabled, with the roles ended and the number
|   of cases left without an officer, which it also returns.
| - cases.cases_without_officer(): for a supervisor or the independent
|   queue, the open cases they see whose accepted officer can no longer
|   act on them, and why: account_disabled, no_officer_role (no
|   case_officer or independent_queue_handler role in force) or
|   out_of_scope (the officer no longer sees the case: a move, D11, or a
|   conflict declared since). The supervisor hands each to another
|   officer (cases.hand_over_case, #232). Nothing is reassigned on its
|   own: who takes a case is a supervisor's choice.
| - A mover is a role ended and a role requested (D11, #250); the cases
|   they leave show in the same list.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.officer_cannot_act(p_case cases.cases, p_officer uuid) RETURNS text
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff text := current_setting('app.staff_id', true);
              sees boolean;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM access.staff_users u WHERE u.id = p_officer AND u.status = 'active') THEN
                RETURN 'account_disabled';
              END IF;
              IF NOT EXISTS (
                SELECT 1 FROM access.role_assignments r
                WHERE r.staff_user_id = p_officer
                  AND r.role IN ('case_officer', 'independent_queue_handler')
                  AND now() <@ tstzrange(r.valid_from, r.valid_to)) THEN
                RETURN 'no_officer_role';
              END IF;
              -- The same visibility rules as for everyone, for the officer.
              PERFORM set_config('app.staff_id', p_officer::text, true);
              sees := cases.staff_can_see(p_case);
              PERFORM set_config('app.staff_id', coalesce(staff, ''), true);
              RETURN CASE WHEN sees THEN NULL ELSE 'out_of_scope' END;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.officer_cannot_act(cases.cases, uuid) IS 'Why an officer can no longer act on a case: account_disabled, no_officer_role or out_of_scope; NULL when they can (Q109). Not granted.'",
            'REVOKE EXECUTE ON FUNCTION cases.officer_cannot_act(cases.cases, uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.cases_without_officer()
            RETURNS TABLE (case_id uuid, reference text, lead_office_id uuid, state text, officer_id uuid, accepted_at timestamptz, why text)
            LANGUAGE plpgsql VOLATILE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF access.current_staff_id() IS NULL OR sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']) IS NULL THEN
                RAISE EXCEPTION 'only a supervisor sees the cases left without an officer' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN QUERY
                SELECT * FROM (
                  SELECT c.id, c.reference, c.lead_office_id, c.state, a.officer_id, a.accepted_at,
                         cases.officer_cannot_act(c, a.officer_id) AS why
                  FROM cases.cases c
                  JOIN cases.assignments a ON a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id IS NOT NULL
                  WHERE c.state <> 'closed' AND c.tombstoned_at IS NULL
                    AND cases.staff_can_see(c)
                ) x
                WHERE x.why IS NOT NULL
                ORDER BY x.accepted_at, x.reference;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.cases_without_officer() IS 'D12: open cases the supervisor sees whose officer can no longer act on them, and why (Q109).'",
            'REVOKE EXECUTE ON FUNCTION cases.cases_without_officer() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.cases_without_officer() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION access.disable_staff(p_staff uuid, p_reason text, p_source_ip inet) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              who access.staff_users;
              grant_id uuid;
              ended timestamptz := clock_timestamp();
              roles jsonb;
              left_cases integer;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator disables a staff account' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF actor = p_staff THEN
                RAISE EXCEPTION 'an administrator cannot disable their own account' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason)) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'disabling an account gives a reason of 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO who FROM access.staff_users WHERE id = p_staff FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such staff account' USING ERRCODE = 'no_data_found';
              END IF;
              IF who.status <> 'active' THEN
                RAISE EXCEPTION 'this account is already disabled' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              grant_id := access.use_step_up('access.staff_disable', NULL);

              SELECT coalesce(jsonb_agg(jsonb_build_object('role', a.role, 'scope_kind', a.scope_kind, 'scope_id', a.scope_id,
                       'scope_locale', a.scope_locale) ORDER BY a.role, a.id), '[]')
                INTO roles
                FROM access.role_assignments a
               WHERE a.staff_user_id = p_staff AND a.valid_from <= now() AND (a.valid_to IS NULL OR a.valid_to > ended);

              INSERT INTO access.role_ends (assignment_id, ended_by, ended_at, reason, step_up_id)
              SELECT a.id, actor, ended, btrim(p_reason), grant_id
                FROM access.role_assignments a
               WHERE a.staff_user_id = p_staff AND a.valid_from <= now() AND (a.valid_to IS NULL OR a.valid_to > ended);
              UPDATE access.role_assignments SET valid_to = ended, updated_at = now()
               WHERE staff_user_id = p_staff AND valid_from <= now() AND (valid_to IS NULL OR valid_to > ended);
              PERFORM access.refresh_staff_scopes(p_staff);

              UPDATE access.staff_users SET status = 'disabled', disabled_at = ended WHERE id = p_staff;

              SELECT count(*) INTO left_cases
                FROM cases.cases c JOIN cases.assignments a ON a.case_id = c.id AND a.ended_at IS NULL
               WHERE a.officer_id = p_staff AND c.state <> 'closed' AND c.tombstoned_at IS NULL;

              PERFORM audit.append('staff', actor, 'administrator', 'access.staff_disabled', NULL,
                'access.staff_users:' || p_staff::text,
                jsonb_build_object('roles_ended', roles, 'open_cases_left', left_cases, 'step_up_grant_id', grant_id::text),
                p_source_ip);

              RETURN left_cases;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION access.disable_staff(uuid, text, inet) IS 'D12: an administrator disables a leaver''s account and ends their roles, after a step-up (Q109).'",
            'REVOKE EXECUTE ON FUNCTION access.disable_staff(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION access.disable_staff(uuid, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION access.disable_staff(uuid, text, inet)',
            'DROP FUNCTION cases.cases_without_officer()',
            'DROP FUNCTION cases.officer_cannot_act(cases.cases, uuid)',
        ]);
    }
};
