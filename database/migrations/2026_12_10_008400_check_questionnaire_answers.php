<?php

use App\Database\OwnerMigration;

/*
| Questionnaires, part c: a case's answers are checked against the version it
| is filed with (issue #260; screen-index.md A07, A08; domain-model.md M11;
| data-model.md §3.3; Q97). Module M11, Lane 1.
|
| - A case filed with a questionnaire version: the version is the published
|   one of the questionnaire its category asks, and the category is active.
|   A case whose known category asks a published questionnaire carries that
|   version. A case keeps its version for good.
| - Each answer of such a case is a question of the version, with a value of
|   the question's type: a trimmed text of 1 to 2000 characters, one of a
|   choice's options, a date (YYYY-MM-DD) not in the future, true or false,
|   or an active office. A null value is not an answer; the question is left
|   out instead.
| - When the receipt is bound to the case, the last step of every filing,
|   the answers are complete: each required question that is shown has an
|   answer, and no question hidden by its show-if has one. Answers are given
|   at filing only.
| - Every refusal is SQLSTATE 23514 with a message that starts
|   "questionnaire:" or "answers:"; the citizen API maps it to an error on
|   answers.
| - Filings without a version keep working: categories are not yet foreign
|   keys on cases (Q97).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The problem with one answer, or NULL when it fits its question.
            <<<'SQL'
            CREATE FUNCTION cases.answer_problem(p_schema jsonb, p_key text, p_value jsonb) RETURNS text
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              f jsonb;
              v text;
              d date;
            BEGIN
              SELECT x.value INTO f FROM jsonb_array_elements(p_schema -> 'fields') x WHERE x.value ->> 'key' = p_key;
              IF f IS NULL THEN
                RETURN format('%s is not a question of this questionnaire', p_key);
              END IF;
              v := p_value #>> '{}';

              CASE f ->> 'type'
                WHEN 'text' THEN
                  IF jsonb_typeof(p_value) <> 'string' OR v <> btrim(v) OR char_length(v) NOT BETWEEN 1 AND 2000 THEN
                    RETURN format('%s needs a trimmed text of 1 to 2000 characters', p_key);
                  END IF;
                WHEN 'choice' THEN
                  IF jsonb_typeof(p_value) <> 'string'
                     OR NOT EXISTS (SELECT 1 FROM jsonb_array_elements(f -> 'options') o WHERE o.value ->> 'key' = v) THEN
                    RETURN format('%s needs one of its options', p_key);
                  END IF;
                WHEN 'yes_no' THEN
                  IF jsonb_typeof(p_value) <> 'boolean' THEN
                    RETURN format('%s needs yes or no', p_key);
                  END IF;
                WHEN 'date' THEN
                  IF jsonb_typeof(p_value) <> 'string' OR v !~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN
                    RETURN format('%s needs a date that is not in the future', p_key);
                  END IF;
                  BEGIN
                    d := v::date;
                  EXCEPTION WHEN datetime_field_overflow OR invalid_datetime_format THEN
                    RETURN format('%s needs a date that is not in the future', p_key);
                  END;
                  IF d > (now() AT TIME ZONE 'Africa/Addis_Ababa')::date THEN
                    RETURN format('%s needs a date that is not in the future', p_key);
                  END IF;
                ELSE
                  IF jsonb_typeof(p_value) <> 'string'
                     OR v !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
                     OR NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = v::uuid AND o.active) THEN
                    RETURN format('%s needs an office from the list', p_key);
                  END IF;
              END CASE;

              RETURN NULL;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.answer_problem(jsonb, text, jsonb) IS 'D04: the problem with one answer to a questionnaire version, or NULL (Q97).'",
            'REVOKE EXECUTE ON FUNCTION cases.answer_problem(jsonb, text, jsonb) FROM PUBLIC',

            // Whether a case's answers are complete, or the first problem.
            <<<'SQL'
            CREATE FUNCTION cases.answers_complete_problem(p_case uuid) RETURNS text
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              sch jsonb;
              given jsonb;
              f jsonb;
              shown boolean;
            BEGIN
              SELECT v.schema INTO sch
              FROM cases.cases c JOIN config.questionnaire_versions v ON v.id = c.questionnaire_version_id
              WHERE c.id = p_case;
              IF sch IS NULL THEN
                RETURN NULL;
              END IF;
              SELECT coalesce(jsonb_object_agg(a.question_key, a.value), '{}') INTO given
              FROM cases.case_answers a WHERE a.case_id = p_case;

              FOR f IN SELECT x.value FROM jsonb_array_elements(sch -> 'fields') x LOOP
                shown := f -> 'show_if' IS NULL
                  OR coalesce(given -> (f -> 'show_if' ->> 'field') = f -> 'show_if' -> 'equals', false);
                IF NOT shown AND given -> (f ->> 'key') IS NOT NULL THEN
                  RETURN format('%s is not asked with these answers', f ->> 'key');
                END IF;
                IF shown AND coalesce((f ->> 'required')::boolean, false) AND given -> (f ->> 'key') IS NULL THEN
                  RETURN format('%s needs an answer', f ->> 'key');
                END IF;
              END LOOP;

              RETURN NULL;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.answers_complete_problem(uuid) IS 'D04: NULL when every shown required question of the case''s version is answered and no hidden one is, else the first problem (Q97).'",
            'REVOKE EXECUTE ON FUNCTION cases.answers_complete_problem(uuid) FROM PUBLIC',

            // The version a case is filed with, and keeps.
            <<<'SQL'
            CREATE FUNCTION cases.check_case_questionnaire() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              cat record;
              ver record;
            BEGIN
              IF TG_OP = 'UPDATE' THEN
                IF NEW.questionnaire_version_id IS DISTINCT FROM OLD.questionnaire_version_id THEN
                  RAISE EXCEPTION 'questionnaire: a case keeps the version it was filed with' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;

              SELECT c.active, c.questionnaire_id INTO cat FROM config.categories c WHERE c.id = NEW.category_id;

              IF NEW.questionnaire_version_id IS NULL THEN
                IF cat.questionnaire_id IS NOT NULL AND EXISTS (
                     SELECT 1 FROM config.questionnaire_versions v
                     WHERE v.questionnaire_id = cat.questionnaire_id AND v.status = 'published') THEN
                  RAISE EXCEPTION 'questionnaire: this category asks questions; answer its published version' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
              END IF;

              IF cat.active IS NULL THEN
                RAISE EXCEPTION 'questionnaire: a case with a questionnaire needs a known category' USING ERRCODE = '23514';
              END IF;
              IF NOT cat.active THEN
                RAISE EXCEPTION 'questionnaire: this category is no longer offered' USING ERRCODE = '23514';
              END IF;

              SELECT v.questionnaire_id, v.status INTO ver
              FROM config.questionnaire_versions v WHERE v.id = NEW.questionnaire_version_id;
              IF ver.questionnaire_id IS NULL OR ver.questionnaire_id IS DISTINCT FROM cat.questionnaire_id THEN
                RAISE EXCEPTION 'questionnaire: this is not the questionnaire of the category' USING ERRCODE = '23514';
              END IF;
              IF ver.status <> 'published' THEN
                RAISE EXCEPTION 'questionnaire: the questions have changed; load them again' USING ERRCODE = '23514';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.check_case_questionnaire() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER check_case_questionnaire
            BEFORE INSERT OR UPDATE OF questionnaire_version_id ON cases.cases
            FOR EACH ROW EXECUTE FUNCTION cases.check_case_questionnaire()
            SQL,

            // Each answer fits its question, and comes at filing.
            <<<'SQL'
            CREATE FUNCTION cases.check_case_answer() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              sch jsonb;
              problem text;
            BEGIN
              SELECT v.schema INTO sch
              FROM cases.cases c JOIN config.questionnaire_versions v ON v.id = c.questionnaire_version_id
              WHERE c.id = NEW.case_id;
              IF sch IS NULL THEN
                RETURN NEW;
              END IF;

              IF EXISTS (SELECT 1 FROM identity.receipt_cases rc WHERE rc.case_id = NEW.case_id) THEN
                RAISE EXCEPTION 'answers: a case''s answers are given when it is filed' USING ERRCODE = '23514';
              END IF;
              problem := cases.answer_problem(sch, NEW.question_key, NEW.value);
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'answers: %', problem USING ERRCODE = '23514';
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.check_case_answer() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER check_case_answer
            BEFORE INSERT OR UPDATE ON cases.case_answers
            FOR EACH ROW EXECUTE FUNCTION cases.check_case_answer()
            SQL,

            // The filing ends with the receipt: the answers are complete.
            <<<'SQL'
            CREATE FUNCTION cases.check_filed_answers() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              problem text := cases.answers_complete_problem(NEW.case_id);
            BEGIN
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'answers: %', problem USING ERRCODE = '23514';
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.check_filed_answers() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER check_filed_answers
            AFTER INSERT ON identity.receipt_cases
            FOR EACH ROW EXECUTE FUNCTION cases.check_filed_answers()
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER check_filed_answers ON identity.receipt_cases',
            'DROP FUNCTION cases.check_filed_answers()',
            'DROP TRIGGER check_case_answer ON cases.case_answers',
            'DROP FUNCTION cases.check_case_answer()',
            'DROP TRIGGER check_case_questionnaire ON cases.cases',
            'DROP FUNCTION cases.check_case_questionnaire()',
            'DROP FUNCTION cases.answers_complete_problem(uuid)',
            'DROP FUNCTION cases.answer_problem(jsonb, text, jsonb)',
        ]);
    }
};
