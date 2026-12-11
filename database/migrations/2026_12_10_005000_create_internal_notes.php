<?php

use App\Database\OwnerMigration;

/*
| Internal notes (issue #190; domain-model.md §3.1; data-model.md §3.1;
| staff-console-map.md AddInternalNote, C05 Notes tab; Q63). Module M3,
| Lane 2.
|
| - cases.internal_notes: staff-only notes on a case. Append-only: a
|   correction is a new note. The body and its language are cleared when
|   the case is tombstoned (#84), as for messages.
| - cases.add_internal_note(case, body, language, ip), for gms_staff: the
|   author must see the case and hold a case-handling role (Q63). Audited
|   as note.added, with no text; as a staff event on the case, it counts
|   as an action for the L1 to L2 escalation (#156).
| - Staff read notes through RLS, on the cases they can see. No other
|   role has a grant, and citizen.case_view never reads them.
*/

return new class extends OwnerMigration
{
    /** The roles that write internal notes (Q63). */
    private const WRITERS = "ARRAY['case_officer', 'supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head']";

    public function up(): void
    {
        $this->asOwner();
        $writers = self::WRITERS;

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.internal_notes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                author_staff_id uuid NOT NULL REFERENCES access.staff_users (id),
                author_role text NOT NULL,
                body text CHECK (body IS NULL OR char_length(btrim(body, E' \t\r\n')) BETWEEN 1 AND 4000),
                language text CHECK (language IN ('har', 'om', 'am', 'en', 'und')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT internal_notes_body_language CHECK ((body IS NULL) = (language IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.internal_notes IS 'Staff-only notes on a case (domain-model.md §3.1). Append-only: a correction is a new note. The body is cleared when the case is tombstoned. Never granted to gms_citizen.'",
            'CREATE INDEX internal_notes_case_idx ON cases.internal_notes (case_id, created_at)',

            // Never deleted or changed; the body only goes, at the tombstone.
            <<<'SQL'
            CREATE FUNCTION cases.guard_internal_note() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'internal notes are never deleted' USING ERRCODE = '55000';
              END IF;
              IF (NEW.id, NEW.case_id, NEW.author_staff_id, NEW.author_role, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.author_staff_id, OLD.author_role, OLD.created_at)
                 OR (NEW.body IS NOT NULL AND NEW.body IS DISTINCT FROM OLD.body)
                 OR (NEW.language IS NOT NULL AND NEW.language IS DISTINCT FROM OLD.language) THEN
                RAISE EXCEPTION 'internal notes are never changed; add a new note' USING ERRCODE = '55000';
              END IF;
              IF NEW.body IS NULL AND OLD.body IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RAISE EXCEPTION 'a note body goes only at the tombstone' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_internal_note BEFORE UPDATE OR DELETE ON cases.internal_notes FOR EACH ROW EXECUTE FUNCTION cases.guard_internal_note()',

            <<<'SQL'
            CREATE FUNCTION cases.notes_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.internal_notes SET body = NULL, language = NULL WHERE case_id = NEW.id AND body IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE TRIGGER internal_notes_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.notes_tombstoned()
            SQL,

            <<<SQL
            CREATE FUNCTION cases.add_internal_note(p_case_id uuid, p_body text, p_language text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              c cases.cases := sla.visible_case(p_case_id);
              actor_role text := sla.staff_acts_as({$writers});
              note uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the staff who handle cases write internal notes' USING ERRCODE = '42501';
              END IF;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'P0002';
              END IF;
              IF p_body IS NULL OR char_length(btrim(p_body, E' \\t\\r\\n')) NOT BETWEEN 1 AND 4000 THEN
                RAISE EXCEPTION 'a note has 1 to 4000 characters' USING ERRCODE = '22023';
              END IF;
              IF p_language IS NULL OR p_language NOT IN ('har', 'om', 'am', 'en', 'und') THEN
                RAISE EXCEPTION 'a note needs its language' USING ERRCODE = '22023';
              END IF;

              INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language)
              VALUES (c.id, access.current_staff_id(), actor_role, btrim(p_body, E' \\t\\r\\n'), p_language)
              RETURNING id INTO note;

              PERFORM audit.append('staff', access.current_staff_id(), actor_role, 'note.added', c.id,
                'cases.internal_notes:' || note::text, '{}'::jsonb, p_source_ip);
              RETURN note;
            END
            \$\$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.add_internal_note(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.add_internal_note(uuid, text, text, inet) TO gms_staff',

            'ALTER TABLE cases.internal_notes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.internal_notes FORCE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON cases.internal_notes FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'GRANT SELECT ON cases.internal_notes TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.add_internal_note(uuid, text, text, inet)',
            'DROP TRIGGER internal_notes_tombstone ON cases.cases',
            'DROP FUNCTION cases.notes_tombstoned()',
            'DROP TABLE cases.internal_notes',
            'DROP FUNCTION cases.guard_internal_note()',
        ]);
    }
};
