<?php

use App\Database\OwnerMigration;

/*
| What a resolution proposal says to the citizen (issue #236;
| domain-model.md T11 and §8 rule 4; data-model.md §3.1
| resolution_proposals; staff-console-map.md C09; FM-046; Q86).
| Module M3, Lane 1.
|
| - cases.resolution_proposals gains the citizen explanation, its
|   language (the case's), the corrective action and an optional
|   root-cause code. The three texts are set together, once, while the
|   proposal is open, and never changed; they are cleared when the case
|   is tombstoned. The code stays.
| - A deferred constraint trigger refuses, at commit, a proposal that
|   has no texts, so T11 through cases.staff_transition alone no longer
|   commits.
| - cases.propose_resolution(case, role, outcome, explanation,
|   corrective action, root cause, ip), for gms_staff: T11 and the texts
|   in one call.
| - Staff read the texts as they read the proposal, through RLS.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE cases.resolution_proposals
                ADD COLUMN citizen_explanation text
                    CONSTRAINT resolution_proposals_explanation_length CHECK (char_length(btrim(citizen_explanation, E' \t\r\n')) BETWEEN 1 AND 4000),
                ADD COLUMN explanation_locale text
                    CONSTRAINT resolution_proposals_explanation_locale CHECK (explanation_locale IN ('har', 'om', 'am', 'en')),
                ADD COLUMN corrective_action text
                    CONSTRAINT resolution_proposals_corrective_action_length CHECK (char_length(btrim(corrective_action, E' \t\r\n')) BETWEEN 1 AND 2000),
                ADD COLUMN root_cause_code text
                    CONSTRAINT resolution_proposals_root_cause_code CHECK (root_cause_code ~ '^[a-z][a-z0-9_]{0,63}$'),
                ADD CONSTRAINT resolution_proposals_texts_together CHECK (
                    (citizen_explanation IS NULL) = (explanation_locale IS NULL)
                    AND (citizen_explanation IS NULL) = (corrective_action IS NULL))
            SQL,
            "COMMENT ON COLUMN cases.resolution_proposals.citizen_explanation IS 'What the citizen is told, in explanation_locale, the case language (Q86). Cleared at the tombstone.'",
            "COMMENT ON COLUMN cases.resolution_proposals.root_cause_code IS 'An optional root-cause tag (FM-082); the list of codes comes with C16. Kept at the tombstone.'",

            <<<'SQL'
            CREATE FUNCTION cases.guard_resolution_texts() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF (NEW.citizen_explanation, NEW.explanation_locale, NEW.corrective_action, NEW.root_cause_code)
                   IS NOT DISTINCT FROM (OLD.citizen_explanation, OLD.explanation_locale, OLD.corrective_action, OLD.root_cause_code) THEN
                RETURN NEW;
              END IF;
              -- Set once, together, while the proposal is open.
              IF OLD.citizen_explanation IS NULL AND OLD.root_cause_code IS NULL AND OLD.decision IS NULL AND NEW.decision IS NULL
                 AND NEW.citizen_explanation IS NOT NULL THEN
                RETURN NEW;
              END IF;
              -- Cleared at the tombstone; the code stays.
              IF NEW.citizen_explanation IS NULL AND NEW.root_cause_code IS NOT DISTINCT FROM OLD.root_cause_code
                 AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = NEW.case_id AND c.tombstoned_at IS NOT NULL) THEN
                RETURN NEW;
              END IF;
              RAISE EXCEPTION 'what a proposal says is never changed' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER guard_resolution_texts BEFORE UPDATE ON cases.resolution_proposals FOR EACH ROW EXECUTE FUNCTION cases.guard_resolution_texts()',

            <<<'SQL'
            CREATE FUNCTION cases.require_resolution_texts() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM cases.resolution_proposals p WHERE p.id = NEW.id AND p.citizen_explanation IS NOT NULL) THEN
                RAISE EXCEPTION 'a resolution proposal says what the citizen is told and what will be corrected'
                  USING ERRCODE = 'check_violation';
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER resolution_proposals_have_texts AFTER INSERT ON cases.resolution_proposals
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION cases.require_resolution_texts()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.resolution_texts_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.resolution_proposals
              SET citizen_explanation = NULL, explanation_locale = NULL, corrective_action = NULL
              WHERE case_id = NEW.id AND citizen_explanation IS NOT NULL;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.resolution_texts_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER resolution_texts_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.resolution_texts_tombstoned()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.propose_resolution(
              p_case_id uuid, p_role text, p_outcome_code text, p_explanation text, p_corrective_action text,
              p_root_cause_code text, p_source_ip inet
            ) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              case_locale text;
              proposal uuid;
            BEGIN
              -- Visibility, role, state and outcome code: as every transition.
              PERFORM cases.staff_transition(p_case_id, 'propose_resolution', p_role, p_outcome_code, NULL, NULL, NULL, p_source_ip);

              SELECT c.locale INTO case_locale FROM cases.cases c WHERE c.id = p_case_id;
              IF case_locale IS NULL THEN
                RAISE EXCEPTION 'the case has no language to explain the outcome in' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF p_explanation IS NULL OR char_length(btrim(p_explanation, E' \t\r\n')) NOT BETWEEN 1 AND 4000 THEN
                RAISE EXCEPTION 'the explanation to the citizen is 1 to 4000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_corrective_action IS NULL OR char_length(btrim(p_corrective_action, E' \t\r\n')) NOT BETWEEN 1 AND 2000 THEN
                RAISE EXCEPTION 'the corrective action is 1 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF p_root_cause_code IS NOT NULL AND p_root_cause_code !~ '^[a-z][a-z0-9_]{0,63}$' THEN
                RAISE EXCEPTION 'a root-cause code is lower-case letters, digits and underscores' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE cases.resolution_proposals
              SET citizen_explanation = btrim(p_explanation, E' \t\r\n'), explanation_locale = case_locale,
                  corrective_action = btrim(p_corrective_action, E' \t\r\n'), root_cause_code = p_root_cause_code
              WHERE case_id = p_case_id AND decision IS NULL
              RETURNING id INTO proposal;
              RETURN proposal;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.propose_resolution(uuid, text, text, text, text, text, inet) IS 'T11 with what the citizen is told, the corrective action and an optional root-cause code (Q86).'",
            'REVOKE EXECUTE ON FUNCTION cases.propose_resolution(uuid, text, text, text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.propose_resolution(uuid, text, text, text, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.propose_resolution(uuid, text, text, text, text, text, inet)',
            'DROP TRIGGER resolution_texts_tombstone ON cases.cases',
            'DROP FUNCTION cases.resolution_texts_tombstoned()',
            'DROP TRIGGER resolution_proposals_have_texts ON cases.resolution_proposals',
            'DROP FUNCTION cases.require_resolution_texts()',
            'DROP TRIGGER guard_resolution_texts ON cases.resolution_proposals',
            'DROP FUNCTION cases.guard_resolution_texts()',
            <<<'SQL'
            ALTER TABLE cases.resolution_proposals
                DROP CONSTRAINT resolution_proposals_texts_together,
                DROP COLUMN root_cause_code,
                DROP COLUMN corrective_action,
                DROP COLUMN explanation_locale,
                DROP COLUMN citizen_explanation
            SQL,
        ]);
    }
};
