<?php

use App\Database\OwnerMigration;

/*
| Questionnaires, part a (issue #256; staff-console-map.md D04;
| screen-index.md A08, D04; data-model.md §3.6; domain-model.md M11; Q95).
| Module M11, Lane 1.
|
| - config.questionnaires: a named set of questions with a stable key.
| - config.questionnaire_versions: numbered versions with a schema (the
|   fields, their types, options and show-if conditions). The database
|   checks every schema. A questionnaire has at most one draft and one
|   published version; a published version never changes again, it can only
|   be retired when the next one is published. A case keeps the version it
|   was filed with (cases.questionnaire_version_id), so old answers always
|   render.
| - A content owner in force creates a questionnaire, saves its draft and
|   publishes it, through SECURITY DEFINER functions; each step is on the
|   audit chain. Staff and the worker read everything.
| - config.categories.questionnaire_id: the questionnaire a category asks.
|   citizen.category_questionnaire(category) gives the citizen site the
|   published version for an active category.
| - What waits (Q95): translated labels (part b), and checking a case's
|   answers against its version at filing (part c).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            // The first problem with a schema, or NULL when it is sound.
            <<<'SQL'
            CREATE FUNCTION config.questionnaire_schema_problem(p_schema jsonb) RETURNS text
            LANGUAGE plpgsql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              f jsonb;
              opt jsonb;
              cond jsonb;
              seen jsonb := '{}';
              opts text[];
              n integer := 0;
            BEGIN
              IF p_schema IS NULL OR jsonb_typeof(p_schema) <> 'object' OR jsonb_typeof(p_schema -> 'fields') IS DISTINCT FROM 'array' THEN
                RETURN 'the schema is an object with a list of fields';
              END IF;
              IF EXISTS (SELECT 1 FROM jsonb_object_keys(p_schema) k WHERE k <> 'fields') THEN
                RETURN 'the schema has only fields';
              END IF;
              IF jsonb_array_length(p_schema -> 'fields') NOT BETWEEN 1 AND 50 THEN
                RETURN 'a questionnaire has 1 to 50 fields';
              END IF;

              FOR f IN SELECT value FROM jsonb_array_elements(p_schema -> 'fields') LOOP
                n := n + 1;
                IF jsonb_typeof(f) <> 'object' THEN
                  RETURN format('field %s is not an object', n);
                END IF;
                IF EXISTS (SELECT 1 FROM jsonb_object_keys(f) k WHERE k NOT IN ('key', 'type', 'label', 'help', 'required', 'options', 'show_if')) THEN
                  RETURN format('field %s has an unknown property', n);
                END IF;
                IF jsonb_typeof(f -> 'key') IS DISTINCT FROM 'string' OR NOT (f ->> 'key') ~ '^[a-z][a-z0-9_]{0,39}$' THEN
                  RETURN format('field %s needs a key of lower case letters, digits and underscores', n);
                END IF;
                IF seen -> (f ->> 'key') IS NOT NULL THEN
                  RETURN format('field %s repeats the key %s', n, f ->> 'key');
                END IF;
                IF jsonb_typeof(f -> 'type') IS DISTINCT FROM 'string' OR (f ->> 'type') NOT IN ('text', 'choice', 'date', 'yes_no', 'office') THEN
                  RETURN format('field %s needs a type of text, choice, date, yes_no or office', n);
                END IF;
                IF jsonb_typeof(f -> 'label') IS DISTINCT FROM 'string' OR (f ->> 'label') <> btrim(f ->> 'label')
                   OR char_length(f ->> 'label') NOT BETWEEN 1 AND 200 THEN
                  RETURN format('field %s needs a trimmed label of 1 to 200 characters', n);
                END IF;
                IF f -> 'help' IS NOT NULL AND (jsonb_typeof(f -> 'help') <> 'string' OR (f ->> 'help') <> btrim(f ->> 'help')
                   OR char_length(f ->> 'help') NOT BETWEEN 1 AND 500) THEN
                  RETURN format('field %s has help that is not a trimmed text of 1 to 500 characters', n);
                END IF;
                IF f -> 'required' IS NOT NULL AND jsonb_typeof(f -> 'required') <> 'boolean' THEN
                  RETURN format('field %s has required that is not true or false', n);
                END IF;

                opts := NULL;
                IF f ->> 'type' = 'choice' THEN
                  IF jsonb_typeof(f -> 'options') IS DISTINCT FROM 'array' OR jsonb_array_length(f -> 'options') NOT BETWEEN 2 AND 30 THEN
                    RETURN format('field %s, a choice, needs 2 to 30 options', n);
                  END IF;
                  opts := '{}';
                  FOR opt IN SELECT value FROM jsonb_array_elements(f -> 'options') LOOP
                    IF jsonb_typeof(opt) <> 'object'
                       OR EXISTS (SELECT 1 FROM jsonb_object_keys(opt) k WHERE k NOT IN ('key', 'label'))
                       OR jsonb_typeof(opt -> 'key') IS DISTINCT FROM 'string' OR NOT (opt ->> 'key') ~ '^[a-z][a-z0-9_]{0,39}$'
                       OR jsonb_typeof(opt -> 'label') IS DISTINCT FROM 'string' OR (opt ->> 'label') <> btrim(opt ->> 'label')
                       OR char_length(opt ->> 'label') NOT BETWEEN 1 AND 200 THEN
                      RETURN format('field %s has an option without a key and a trimmed label of 1 to 200 characters', n);
                    END IF;
                    IF (opt ->> 'key') = ANY (opts) THEN
                      RETURN format('field %s repeats the option %s', n, opt ->> 'key');
                    END IF;
                    opts := opts || (opt ->> 'key');
                  END LOOP;
                ELSIF f -> 'options' IS NOT NULL THEN
                  RETURN format('field %s has options but is not a choice', n);
                END IF;

                IF f -> 'show_if' IS NOT NULL THEN
                  cond := f -> 'show_if';
                  IF jsonb_typeof(cond) <> 'object' OR EXISTS (SELECT 1 FROM jsonb_object_keys(cond) k WHERE k NOT IN ('field', 'equals'))
                     OR cond -> 'field' IS NULL OR cond -> 'equals' IS NULL THEN
                    RETURN format('field %s has a show_if without exactly a field and a value', n);
                  END IF;
                  IF seen -> (cond ->> 'field') IS NULL THEN
                    RETURN format('field %s shows only after an earlier field', n);
                  END IF;
                  IF seen -> (cond ->> 'field') ->> 'type' = 'yes_no' THEN
                    IF jsonb_typeof(cond -> 'equals') <> 'boolean' THEN
                      RETURN format('field %s depends on a yes/no field and needs true or false', n);
                    END IF;
                  ELSIF seen -> (cond ->> 'field') ->> 'type' = 'choice' THEN
                    IF jsonb_typeof(cond -> 'equals') <> 'string'
                       OR NOT EXISTS (SELECT 1 FROM jsonb_array_elements_text(seen -> (cond ->> 'field') -> 'options') o WHERE o = cond ->> 'equals') THEN
                      RETURN format('field %s depends on an option the earlier field does not have', n);
                    END IF;
                  ELSE
                    RETURN format('field %s can depend only on a choice or a yes/no field', n);
                  END IF;
                END IF;

                seen := seen || jsonb_build_object(f ->> 'key',
                  jsonb_build_object('type', f ->> 'type', 'options', coalesce(to_jsonb(opts), '[]')));
              END LOOP;

              RETURN NULL;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION config.questionnaire_schema_problem(jsonb) IS 'D04: the first problem with a questionnaire schema, or NULL (Q95).'",
            'REVOKE EXECUTE ON FUNCTION config.questionnaire_schema_problem(jsonb) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.questionnaire_schema_problem(jsonb) TO gms_staff',

            <<<'SQL'
            CREATE TABLE config.questionnaires (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL UNIQUE CHECK (key ~ '^[a-z][a-z0-9_]{1,62}$'),
                name text NOT NULL CHECK (name = btrim(name) AND char_length(name) BETWEEN 2 AND 160),
                created_by uuid NOT NULL REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON TABLE config.questionnaires IS 'D04: a named set of questions; its versions are in config.questionnaire_versions (Q95).'",

            <<<'SQL'
            CREATE TABLE config.questionnaire_versions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                questionnaire_id uuid NOT NULL REFERENCES config.questionnaires (id),
                version integer NOT NULL CHECK (version >= 1),
                schema jsonb NOT NULL,
                status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'retired')),
                saved_by uuid NOT NULL REFERENCES access.staff_users (id),
                saved_at timestamptz NOT NULL DEFAULT now(),
                published_by uuid REFERENCES access.staff_users (id),
                published_at timestamptz,
                retired_at timestamptz,
                UNIQUE (questionnaire_id, version),
                CONSTRAINT questionnaire_versions_schema_sound CHECK (config.questionnaire_schema_problem(schema) IS NULL),
                CONSTRAINT questionnaire_versions_published_named CHECK (
                  (status = 'draft') = (published_by IS NULL) AND (published_by IS NULL) = (published_at IS NULL)),
                CONSTRAINT questionnaire_versions_retired_dated CHECK ((status = 'retired') = (retired_at IS NOT NULL))
            )
            SQL,
            'CREATE UNIQUE INDEX questionnaire_versions_one_draft ON config.questionnaire_versions (questionnaire_id) WHERE status = \'draft\'',
            'CREATE UNIQUE INDEX questionnaire_versions_one_published ON config.questionnaire_versions (questionnaire_id) WHERE status = \'published\'',
            "COMMENT ON TABLE config.questionnaire_versions IS 'D04: immutable once published; a case keeps the version it was filed with (Q95).'",

            // A published version never changes, except to be retired.
            <<<'SQL'
            CREATE FUNCTION config.keep_published_questionnaire() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                IF OLD.status <> 'draft' THEN
                  RAISE EXCEPTION 'a published questionnaire version is kept' USING ERRCODE = '55000';
                END IF;
                RETURN OLD;
              END IF;
              IF NEW.id IS DISTINCT FROM OLD.id OR NEW.questionnaire_id IS DISTINCT FROM OLD.questionnaire_id
                 OR NEW.version IS DISTINCT FROM OLD.version THEN
                RAISE EXCEPTION 'a questionnaire version keeps its questionnaire and number' USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'retired'
                 OR (OLD.status = 'published' AND (NEW.status <> 'retired' OR NEW.schema IS DISTINCT FROM OLD.schema
                     OR NEW.saved_by IS DISTINCT FROM OLD.saved_by OR NEW.saved_at IS DISTINCT FROM OLD.saved_at
                     OR NEW.published_by IS DISTINCT FROM OLD.published_by OR NEW.published_at IS DISTINCT FROM OLD.published_at))
                 OR (OLD.status = 'draft' AND NEW.status = 'retired') THEN
                RAISE EXCEPTION 'a published questionnaire version never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER questionnaire_versions_keep BEFORE UPDATE OR DELETE ON config.questionnaire_versions FOR EACH ROW EXECUTE FUNCTION config.keep_published_questionnaire()',

            'ALTER TABLE config.questionnaires ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.questionnaire_versions ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.questionnaires FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON config.questionnaire_versions FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.questionnaires, config.questionnaire_versions TO gms_staff, gms_worker',

            // A content owner creates a questionnaire with its first draft.
            <<<'SQL'
            CREATE FUNCTION config.create_questionnaire(p_key text, p_name text, p_schema jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              q uuid;
              v uuid;
              problem text;
            BEGIN
              IF actor IS NULL OR NOT directory.staff_acts_as('content_owner') THEN
                RAISE EXCEPTION 'only a content owner makes questionnaires' USING ERRCODE = '42501';
              END IF;
              problem := config.questionnaire_schema_problem(p_schema);
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'questionnaire schema: %', problem USING ERRCODE = '22023';
              END IF;
              INSERT INTO config.questionnaires (key, name, created_by) VALUES (p_key, btrim(p_name), actor) RETURNING id INTO q;
              INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by)
              VALUES (q, 1, p_schema, actor) RETURNING id INTO v;
              PERFORM audit.append('staff', actor, 'content_owner', 'config.questionnaire_created', NULL,
                'config.questionnaires:' || q::text, jsonb_build_object('key', p_key, 'version_id', v), p_source_ip);
              RETURN q;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.create_questionnaire(text, text, jsonb, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.create_questionnaire(text, text, jsonb, inet) TO gms_staff',

            // Save the draft: change the one there is, or start the next
            // version from this schema. Returns the draft's id.
            <<<'SQL'
            CREATE FUNCTION config.save_questionnaire_draft(p_questionnaire uuid, p_schema jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              v uuid;
              num integer;
              problem text;
            BEGIN
              IF actor IS NULL OR NOT directory.staff_acts_as('content_owner') THEN
                RAISE EXCEPTION 'only a content owner changes questionnaires' USING ERRCODE = '42501';
              END IF;
              problem := config.questionnaire_schema_problem(p_schema);
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'questionnaire schema: %', problem USING ERRCODE = '22023';
              END IF;
              PERFORM 1 FROM config.questionnaires q WHERE q.id = p_questionnaire FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such questionnaire' USING ERRCODE = 'P0002';
              END IF;

              UPDATE config.questionnaire_versions SET schema = p_schema, saved_by = actor, saved_at = now()
              WHERE questionnaire_id = p_questionnaire AND status = 'draft'
              RETURNING id, version INTO v, num;
              IF v IS NULL THEN
                SELECT max(version) + 1 INTO num FROM config.questionnaire_versions WHERE questionnaire_id = p_questionnaire;
                INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by)
                VALUES (p_questionnaire, num, p_schema, actor) RETURNING id INTO v;
              END IF;

              PERFORM audit.append('staff', actor, 'content_owner', 'config.questionnaire_draft_saved', NULL,
                'config.questionnaires:' || p_questionnaire::text, jsonb_build_object('version_id', v, 'version', num), p_source_ip);
              RETURN v;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.save_questionnaire_draft(uuid, jsonb, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.save_questionnaire_draft(uuid, jsonb, inet) TO gms_staff',

            // Publish the draft and retire the version it replaces.
            <<<'SQL'
            CREATE FUNCTION config.publish_questionnaire(p_questionnaire uuid, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              v uuid;
              num integer;
              old uuid;
            BEGIN
              IF actor IS NULL OR NOT directory.staff_acts_as('content_owner') THEN
                RAISE EXCEPTION 'only a content owner publishes questionnaires' USING ERRCODE = '42501';
              END IF;
              PERFORM 1 FROM config.questionnaires q WHERE q.id = p_questionnaire FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such questionnaire' USING ERRCODE = 'P0002';
              END IF;
              SELECT id, version INTO v, num FROM config.questionnaire_versions
              WHERE questionnaire_id = p_questionnaire AND status = 'draft';
              IF v IS NULL THEN
                RAISE EXCEPTION 'there is no draft to publish' USING ERRCODE = '55000';
              END IF;

              UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now()
              WHERE questionnaire_id = p_questionnaire AND status = 'published'
              RETURNING id INTO old;
              UPDATE config.questionnaire_versions SET status = 'published', published_by = actor, published_at = now()
              WHERE id = v;

              PERFORM audit.append('staff', actor, 'content_owner', 'config.questionnaire_published', NULL,
                'config.questionnaires:' || p_questionnaire::text,
                jsonb_build_object('version_id', v, 'version', num, 'retired_version_id', old), p_source_ip);
              RETURN v;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.publish_questionnaire(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.publish_questionnaire(uuid, inet) TO gms_staff',

            // The questionnaire a category asks.
            'ALTER TABLE config.categories ADD COLUMN questionnaire_id uuid REFERENCES config.questionnaires (id)',
            'GRANT INSERT (questionnaire_id), UPDATE (questionnaire_id) ON config.categories TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION citizen.category_questionnaire(p_category uuid)
            RETURNS TABLE (version_id uuid, schema jsonb)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT v.id, v.schema
              FROM config.categories c
              JOIN config.questionnaire_versions v ON v.questionnaire_id = c.questionnaire_id AND v.status = 'published'
              WHERE c.id = p_category
                AND EXISTS (SELECT 1 FROM citizen.categories('{}') t WHERE t.id = c.id)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.category_questionnaire(uuid) IS 'D04/A08: the published questionnaire version for an active category, if it has one (Q95).'",
            'REVOKE EXECUTE ON FUNCTION citizen.category_questionnaire(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.category_questionnaire(uuid) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.category_questionnaire(uuid)',
            'ALTER TABLE config.categories DROP COLUMN questionnaire_id',
            'DROP FUNCTION config.publish_questionnaire(uuid, inet)',
            'DROP FUNCTION config.save_questionnaire_draft(uuid, jsonb, inet)',
            'DROP FUNCTION config.create_questionnaire(text, text, jsonb, inet)',
            'DROP TABLE config.questionnaire_versions',
            'DROP TABLE config.questionnaires',
            'DROP FUNCTION config.keep_published_questionnaire()',
            'DROP FUNCTION config.questionnaire_schema_problem(jsonb)',
        ]);
    }
};
