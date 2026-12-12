<?php

use App\Database\OwnerMigration;

/*
| The staff site reads the holiday calendar (issue #414; D07). Module M5,
| Lane 1.
|
| HolidayCalendar::year (#287) shows each fixed holiday on its date in the
| year asked, with sla.gregorian_of, and marks past dates read-only with
| sla.local_today. Neither was granted to gms_staff, so the year view
| worked for the owner in tests and failed for staff. Both are plain date
| arithmetic over no table.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'GRANT EXECUTE ON FUNCTION sla.gregorian_of(integer, integer, integer) TO gms_staff',
            'GRANT EXECUTE ON FUNCTION sla.local_today() TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'REVOKE EXECUTE ON FUNCTION sla.local_today() FROM gms_staff',
            'REVOKE EXECUTE ON FUNCTION sla.gregorian_of(integer, integer, integer) FROM gms_staff',
        ]);
    }
};
