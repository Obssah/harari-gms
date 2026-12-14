<?php

use App\Database\OwnerMigration;

/*
| The offices a filer may name (screens A08, A09; issue #866; Q248), so an
| "office" question on the citizen site is a pick from a list, as the
| database checks it (an active office; Q97):
|
| - citizen.offices(locales): the active offices, each with its woreda
|   (none for a regional office), every name in the first language of the
|   chain with an approved translation, else English, by woreda code
|   (regional offices first) and office code. Offices are public: their
|   names are already shown on the walk-in page (Q135). It reads only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.offices(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (id uuid, code text, name text, name_lang text, woreda_id uuid, woreda_name text, woreda_name_lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT o.id, o.code, onm.text, onm.lang, w.id, wn.text, wn.lang
              FROM directory.offices o
              LEFT JOIN directory.woredas w ON w.id = o.woreda_id
              CROSS JOIN LATERAL config.translated('directory.offices', o.id, 'name', o.name, p_locales) onm
              CROSS JOIN LATERAL config.translated('directory.woredas', w.id, 'name', w.name, p_locales) wn
              WHERE o.active
              ORDER BY w.code NULLS FIRST, o.code
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.offices(text[]) IS 'A08/A09: the active offices a filer may name in an office question, with translated names (Q248).'",
            'REVOKE EXECUTE ON FUNCTION citizen.offices(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.offices(text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.offices(text[])',
        ]);
    }
};
