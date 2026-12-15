<?php

use App\Database\OwnerMigration;

/*
| Text messages coming in, part a (ADR-0036 point 2; issue #1010).
|
| - The D13 flag channel.sms_inbound, off and not locked: an administrator
|   turns it on, with a reason and a fresh step-up, once the short code and
|   the aggregator exist (Q13, Q13a) and Q281 is settled.
| - citizen.feature_enabled also answers for channel.sms_inbound, because
|   the aggregator's webhook runs on the citizen site and is a 404 while
|   the flag is off. Every other channel.* flag stays off there, as
|   before; the rest of the function is as 2026_12_10_008000 made it.
| - down() puts that function back and removes the flag if it was never
|   changed.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "INSERT INTO config.feature_flags (key, locked) VALUES ('channel.sms_inbound', false)",

            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.feature_enabled(p_key text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT (p_key ~ '^(locale|intake|citizen|public)\.' OR p_key = 'channel.sms_inbound')
                AND config.feature_enabled(p_key)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.feature_enabled(text) IS 'D13: the flags the citizen site asks about (locale, intake, citizen and public ones, and channel.sms_inbound for the SMS webhook, ADR-0036); any other is off here (Q93).'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION citizen.feature_enabled(p_key text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT p_key ~ '^(locale|intake|citizen|public)\.' AND config.feature_enabled(p_key)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.feature_enabled(text) IS 'D13: the flags the citizen site asks about (locale, intake, citizen and public ones); any other is off here (Q93).'",
            "DELETE FROM config.feature_flags f WHERE f.key = 'channel.sms_inbound' AND NOT EXISTS (SELECT 1 FROM config.feature_flag_changes c WHERE c.key = f.key)",
        ]);
    }
};
