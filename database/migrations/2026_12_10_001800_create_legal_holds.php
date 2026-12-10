<?php

use App\Database\OwnerMigration;

/*
| Legal holds (issue #82; data-model.md §2 and §9; domain model §7; Q47).
|
| A hold stops every retention and deletion step for the cases it covers:
| one case, every case whose lead office is one office, or all cases.
| - A DPO places a hold, with step-up, a reason code and a reason.
| - A DPO or an auditor who did not place it lifts it, also with step-up
|   (four eyes: a hold lifted by mistake lets evidence be destroyed).
| - Holds are never deleted; lifting one fills its release columns once.
| - audit.case_on_hold(case) is what the deletion job asks.
| - Auditors and the DPO read holds; other staff see none.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE audit.legal_holds (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                scope_kind text NOT NULL CHECK (scope_kind IN ('case', 'office', 'all')),
                case_id uuid REFERENCES cases.cases (id),
                office_id uuid,
                reason_code text NOT NULL CHECK (reason_code IN ('litigation', 'investigation', 'regulator', 'audit', 'other')),
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                placed_by uuid NOT NULL REFERENCES access.staff_users (id),
                placed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                place_step_up_grant_id uuid NOT NULL,
                released_by uuid REFERENCES access.staff_users (id),
                released_at timestamptz,
                release_reason text CHECK (char_length(btrim(release_reason)) BETWEEN 10 AND 2000),
                release_step_up_grant_id uuid,
                CONSTRAINT legal_holds_scope CHECK (
                    (scope_kind = 'case') = (case_id IS NOT NULL)
                    AND (scope_kind = 'office') = (office_id IS NOT NULL)),
                CONSTRAINT legal_holds_release_whole CHECK (
                    num_nulls(released_by, released_at, release_reason, release_step_up_grant_id) IN (0, 4)),
                CONSTRAINT legal_holds_four_eyes CHECK (released_by IS DISTINCT FROM placed_by)
            )
            SQL,
            "COMMENT ON TABLE audit.legal_holds IS 'Stops retention and deletion for the cases it covers (data-model.md §9; Q47). Never deleted; released once.'",
            'CREATE INDEX legal_holds_case_id_idx ON audit.legal_holds (case_id) WHERE released_at IS NULL',
            'CREATE INDEX legal_holds_office_id_idx ON audit.legal_holds (office_id) WHERE released_at IS NULL',

            // Only the release columns change, once, from empty.
            <<<'SQL'
            CREATE FUNCTION audit.legal_hold_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP <> 'UPDATE' OR OLD.released_at IS NOT NULL
                 OR (NEW.id, NEW.scope_kind, NEW.case_id, NEW.office_id, NEW.reason_code, NEW.reason, NEW.placed_by, NEW.placed_at, NEW.place_step_up_grant_id)
                    IS DISTINCT FROM
                    (OLD.id, OLD.scope_kind, OLD.case_id, OLD.office_id, OLD.reason_code, OLD.reason, OLD.placed_by, OLD.placed_at, OLD.place_step_up_grant_id) THEN
                RAISE EXCEPTION 'a legal hold is only ever released, once' USING ERRCODE = 'insufficient_privilege';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER release_only BEFORE UPDATE OR DELETE ON audit.legal_holds FOR EACH ROW EXECUTE FUNCTION audit.legal_hold_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON audit.legal_holds FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            'ALTER TABLE audit.legal_holds ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE audit.legal_holds FORCE ROW LEVEL SECURITY',
            'CREATE POLICY reviewers_read ON audit.legal_holds FOR SELECT TO gms_staff USING (audit.staff_reviews_audit())',
            'GRANT SELECT ON audit.legal_holds TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.staff_holds_role(p_staff uuid, p_role text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM access.role_assignments a
                WHERE a.staff_user_id = p_staff AND a.role = p_role
                  AND now() <@ tstzrange(a.valid_from, a.valid_to))
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION audit.place_legal_hold(
                p_scope_kind text, p_case_id uuid, p_office_id uuid, p_reason_code text, p_reason text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              grant_id uuid;
              hold uuid;
            BEGIN
              IF staff IS NULL OR NOT audit.staff_holds_role(staff, 'dpo') THEN
                RAISE EXCEPTION 'the DPO places a legal hold' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_scope_kind = 'case' THEN
                SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
                IF c.id IS NULL OR NOT cases.staff_can_see(c) THEN
                  RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
                END IF;
              END IF;

              grant_id := access.use_step_up('legal_hold.place', p_case_id);

              INSERT INTO audit.legal_holds (scope_kind, case_id, office_id, reason_code, reason, placed_by, place_step_up_grant_id)
              VALUES (p_scope_kind, p_case_id, p_office_id, p_reason_code, p_reason, staff, grant_id)
              RETURNING id INTO hold;

              PERFORM audit.append('staff', staff, 'dpo', 'legal_hold.placed', p_case_id, 'audit.legal_holds:' || hold::text,
                jsonb_strip_nulls(jsonb_build_object('scope', p_scope_kind, 'office_id', p_office_id::text,
                  'reason_code', p_reason_code, 'step_up_grant_id', grant_id::text)), p_source_ip);

              RETURN hold;
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.place_legal_hold(text, uuid, uuid, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION audit.release_legal_hold(p_hold_id uuid, p_reason text, p_source_ip inet)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              h audit.legal_holds;
              acting_role text;
              grant_id uuid;
            BEGIN
              acting_role := CASE
                WHEN staff IS NULL THEN NULL
                WHEN audit.staff_holds_role(staff, 'dpo') THEN 'dpo'
                WHEN audit.staff_holds_role(staff, 'auditor') THEN 'auditor'
              END;
              IF acting_role IS NULL THEN
                RAISE EXCEPTION 'a DPO or an auditor lifts a legal hold' USING ERRCODE = 'insufficient_privilege';
              END IF;

              SELECT * INTO h FROM audit.legal_holds WHERE id = p_hold_id FOR UPDATE;
              IF h.id IS NULL THEN
                RAISE EXCEPTION 'no such legal hold' USING ERRCODE = 'no_data_found';
              END IF;
              IF h.released_at IS NOT NULL THEN
                RAISE EXCEPTION 'this legal hold was already lifted' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF h.placed_by = staff THEN
                RAISE EXCEPTION 'the person who placed a legal hold cannot lift it' USING ERRCODE = 'insufficient_privilege';
              END IF;

              grant_id := access.use_step_up('legal_hold.release', h.case_id);

              UPDATE audit.legal_holds
              SET released_by = staff, released_at = clock_timestamp(), release_reason = p_reason, release_step_up_grant_id = grant_id
              WHERE id = h.id;

              PERFORM audit.append('staff', staff, acting_role, 'legal_hold.released', h.case_id, 'audit.legal_holds:' || h.id::text,
                jsonb_build_object('scope', h.scope_kind, 'step_up_grant_id', grant_id::text), p_source_ip);
            END
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.release_legal_hold(uuid, text, inet) TO gms_staff',

            // What the deletion job asks before it touches a case.
            <<<'SQL'
            CREATE FUNCTION audit.case_on_hold(p_case_id uuid) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM audit.legal_holds h
                LEFT JOIN cases.cases c ON c.id = p_case_id
                WHERE h.released_at IS NULL
                  AND (h.scope_kind = 'all'
                    OR h.case_id = p_case_id
                    OR (h.scope_kind = 'office' AND h.office_id = c.lead_office_id)))
            $$
            SQL,
            'GRANT EXECUTE ON FUNCTION audit.case_on_hold(uuid) TO gms_worker, gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION audit.case_on_hold(uuid)',
            'DROP FUNCTION audit.release_legal_hold(uuid, text, inet)',
            'DROP FUNCTION audit.place_legal_hold(text, uuid, uuid, text, text, inet)',
            'DROP FUNCTION audit.staff_holds_role(uuid, text)',
            'DROP TABLE audit.legal_holds',
            'DROP FUNCTION audit.legal_hold_change()',
        ]);
    }
};
