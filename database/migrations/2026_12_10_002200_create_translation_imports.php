<?php

use App\Database\OwnerMigration;

/*
| The record of each translator-kit import (issue #94; i18n.md §4.2;
| data-model.md §3.6). Module M11, Lane 2.
|
| - The import saves strings one by one through config.edit_ui_translation
|   (#92), so each lands as a draft with its own revision and audit event.
|   This table adds one row per import: who, which locale and format, and
|   the keys saved, unchanged, rejected (with the reason), warned about
|   and unknown. Key names and reason codes only, never the texts.
| - Only a translator or language reviewer for the locale records an
|   import, through config.record_translation_import, which also writes
|   translation.imported. Staff and the worker read the rows; nobody
|   changes or deletes them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE config.translation_imports (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am')),
                format text NOT NULL CHECK (format IN ('xliff', 'xlsx', 'csv', 'json')),
                imported_by uuid NOT NULL REFERENCES access.staff_users (id),
                saved integer NOT NULL CHECK (saved >= 0),
                unchanged integer NOT NULL CHECK (unchanged >= 0),
                rejected integer NOT NULL CHECK (rejected >= 0),
                warned integer NOT NULL CHECK (warned >= 0),
                unknown integer NOT NULL CHECK (unknown >= 0),
                report jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL,
            "COMMENT ON COLUMN config.translation_imports.report IS 'Key names and reason codes only: saved, unchanged, unknown (arrays of keys), rejected (key → reason), warnings (key → reasons).'",
            'CREATE INDEX translation_imports_imported_by_idx ON config.translation_imports (imported_by)',

            <<<'SQL'
            CREATE FUNCTION config.record_translation_import(p_locale text, p_format text, p_report jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text;
              r config.translation_imports;
            BEGIN
              IF actor IS NOT NULL AND config.staff_acts_for_locale('translator', p_locale) THEN
                actor_role := 'translator';
              ELSIF actor IS NOT NULL AND config.staff_acts_for_locale('language_reviewer', p_locale) THEN
                actor_role := 'language_reviewer';
              ELSE
                RAISE EXCEPTION 'only a translator or language reviewer for % imports its strings', coalesce(p_locale, '?')
                  USING ERRCODE = '42501';
              END IF;

              IF p_report IS NULL
                 OR jsonb_typeof(p_report -> 'saved') IS DISTINCT FROM 'array'
                 OR jsonb_typeof(p_report -> 'unchanged') IS DISTINCT FROM 'array'
                 OR jsonb_typeof(p_report -> 'unknown') IS DISTINCT FROM 'array'
                 OR jsonb_typeof(p_report -> 'rejected') IS DISTINCT FROM 'object'
                 OR jsonb_typeof(p_report -> 'warnings') IS DISTINCT FROM 'object'
                 OR EXISTS (SELECT 1 FROM jsonb_object_keys(p_report) k WHERE k NOT IN ('saved', 'unchanged', 'unknown', 'rejected', 'warnings')) THEN
                RAISE EXCEPTION 'an import report has exactly saved, unchanged, unknown, rejected and warnings'
                  USING ERRCODE = '22023';
              END IF;

              INSERT INTO config.translation_imports
                (locale, format, imported_by, saved, unchanged, rejected, warned, unknown, report)
              VALUES (p_locale, p_format, actor,
                jsonb_array_length(p_report -> 'saved'),
                jsonb_array_length(p_report -> 'unchanged'),
                (SELECT count(*) FROM jsonb_object_keys(p_report -> 'rejected')),
                (SELECT count(*) FROM jsonb_object_keys(p_report -> 'warnings')),
                jsonb_array_length(p_report -> 'unknown'),
                p_report)
              RETURNING * INTO r;

              PERFORM audit.append('staff', actor, actor_role, 'translation.imported', NULL,
                'config.translation_imports:' || r.id::text,
                jsonb_build_object('locale', r.locale, 'format', r.format, 'saved', r.saved,
                  'unchanged', r.unchanged, 'rejected', r.rejected, 'warned', r.warned, 'unknown', r.unknown),
                p_source_ip);

              RETURN r.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.record_translation_import(text, text, jsonb, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.record_translation_import(text, text, jsonb, inet) TO gms_staff',

            'ALTER TABLE config.translation_imports ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.translation_imports FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON config.translation_imports TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.record_translation_import(text, text, jsonb, inet)',
            'DROP TABLE config.translation_imports',
        ]);
    }
};
