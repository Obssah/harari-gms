<?php

use App\Database\OwnerMigration;

/*
| Categories, linked (issue #262; staff-console-map.md D03; screen-index.md
| A07; data-model.md §3.3, §3.6; Q94 "What waits"; Q98). Module M11, Lane 1.
|
| - cases.cases.category_id and sla.sla_policies.category_id are foreign
|   keys to config.categories. Categories are never deleted (Q94), so
|   nothing cascades.
| - A case is filed on, or moved to, a category the citizen site offers:
|   it and every category above it are active, and it has no active child.
|   An unknown category is refused by the foreign key (23503); a closed
|   one or one with active children by trigger check_case_category
|   (23514, the reason starting "category:"). A case keeps its category
|   when the category is closed later.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            ALTER TABLE cases.cases
                ADD CONSTRAINT cases_category_id_fkey FOREIGN KEY (category_id) REFERENCES config.categories (id)
            SQL,
            'CREATE INDEX cases_category_id_idx ON cases.cases (category_id)',
            <<<'SQL'
            ALTER TABLE sla.sla_policies
                ADD CONSTRAINT sla_policies_category_id_fkey FOREIGN KEY (category_id) REFERENCES config.categories (id)
            SQL,
            "COMMENT ON TABLE sla.sla_policies IS 'category_id NULL is the region''s default (sla-escalation.md §2.4); otherwise a category in config.categories (Q98).'",

            // The problem with filing a case on a category, or NULL.
            <<<'SQL'
            CREATE FUNCTION config.category_filing_problem(p_category uuid) RETURNS text
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              WITH RECURSIVE up(id, parent_id, active, depth) AS (
                SELECT c.id, c.parent_id, c.active, 1 FROM config.categories c WHERE c.id = p_category
                UNION ALL
                SELECT c.id, c.parent_id, c.active, up.depth + 1
                FROM config.categories c JOIN up ON c.id = up.parent_id
                WHERE up.depth < 10
              )
              SELECT CASE
                WHEN NOT EXISTS (SELECT 1 FROM up) THEN NULL
                WHEN EXISTS (SELECT 1 FROM up WHERE NOT up.active) THEN 'this category is no longer offered'
                WHEN EXISTS (SELECT 1 FROM config.categories c WHERE c.parent_id = p_category AND c.active)
                  THEN 'choose a category under this one'
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.category_filing_problem(uuid) IS 'D03: NULL when a case may be filed on the category (or it is unknown, which the foreign key refuses), else why not (Q98).'",
            'REVOKE EXECUTE ON FUNCTION config.category_filing_problem(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION cases.check_case_category() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              problem text;
            BEGIN
              IF NEW.category_id IS NULL OR (TG_OP = 'UPDATE' AND NEW.category_id IS NOT DISTINCT FROM OLD.category_id) THEN
                RETURN NEW;
              END IF;
              problem := config.category_filing_problem(NEW.category_id);
              IF problem IS NOT NULL THEN
                RAISE EXCEPTION 'category: %', problem USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.check_case_category() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER check_case_category
            BEFORE INSERT OR UPDATE OF category_id ON cases.cases
            FOR EACH ROW EXECUTE FUNCTION cases.check_case_category()
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER check_case_category ON cases.cases',
            'DROP FUNCTION cases.check_case_category()',
            'DROP FUNCTION config.category_filing_problem(uuid)',
            "COMMENT ON TABLE sla.sla_policies IS 'category_id NULL is the region''s default (sla-escalation.md §2.4). No foreign key until the category table lands.'",
            'ALTER TABLE sla.sla_policies DROP CONSTRAINT sla_policies_category_id_fkey',
            'DROP INDEX cases.cases_category_id_idx',
            'ALTER TABLE cases.cases DROP CONSTRAINT cases_category_id_fkey',
        ]);
    }
};
