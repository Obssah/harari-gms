<?php

use App\Database\OwnerMigration;

/*
| The citizen site follows the SMS pause (D16; issue #1108; Q100).
|
| - citizen.sms_open(): whether SMS is open, that is, not paused by an
|   administrator on the Channels page. The citizen site asks it before it
|   offers sign-in by a phone code, a receipt copy by SMS, or SMS for a
|   case's updates; while SMS is paused it offers none of them and refuses
|   them, so no citizen waits for a text that will not come. It reads only
|   the one flag, never the sender ID, the short code or who changed it.
| - down() removes it.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.sms_open() RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT NOT config.channel_paused('sms')
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.sms_open() IS 'D16: whether SMS is open (not paused by an administrator); the citizen site offers nothing by SMS while it is paused (issue #1108; Q100).'",
            'REVOKE EXECUTE ON FUNCTION citizen.sms_open() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sms_open() TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run(['DROP FUNCTION citizen.sms_open()']);
    }
};
