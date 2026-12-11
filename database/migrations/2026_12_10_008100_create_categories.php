<?php

use App\Database\OwnerMigration;

/*
| Categories, a translated tree (issue #254; staff-console-map.md D03;
| screen-index.md A07, D03; data-model.md §3.6; i18n.md §3.1; Q94). Module
| M11, Lane 1.
|
| - config.categories: a tree of at most three levels. Each category has a
|   stable key (language-neutral, never changed once made), an English
|   name, a default routing office and default sensitivity, a sort order
|   and an active flag. Staff and the worker read it; a content owner in
|   force adds and changes it, and every change is on the audit chain.
| - Category names join the reference-translation allow-list (issue #100):
|   translators and language reviewers translate them like directory
|   names, and a renamed category's translations wait to be checked again.
| - citizen.categories(locales): the active tree for the citizen site's
|   category step (A07). A category shows only when it and every category
|   above it are active; each name comes in the first locale of the chain
|   with an approved, current translation, else in English.
| - What waits (Q94): the questionnaire link (D04), foreign keys from
|   cases.cases and sla.sla_policies, and checks at filing that the
|   category is active and has no children.
*/

return new class extends OwnerMigration
{
    /** The allow-list before this migration (issue #100). */
    private const FIELDS_BEFORE = [
        'directory.woredas' => ['name'],
        'directory.kebeles' => ['name'],
        'directory.offices' => ['name'],
        'directory.units' => ['name'],
        'directory.positions' => ['title'],
        'directory.referral_destinations' => ['name', 'hours'],
    ];

    private const FIELDS_AFTER = self::FIELDS_BEFORE + [
        'config.categories' => ['name'],
    ];

    /**
     * @param  array<string, list<string>>  $fields
     * @return list<string>
     */
    private function allowList(array $fields): array
    {
        $pairs = [];
        foreach ($fields as $table => $names) {
            foreach ($names as $field) {
                $pairs[] = "('{$table}', '{$field}')";
            }
        }
        $pairs = implode(', ', $pairs);

        return [
            <<<SQL
            CREATE OR REPLACE FUNCTION config.reference_fields() RETURNS TABLE (entity_table text, field text)
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$ VALUES {$pairs} \$\$
            SQL,
            'ALTER TABLE config.reference_translations DROP CONSTRAINT reference_translations_field_allowed',
            "ALTER TABLE config.reference_translations ADD CONSTRAINT reference_translations_field_allowed CHECK ((entity_table, field) IN ({$pairs}))",
        ];
    }

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE config.categories (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL UNIQUE CHECK (key ~ '^[a-z][a-z0-9_]{1,62}$'),
                parent_id uuid REFERENCES config.categories (id),
                name text NOT NULL CHECK (name = btrim(name) AND char_length(name) BETWEEN 2 AND 160),
                routing_office_id uuid REFERENCES directory.offices (id),
                default_sensitivity text NOT NULL DEFAULT 'normal'
                    CHECK (default_sensitivity IN ('normal', 'sensitive', 'sea_sh', 'senior_official')),
                sort_order integer NOT NULL DEFAULT 0 CHECK (sort_order BETWEEN 0 AND 9999),
                active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT categories_not_own_parent CHECK (parent_id <> id)
            )
            SQL,
            "COMMENT ON TABLE config.categories IS 'D03: the category tree, at most three levels, with stable keys; names are translated in config.reference_translations (Q94).'",
            'CREATE INDEX categories_parent_id_idx ON config.categories (parent_id)',

            // No cycles, at most three levels, the key never changes, and a
            // default routing office must be active when it is set.
            <<<'SQL'
            CREATE FUNCTION config.check_category() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              above integer;
              below integer;
            BEGIN
              IF TG_OP = 'UPDATE' AND NEW.key IS DISTINCT FROM OLD.key THEN
                RAISE EXCEPTION 'a category key never changes' USING ERRCODE = '23514';
              END IF;
              IF NEW.routing_office_id IS NOT NULL
                 AND (TG_OP = 'INSERT' OR NEW.routing_office_id IS DISTINCT FROM OLD.routing_office_id)
                 AND NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = NEW.routing_office_id AND o.active) THEN
                RAISE EXCEPTION 'the default routing office must be active' USING ERRCODE = '23514';
              END IF;

              IF TG_OP = 'INSERT' OR NEW.parent_id IS DISTINCT FROM OLD.parent_id THEN
                WITH RECURSIVE up(id, depth) AS (
                  SELECT NEW.parent_id, 1 WHERE NEW.parent_id IS NOT NULL
                  UNION ALL
                  SELECT c.parent_id, up.depth + 1
                  FROM config.categories c JOIN up ON c.id = up.id
                  WHERE c.parent_id IS NOT NULL AND up.depth < 10
                )
                SELECT count(*) INTO above FROM up;
                IF EXISTS (
                  WITH RECURSIVE up(id, depth) AS (
                    SELECT NEW.parent_id, 1 WHERE NEW.parent_id IS NOT NULL
                    UNION ALL
                    SELECT c.parent_id, up.depth + 1
                    FROM config.categories c JOIN up ON c.id = up.id
                    WHERE c.parent_id IS NOT NULL AND up.depth < 10
                  )
                  SELECT 1 FROM up WHERE up.id = NEW.id
                ) THEN
                  RAISE EXCEPTION 'a category cannot sit under itself' USING ERRCODE = '23514';
                END IF;

                WITH RECURSIVE down(id, depth) AS (
                  SELECT c.id, 1 FROM config.categories c WHERE c.parent_id = NEW.id
                  UNION ALL
                  SELECT c.id, down.depth + 1
                  FROM config.categories c JOIN down ON c.parent_id = down.id
                  WHERE down.depth < 10
                )
                SELECT coalesce(max(depth), 0) INTO below FROM down;
                IF above + 1 + below > 3 THEN
                  RAISE EXCEPTION 'categories go at most three levels deep' USING ERRCODE = '23514';
                END IF;
              END IF;

              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER categories_check BEFORE INSERT OR UPDATE ON config.categories FOR EACH ROW EXECUTE FUNCTION config.check_category()',
            'CREATE TRIGGER categories_touch BEFORE UPDATE ON config.categories FOR EACH ROW EXECUTE FUNCTION directory.touch()',

            // One audit event per insert or real change.
            <<<'SQL'
            CREATE FUNCTION config.audit_category_change() RETURNS trigger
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
                changes := n - 'id' - 'created_at' - 'updated_at';
              END IF;

              PERFORM audit.append(
                CASE WHEN staff IS NULL THEN 'system' ELSE 'staff' END,
                staff,
                CASE WHEN staff IS NULL THEN NULL ELSE 'content_owner' END,
                CASE TG_OP WHEN 'INSERT' THEN 'config.category_created' ELSE 'config.category_updated' END,
                NULL,
                'config.categories:' || NEW.id::text,
                jsonb_build_object('changes', changes),
                NULL);
              RETURN NULL;
            END
            $$
            SQL,
            'CREATE TRIGGER categories_audit AFTER INSERT OR UPDATE ON config.categories FOR EACH ROW EXECUTE FUNCTION config.audit_category_change()',

            'ALTER TABLE config.categories ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.categories FOR SELECT TO gms_staff, gms_worker USING (true)',
            "CREATE POLICY content_owner_inserts ON config.categories FOR INSERT TO gms_staff WITH CHECK (directory.staff_acts_as('content_owner'))",
            "CREATE POLICY content_owner_updates ON config.categories FOR UPDATE TO gms_staff USING (directory.staff_acts_as('content_owner')) WITH CHECK (directory.staff_acts_as('content_owner'))",
            'GRANT SELECT ON config.categories TO gms_staff, gms_worker',
            'GRANT INSERT (key, parent_id, name, routing_office_id, default_sensitivity, sort_order, active) ON config.categories TO gms_staff',
            'GRANT UPDATE (parent_id, name, routing_office_id, default_sensitivity, sort_order, active) ON config.categories TO gms_staff',

            ...$this->allowList(self::FIELDS_AFTER),

            <<<'SQL'
            CREATE FUNCTION citizen.categories(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (id uuid, key text, parent_id uuid, depth integer, name text, name_lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH RECURSIVE tree(id, key, parent_id, name, depth, path) AS (
                SELECT c.id, c.key, c.parent_id, c.name, 1, ARRAY[lpad(c.sort_order::text, 4, '0') || c.key]
                FROM config.categories c
                WHERE c.parent_id IS NULL AND c.active
                UNION ALL
                SELECT c.id, c.key, c.parent_id, c.name, tree.depth + 1, tree.path || (lpad(c.sort_order::text, 4, '0') || c.key)
                FROM config.categories c JOIN tree ON c.parent_id = tree.id
                WHERE c.active AND tree.depth < 3
              )
              SELECT t.id, t.key, t.parent_id, t.depth, n.text, n.lang
              FROM tree t
              CROSS JOIN LATERAL config.translated('config.categories', t.id, 'name', t.name, p_locales) n
              ORDER BY t.path
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.categories(text[]) IS 'D03/A07: the active category tree, in tree order, each name in the first locale with an approved current translation, else English (Q94).'",
            'REVOKE EXECUTE ON FUNCTION citizen.categories(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.categories(text[]) TO gms_citizen',

            // For the D03 list: where a category name stands in a language.
            <<<'SQL'
            CREATE FUNCTION config.category_translation_state(p_id uuid, p_english text, p_locale text) RETURNS text
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce((
                SELECT CASE WHEN r.status = 'draft' THEN 'draft'
                            WHEN r.source_text = p_english THEN 'approved'
                            ELSE 'stale' END
                FROM config.reference_translations r
                WHERE r.entity_table = 'config.categories' AND r.entity_id = p_id AND r.field = 'name' AND r.locale = p_locale
              ), 'missing')
            $$
            SQL,
            "COMMENT ON FUNCTION config.category_translation_state(uuid, text, text) IS 'D03: approved, draft, stale (approved for an English since changed) or missing (Q94).'",
            'REVOKE EXECUTE ON FUNCTION config.category_translation_state(uuid, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.category_translation_state(uuid, text, text) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.category_translation_state(uuid, text, text)',
            'DROP FUNCTION citizen.categories(text[])',
            "DELETE FROM config.reference_translations WHERE entity_table = 'config.categories'",
            ...$this->allowList(self::FIELDS_BEFORE),
            'DROP TABLE config.categories',
            'DROP FUNCTION config.audit_category_change()',
            'DROP FUNCTION config.check_category()',
        ]);
    }
};
