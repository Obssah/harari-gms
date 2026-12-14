<?php

use App\Database\OwnerMigration;

/*
| The officials a filer may name (screen A09; ADR-0035 part b; issue #948),
| so the app can offer them by office, as the website does:
|
| - citizen.listed_officials(locales): each official an administrator has
|   listed for filers (directory.officials.shown_to_citizens), who is
|   active, in an active position, unit and office, with the office, the
|   display name and the position title, the title in the first language
|   of the chain with an approved translation, else English. By office
|   code, then the most senior position first, then name. Nothing else
|   about an official is given: no staff account, no unit, no rank. The
|   same test as intake.listed_official, so the list and the check at
|   filing agree. It reads only.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.listed_officials(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (id uuid, office_id uuid, display_name text, position_title text, position_title_lang text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT o.id, f.id, o.display_name, t.text, t.lang
              FROM directory.officials o
              JOIN directory.positions pos ON pos.id = o.position_id
              JOIN directory.units u ON u.id = pos.unit_id
              JOIN directory.offices f ON f.id = u.office_id
              CROSS JOIN LATERAL config.translated('directory.positions', pos.id, 'title', pos.title, p_locales) t
              WHERE o.active AND o.shown_to_citizens AND pos.active AND u.active AND f.active
              ORDER BY f.code, pos.rank DESC, o.display_name, o.id
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.listed_officials(text[]) IS 'A09: the officials listed for filers, by office, with translated position titles (ADR-0035).'",
            'REVOKE EXECUTE ON FUNCTION citizen.listed_officials(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.listed_officials(text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.listed_officials(text[])',
        ]);
    }
};
