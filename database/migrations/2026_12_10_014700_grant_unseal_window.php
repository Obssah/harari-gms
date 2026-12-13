<?php

use App\Database\OwnerMigration;

/*
| The unseal page shows until when an approved request may be read
| (screen C12; issue #544; threat-model.md §6.4). Module M2, Lane 1.
|
| - gms_staff may call identity.unseal_window(), the 24 hours an approval
|   stays open, so the page reads the same figure identity.unseal_read
|   checks. It returns a constant and reads no table.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run(['GRANT EXECUTE ON FUNCTION identity.unseal_window() TO gms_staff']);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run(['REVOKE EXECUTE ON FUNCTION identity.unseal_window() FROM gms_staff']);
    }
};
