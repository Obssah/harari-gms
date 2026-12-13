<?php

use App\Database\OwnerMigration;

/*
| The case page shows when a clock change is waiting (screen C05; issue
| #538; sla-escalation.md §2.3; Q67). Module M3, Lane 1.
|
| - sla.policy_version_at(category, urgent, at) becomes callable by
|   gms_staff, so the page can tell whether a case still follows the
|   policy it was registered with after its category or urgent flag
|   changed: the same test sla.confirm_clock_change makes.
| - The function is SECURITY INVOKER and reads only sla.sla_policies and
|   sla.sla_policy_versions, which every staff member already reads. It
|   gives no access beyond that.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'GRANT EXECUTE ON FUNCTION sla.policy_version_at(uuid, boolean, timestamptz) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'REVOKE EXECUTE ON FUNCTION sla.policy_version_at(uuid, boolean, timestamptz) FROM gms_staff',
        ]);
    }
};
