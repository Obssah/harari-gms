<?php

use App\Database\OwnerMigration;

/*
| The office the filer named, on the tracked case (screen A09; ADR-0035
| part c3; issue #954; Q279):
|
| - citizen.case_named_office(case, proof, locales): for the holder of the
|   case's proof, the office named at filing (the case's party added by the
|   citizen), its name in the first language of the chain with an approved
|   translation, else English, and whether an official named with it is
|   still kept out of the case (named, and the party not removed). Never
|   the official's name, the note about them, or a party staff added. No
|   row when the filer named no office. An unknown case and a proof that
|   does not open it raise 'no such case' alike. It reads only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.case_named_office(p_case_id uuid, p_proof text, p_locales text[] DEFAULT '{}')
            RETURNS TABLE (name text, name_lang text, official_excluded boolean)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN QUERY
                SELECT t.text, t.lang, (p.official_id IS NOT NULL AND p.removed_at IS NULL)
                FROM cases.case_parties p
                JOIN directory.offices o ON o.id = p.office_id
                CROSS JOIN LATERAL config.translated('directory.offices', o.id, 'name', o.name, p_locales) t
                WHERE p.case_id = p_case_id AND p.added_by_citizen
                ORDER BY p.added_at, p.id
                LIMIT 1;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.case_named_office(uuid, text, text[]) IS 'A09: the office the filer named, translated, and whether the official named is kept out; never the official (ADR-0035).'",
            'REVOKE EXECUTE ON FUNCTION citizen.case_named_office(uuid, text, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_named_office(uuid, text, text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_named_office(uuid, text, text[])',
        ]);
    }
};
