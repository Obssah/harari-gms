<?php

use App\Database\OwnerMigration;

/*
| Channel settings (issue #268; staff-console-map.md D16; notifications.md
| §2, §7; ADR-0016; Q100). Module M5/M11, Lane 1.
|
| - config.channel_settings: one row per outside channel that exists, SMS
|   and email. Telegram stays off (ADR-0016) and there is no USSD, so they
|   have no row.
| - config.set_channel_paused: an administrator pauses a channel with a
|   reason, at once and without a step-up, as in an aggregator outage;
|   resuming needs a fresh step-up. While a channel is paused the senders
|   claim nothing on it and its notices wait (config.channel_paused).
| - config.set_sms_sender: an administrator sets the SMS sender ID and
|   short code with a reason and a fresh step-up. The aggregator adapter
|   reads them once it is chosen (Q13).
| - Each change is kept with its reason and is on the audit chain.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $senderId = "CHECK (sms_sender_id ~ '^[A-Za-z0-9 ]{3,11}$' AND sms_sender_id ~ '[A-Za-z]' AND sms_sender_id = btrim(sms_sender_id))";
        $shortCode = "CHECK (sms_short_code ~ '^[0-9]{3,6}$')";

        $this->run([
            <<<SQL
            CREATE TABLE config.channel_settings (
                channel text PRIMARY KEY CHECK (channel IN ('sms', 'email')),
                paused boolean NOT NULL DEFAULT false,
                sms_sender_id text {$senderId},
                sms_short_code text {$shortCode},
                changed_by uuid REFERENCES access.staff_users (id),
                changed_at timestamptz,
                CONSTRAINT channel_settings_sms_only CHECK (channel = 'sms' OR (sms_sender_id IS NULL AND sms_short_code IS NULL)),
                CONSTRAINT channel_settings_change_named CHECK ((changed_by IS NULL) = (changed_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE config.channel_settings IS 'D16: the outside channels that exist, SMS and email; Telegram stays off (ADR-0016) and there is no USSD (Q100).'",
            "INSERT INTO config.channel_settings (channel) VALUES ('sms'), ('email')",

            <<<SQL
            CREATE TABLE config.channel_setting_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                channel text NOT NULL REFERENCES config.channel_settings (channel),
                change text NOT NULL CHECK (change IN ('paused', 'resumed', 'sms_sender')),
                sms_sender_id text {$senderId},
                sms_short_code text {$shortCode},
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_at timestamptz NOT NULL,
                step_up_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT channel_setting_changes_step_up CHECK ((change = 'paused') = (step_up_id IS NULL)),
                CONSTRAINT channel_setting_changes_sender_on_sms CHECK (
                  (change = 'sms_sender' AND channel = 'sms') OR (change <> 'sms_sender' AND sms_sender_id IS NULL AND sms_short_code IS NULL))
            )
            SQL,
            "COMMENT ON TABLE config.channel_setting_changes IS 'D16: each change of a channel setting, with who, when and why (Q100).'",
            'CREATE INDEX channel_setting_changes_channel_idx ON config.channel_setting_changes (channel, changed_at DESC)',

            'ALTER TABLE config.channel_settings ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.channel_setting_changes ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON config.channel_settings FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY administrators_read ON config.channel_setting_changes FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON config.channel_settings TO gms_staff, gms_worker',
            'GRANT SELECT ON config.channel_setting_changes TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.channel_paused(p_channel text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce((SELECT c.paused FROM config.channel_settings c WHERE c.channel = p_channel), false)
            $$
            SQL,
            "COMMENT ON FUNCTION config.channel_paused(text) IS 'D16: whether an administrator has paused the channel; its notices and staff alerts wait (Q100).'",
            'REVOKE EXECUTE ON FUNCTION config.channel_paused(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.channel_paused(text) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION config.set_channel_paused(p_channel text, p_paused boolean, p_reason text, p_source_ip inet) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              setting config.channel_settings;
              grant_id uuid;
              now_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator pauses or resumes a channel' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_paused IS NULL THEN
                RAISE EXCEPTION 'paused or not' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              SELECT * INTO setting FROM config.channel_settings c WHERE c.channel = p_channel FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such channel' USING ERRCODE = 'no_data_found';
              END IF;
              IF setting.paused = p_paused THEN
                RETURN false;
              END IF;

              IF NOT p_paused THEN
                grant_id := access.use_step_up('config.channel_resume', NULL);
              END IF;

              UPDATE config.channel_settings SET paused = p_paused, changed_by = actor, changed_at = now_at WHERE channel = setting.channel;
              INSERT INTO config.channel_setting_changes (channel, change, reason, changed_by, changed_at, step_up_id)
              VALUES (setting.channel, CASE WHEN p_paused THEN 'paused' ELSE 'resumed' END, btrim(p_reason), actor, now_at, grant_id);

              PERFORM audit.append('staff', actor, 'administrator',
                CASE WHEN p_paused THEN 'config.channel_paused' ELSE 'config.channel_resumed' END, NULL,
                'config.channel_settings:' || setting.channel, jsonb_build_object('channel', setting.channel), p_source_ip);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.set_channel_paused(text, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.set_channel_paused(text, boolean, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.set_sms_sender(p_sender_id text, p_short_code text, p_reason text, p_source_ip inet) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              setting config.channel_settings;
              sender text := nullif(btrim(p_sender_id), '');
              code text := nullif(btrim(p_short_code), '');
              grant_id uuid;
              now_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator sets the SMS sender' USING ERRCODE = 'insufficient_privilege';
              END IF;
              SELECT * INTO setting FROM config.channel_settings c WHERE c.channel = 'sms' FOR UPDATE;
              IF setting.sms_sender_id IS NOT DISTINCT FROM sender AND setting.sms_short_code IS NOT DISTINCT FROM code THEN
                RETURN false;
              END IF;

              grant_id := access.use_step_up('config.channel_sms_sender', NULL);

              UPDATE config.channel_settings SET sms_sender_id = sender, sms_short_code = code, changed_by = actor, changed_at = now_at
              WHERE channel = 'sms';
              INSERT INTO config.channel_setting_changes (channel, change, sms_sender_id, sms_short_code, reason, changed_by, changed_at, step_up_id)
              VALUES ('sms', 'sms_sender', sender, code, btrim(p_reason), actor, now_at, grant_id);

              PERFORM audit.append('staff', actor, 'administrator', 'config.channel_sms_sender_changed', NULL,
                'config.channel_settings:sms', jsonb_build_object('sender_id', sender, 'short_code', code), p_source_ip);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION config.set_sms_sender(text, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.set_sms_sender(text, text, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION config.set_sms_sender(text, text, text, inet)',
            'DROP FUNCTION config.set_channel_paused(text, boolean, text, inet)',
            'DROP FUNCTION config.channel_paused(text)',
            'DROP TABLE config.channel_setting_changes',
            'DROP TABLE config.channel_settings',
        ]);
    }
};
