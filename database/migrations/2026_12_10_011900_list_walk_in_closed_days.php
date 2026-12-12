<?php

use App\Database\OwnerMigration;

/*
| The public holidays on which the walk-in desks are shut (issue #354;
| screen-index.md A29; Q135, Q137). Module M2, Lane 1.
|
| - citizen.walk_in_closed_days(), for gms_citizen: the confirmed public
|   holidays from today to 30 days ahead (Addis Ababa days), from the SLA
|   holiday calendar (sla.holiday_dates), soonest first. Dates only: the
|   holidays' names have no translations yet.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.walk_in_closed_days() RETURNS SETOF date
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT d FROM sla.holiday_dates(sla.local_today(), sla.local_today() + 30) d
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.walk_in_closed_days() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.walk_in_closed_days() TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.walk_in_closed_days()',
        ]);
    }
};
