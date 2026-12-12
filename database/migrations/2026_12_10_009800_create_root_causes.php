<?php

use App\Database\OwnerMigration;

/*
| Root causes, part a: the list and tagging a case (issue #307;
| staff-console-map.md C16; FM-082; F40; Q114). Module M05, Lane 1.
|
| - config.root_causes: the list of root-cause codes. Each code has a kind
|   (law, regulation, service, staff conduct or other; F40, after Korea's
|   e-People, which asks which law, rule or service lies behind each
|   complaint) and an English label for staff. A content owner in force adds
|   entries, changes their kind and label, and retires them; a code never
|   changes and an entry is never deleted, so old tags keep their meaning.
|   Every change is on the audit chain.
| - cases.root_cause_tags: the confirmed root cause of a case, from the
|   active list, append-only. The newest tag is the case's root cause; the
|   older ones are its history. A tag holds a code and no free text, so it
|   stays when the case is tombstoned and reports can still count it.
| - cases.tag_root_cause(): a case officer, independent queue handler,
|   supervisor or office head who sees the case tags it, once it has left
|   triage.
| - The code an officer gives with a resolution proposal (T11, issue #236)
|   stays their suggestion and is not checked against the list (Q114).
| - What waits: corrective actions (C16b) and counts by root cause (C18).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE config.root_causes (
                code text PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]{0,63}$'),
                kind text NOT NULL CHECK (kind IN ('law', 'regulation', 'service', 'conduct', 'other')),
                label text NOT NULL CHECK (label = btrim(label) AND char_length(label) BETWEEN 3 AND 200),
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE config.root_causes IS 'C16: the root-cause list (FM-082, F40). A code never changes and an entry is never deleted; an entry is retired by making it inactive (Q114).'",
            'CREATE TRIGGER root_causes_touch BEFORE UPDATE ON config.root_causes FOR EACH ROW EXECUTE FUNCTION directory.touch()',
            'CREATE TRIGGER root_causes_no_delete BEFORE DELETE ON config.root_causes FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER root_causes_no_truncate BEFORE TRUNCATE ON config.root_causes FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            // One audit event per insert or real change.
            <<<'SQL'
            CREATE FUNCTION config.audit_root_cause_change() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              n jsonb := to_jsonb(NEW);
              o jsonb;
              changes jsonb := '{}';
              k text;
            BEGIN
              IF TG_OP = 'UPDATE' THEN
                o := to_jsonb(OLD);
                FOR k IN SELECT jsonb_object_keys(n) LOOP
                  IF k <> 'updated_at' AND o -> k IS DISTINCT FROM n -> k THEN
                    changes := changes || jsonb_build_object(k, jsonb_build_array(o -> k, n -> k));
                  END IF;
                END LOOP;
                IF changes = '{}' THEN
                  RETURN NULL;
                END IF;
              ELSE
                changes := n - 'created_at' - 'updated_at';
              END IF;

              PERFORM audit.append(
                CASE WHEN staff IS NULL THEN 'system' ELSE 'staff' END,
                staff,
                CASE WHEN staff IS NULL THEN NULL ELSE 'content_owner' END,
                CASE TG_OP WHEN 'INSERT' THEN 'config.root_cause_created' ELSE 'config.root_cause_updated' END,
                NULL,
                'config.root_causes:' || NEW.code,
                jsonb_build_object('changes', changes),
                NULL);
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.audit_root_cause_change() FROM PUBLIC',
            'CREATE TRIGGER root_causes_audit AFTER INSERT OR UPDATE ON config.root_causes FOR EACH ROW EXECUTE FUNCTION config.audit_root_cause_change()',

            'ALTER TABLE config.root_causes ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY staff_reads ON config.root_causes FOR SELECT TO gms_staff USING (true)',
            "CREATE POLICY content_owner_inserts ON config.root_causes FOR INSERT TO gms_staff WITH CHECK (directory.staff_acts_as('content_owner'))",
            "CREATE POLICY content_owner_updates ON config.root_causes FOR UPDATE TO gms_staff USING (directory.staff_acts_as('content_owner')) WITH CHECK (directory.staff_acts_as('content_owner'))",
            'GRANT SELECT ON config.root_causes TO gms_staff',
            'GRANT INSERT (code, kind, label, active) ON config.root_causes TO gms_staff',
            'GRANT UPDATE (kind, label, active) ON config.root_causes TO gms_staff',

            <<<'SQL'
            CREATE TABLE cases.root_cause_tags (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                code text NOT NULL REFERENCES config.root_causes (code),
                tagged_by uuid NOT NULL REFERENCES access.staff_users (id),
                tagged_role text NOT NULL,
                tagged_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE cases.root_cause_tags IS 'C16: the confirmed root cause of a case, append-only; the newest tag counts and the older ones are its history. A code and no free text, so a tag outlives the tombstone (Q114).'",
            'CREATE INDEX root_cause_tags_case_idx ON cases.root_cause_tags (case_id, tagged_at DESC, id DESC)',
            'CREATE INDEX root_cause_tags_code_idx ON cases.root_cause_tags (code)',
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON cases.root_cause_tags FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON cases.root_cause_tags FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',
            'ALTER TABLE cases.root_cause_tags ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.root_cause_tags FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.root_cause_tags FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.root_cause_tags TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.tag_root_cause(p_case uuid, p_code text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['case_officer', 'independent_queue_handler', 'supervisor', 'office_head']);
              c cases.cases;
              previous text;
              tag uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'root causes are tagged by case-handling staff' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO c FROM cases.cases x WHERE x.id = p_case FOR UPDATE;
              IF NOT FOUND OR c.tombstoned_at IS NOT NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF c.state IN ('registered', 'triage') THEN
                RAISE EXCEPTION 'a case is tagged once it has left triage' USING ERRCODE = '55000';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM config.root_causes r WHERE r.code = p_code AND r.active) THEN
                RAISE EXCEPTION 'not an active root cause' USING ERRCODE = '22023';
              END IF;

              SELECT t.code INTO previous FROM cases.root_cause_tags t
              WHERE t.case_id = p_case ORDER BY t.tagged_at DESC, t.id DESC LIMIT 1;
              IF previous = p_code THEN
                RAISE EXCEPTION 'that is already the root cause' USING ERRCODE = '55000';
              END IF;

              INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role)
              VALUES (p_case, p_code, actor, actor_role)
              RETURNING id INTO tag;

              PERFORM audit.append('staff', actor, actor_role, 'case.root_cause_tagged', p_case, 'cases.root_cause_tags:' || tag::text,
                jsonb_build_object('code', p_code, 'previous', previous), p_source_ip);
              RETURN tag;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.tag_root_cause(uuid, text, inet) IS 'C16: case-handling staff who see a case past triage give it a root cause from the active list; a new tag replaces the old one, which stays as history (Q114).'",
            'REVOKE EXECUTE ON FUNCTION cases.tag_root_cause(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.tag_root_cause(uuid, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.tag_root_cause(uuid, text, inet)',
            'DROP TABLE cases.root_cause_tags',
            'DROP TABLE config.root_causes',
            'DROP FUNCTION config.audit_root_cause_change()',
        ]);
    }
};
