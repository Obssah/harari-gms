<?php

use App\Database\OwnerMigration;

/*
| STOP by text (ADR-0036 point 3; notifications.md §4; part b3; issue
| #1016; Q291).
|
| - messaging.sms_stops: the numbers that sent STOP, each only as a keyed
|   hash (HMAC key sms-stop, held by the citizen site and the sender),
|   with when. The number itself is never kept.
| - citizen.stop_sms(hash), for gms_citizen: only while the D13 flag
|   channel.sms_inbound is on. A second STOP moves the time on.
| - messaging.apply_sms_stop(case, hash), for gms_worker: the sender hashes
|   the number it opened for an SMS notice. If that number stopped after the
|   case's notice choices were last set, SMS comes off the case's choices
|   (the time they were set stays), the next claim cancels the notice, and
|   the case's audit trail says so. Choosing SMS again on the website
|   (A26) sets the choices anew, so the stop no longer applies to them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE messaging.sms_stops (
                number_hash text PRIMARY KEY CHECK (number_hash ~ '^[A-Za-z0-9:+/=._-]{32,200}$'),
                stopped_at timestamptz NOT NULL DEFAULT clock_timestamp()
            )
            SQL,
            "COMMENT ON TABLE messaging.sms_stops IS 'Numbers that replied STOP, as a keyed hash only (ADR-0036 point 3; Q291).'",
            'ALTER TABLE messaging.sms_stops ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE messaging.sms_stops FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION citizen.stop_sms(p_number_hash text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NOT config.feature_enabled('channel.sms_inbound') THEN
                RAISE EXCEPTION 'text messages are not taken now' USING ERRCODE = 'feature_not_supported';
              END IF;
              INSERT INTO messaging.sms_stops (number_hash) VALUES (p_number_hash)
              ON CONFLICT (number_hash) DO UPDATE SET stopped_at = clock_timestamp();
              PERFORM audit.append('citizen', NULL, NULL, 'sms.stopped', NULL, NULL, '{}'::jsonb, NULL);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.stop_sms(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.stop_sms(text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION messaging.apply_sms_stop(p_case uuid, p_number_hash text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE messaging.notice_preferences p
              SET channels = array_remove(p.channels, 'sms')
              FROM messaging.sms_stops s
              WHERE p.case_id = p_case AND 'sms' = ANY (p.channels)
                AND s.number_hash = p_number_hash AND s.stopped_at > p.updated_at;
              IF NOT FOUND THEN
                RETURN false;
              END IF;
              PERFORM audit.append('system', NULL, NULL, 'notice.sms_stopped', p_case,
                'messaging.notice_preferences:' || p_case::text, '{}'::jsonb, NULL);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.apply_sms_stop(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.apply_sms_stop(uuid, text) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.apply_sms_stop(uuid, text)',
            'DROP FUNCTION citizen.stop_sms(text)',
            'DROP TABLE messaging.sms_stops',
        ]);
    }
};
