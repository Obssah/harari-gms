<?php

use App\Database\OwnerMigration;

/*
| Feature flags and AI kill switches (issue #252; staff-console-map.md
| D13; screen-index.md D13; data-model.md §3.6, §3.8; ADR-0012 rules 1
| and 5; ADR-0016; legal-and-standards.md LEG-12; Q93). Module M11/M9,
| Lane 1.
|
| - config.feature_flags: the product flags of screen D13, all off at
|   launch. A flag for a channel that sends data abroad is locked: it
|   stays off until a migration, after an ADR, a DPIA entry and counsel,
|   unlocks it (ADR-0016; LEG-12).
| - ai.capability_switches: one kill switch per AI capability and
|   language, all off until the sidecar is evaluated (ADR-0012 rule 1).
|   Harari never gets translation or transcription output (rule 5).
| - config.set_feature_flag, ai.set_capability_switch: an active
|   administrator changes them with a reason. Turning something on needs
|   a fresh step-up; turning it off never waits for one, so a kill switch
|   is one click. A switch can be turned off for every language at once.
|   Each change is kept with its reason and is on the audit chain.
| - config.feature_enabled, ai.capability_enabled, citizen.feature_enabled:
|   what the staff site, the worker and the citizen site ask (the citizen
|   site only about its own flags); an unknown flag or switch is off.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $key = "CHECK (key ~ '^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$')";
        $reason = 'CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000)';
        $capability = "CHECK (capability IN ('category', 'office', 'duplicate', 'spam', 'redaction', 'language_hint', 'translation', 'transcription'))";
        $locale = "CHECK (locale IN ('har', 'om', 'am', 'en'))";

        $this->run([
            <<<SQL
            CREATE TABLE config.feature_flags (
                key text PRIMARY KEY {$key},
                enabled boolean NOT NULL DEFAULT false,
                locked boolean NOT NULL DEFAULT false,
                changed_by uuid REFERENCES access.staff_users (id),
                changed_at timestamptz,
                CONSTRAINT feature_flags_locked_stays_off CHECK (NOT (locked AND enabled)),
                CONSTRAINT feature_flags_change_named CHECK ((changed_by IS NULL) = (changed_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE config.feature_flags IS 'D13: product flags, off at launch. A locked flag sends data abroad and is turned on only by a migration (ADR-0016; LEG-12; Q93).'",
            <<<'SQL'
            INSERT INTO config.feature_flags (key, locked) VALUES
              ('locale.so',                 false),
              ('intake.voice_notes',        false),
              ('citizen.fayda_sign_in',     false),
              ('public.statistics',         false),
              ('channel.telegram',          true),
              ('channel.push',              true),
              ('channel.foreign_email',     true),
              ('channel.foreign_sms',       true)
            SQL,
            <<<SQL
            CREATE TABLE config.feature_flag_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL REFERENCES config.feature_flags (key),
                enabled boolean NOT NULL,
                reason text NOT NULL {$reason},
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_at timestamptz NOT NULL,
                step_up_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT feature_flag_changes_step_up_to_enable CHECK (NOT enabled OR step_up_id IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE config.feature_flag_changes IS 'D13: each change of a flag, with who, when and why (Q93).'",
            'CREATE INDEX feature_flag_changes_key_idx ON config.feature_flag_changes (key, changed_at DESC)',

            <<<SQL
            CREATE TABLE ai.capability_switches (
                capability text NOT NULL {$capability},
                locale text NOT NULL {$locale},
                enabled boolean NOT NULL DEFAULT false,
                changed_by uuid REFERENCES access.staff_users (id),
                changed_at timestamptz,
                PRIMARY KEY (capability, locale),
                CONSTRAINT capability_switches_harari_human_only CHECK (NOT (enabled AND locale = 'har' AND capability IN ('translation', 'transcription'))),
                CONSTRAINT capability_switches_change_named CHECK ((changed_by IS NULL) = (changed_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE ai.capability_switches IS 'D13: one kill switch per AI capability and language, off until evaluated (ADR-0012 rule 1). Harari text goes to human translators only (rule 5; Q93).'",
            <<<'SQL'
            INSERT INTO ai.capability_switches (capability, locale)
            SELECT c, l
            FROM unnest(ARRAY['category', 'office', 'duplicate', 'spam', 'redaction', 'language_hint', 'translation', 'transcription']) AS c,
                 unnest(ARRAY['har', 'om', 'am', 'en']) AS l
            SQL,
            <<<SQL
            CREATE TABLE ai.capability_switch_changes (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                capability text NOT NULL {$capability},
                locale text {$locale},
                enabled boolean NOT NULL,
                reason text NOT NULL {$reason},
                changed_by uuid NOT NULL REFERENCES access.staff_users (id),
                changed_at timestamptz NOT NULL,
                step_up_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT capability_switch_changes_step_up_to_enable CHECK (NOT enabled OR step_up_id IS NOT NULL),
                CONSTRAINT capability_switch_changes_one_locale_to_enable CHECK (NOT enabled OR locale IS NOT NULL)
            )
            SQL,
            "COMMENT ON TABLE ai.capability_switch_changes IS 'D13: each change of a kill switch, with who, when and why; no locale means every language was turned off (Q93).'",
            'CREATE INDEX capability_switch_changes_capability_idx ON ai.capability_switch_changes (capability, changed_at DESC)',

            'ALTER TABLE config.feature_flags ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE config.feature_flag_changes ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE ai.capability_switches ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE ai.capability_switch_changes ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON config.feature_flags FOR SELECT TO gms_staff USING (true)',
            'CREATE POLICY staff_read ON ai.capability_switches FOR SELECT TO gms_staff USING (true)',
            'CREATE POLICY administrators_read ON config.feature_flag_changes FOR SELECT TO gms_staff USING (access.staff_administers())',
            'CREATE POLICY administrators_read ON ai.capability_switch_changes FOR SELECT TO gms_staff USING (access.staff_administers())',
            'GRANT SELECT ON config.feature_flags, config.feature_flag_changes TO gms_staff',
            'GRANT SELECT ON ai.capability_switches, ai.capability_switch_changes TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION config.feature_enabled(p_key text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce((SELECT f.enabled FROM config.feature_flags f WHERE f.key = p_key), false)
            $$
            SQL,
            "COMMENT ON FUNCTION config.feature_enabled(text) IS 'D13: whether a flag is on; an unknown flag is off (Q93).'",
            'REVOKE EXECUTE ON FUNCTION config.feature_enabled(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.feature_enabled(text) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION citizen.feature_enabled(p_key text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT p_key ~ '^(locale|intake|citizen|public)\.' AND config.feature_enabled(p_key)
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.feature_enabled(text) IS 'D13: the flags the citizen site asks about (locale, intake, citizen and public ones); any other is off here (Q93).'",
            'REVOKE EXECUTE ON FUNCTION citizen.feature_enabled(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.feature_enabled(text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION ai.capability_enabled(p_capability text, p_locale text) RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT coalesce((SELECT s.enabled FROM ai.capability_switches s WHERE s.capability = p_capability AND s.locale = p_locale), false)
            $$
            SQL,
            "COMMENT ON FUNCTION ai.capability_enabled(text, text) IS 'D13: whether an AI capability is on for a language; an unknown one is off (Q93).'",
            'REVOKE EXECUTE ON FUNCTION ai.capability_enabled(text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.capability_enabled(text, text) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION config.set_feature_flag(p_key text, p_enabled boolean, p_reason text, p_source_ip inet) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              flag config.feature_flags;
              grant_id uuid;
              now_at timestamptz := clock_timestamp();
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator changes a flag' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_enabled IS NULL THEN
                RAISE EXCEPTION 'on or off' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO flag FROM config.feature_flags f WHERE f.key = p_key FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such flag' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_enabled AND flag.locked THEN
                RAISE EXCEPTION 'flag % sends data abroad and is turned on only by a migration', p_key
                  USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF flag.enabled = p_enabled THEN
                RETURN false;
              END IF;

              IF p_enabled THEN
                grant_id := access.use_step_up('config.feature_enable', NULL);
              END IF;

              UPDATE config.feature_flags SET enabled = p_enabled, changed_by = actor, changed_at = now_at WHERE key = flag.key;
              INSERT INTO config.feature_flag_changes (key, enabled, reason, changed_by, changed_at, step_up_id)
              VALUES (flag.key, p_enabled, btrim(p_reason), actor, now_at, grant_id);

              PERFORM audit.append('staff', actor, 'administrator', 'config.feature_flag_changed', NULL,
                'config.feature_flags:' || replace(flag.key, '.', '-'), jsonb_build_object('key', flag.key, 'enabled', p_enabled), p_source_ip);

              RETURN true;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION config.set_feature_flag(text, boolean, text, inet) IS 'D13: an administrator turns a flag on (after a step-up) or off, with a reason; false when it was already so (Q93).'",
            'REVOKE EXECUTE ON FUNCTION config.set_feature_flag(text, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION config.set_feature_flag(text, boolean, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION ai.set_capability_switch(p_capability text, p_locale text, p_enabled boolean, p_reason text, p_source_ip inet)
            RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              grant_id uuid;
              now_at timestamptz := clock_timestamp();
              changed integer;
            BEGIN
              IF actor IS NULL OR NOT access.staff_administers() THEN
                RAISE EXCEPTION 'only an administrator changes a kill switch' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_enabled IS NULL OR (p_enabled AND p_locale IS NULL) THEN
                RAISE EXCEPTION 'on for one language, or off for one or all' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM ai.capability_switches s WHERE s.capability = p_capability
                             AND (p_locale IS NULL OR s.locale = p_locale)) THEN
                RAISE EXCEPTION 'no such capability or language' USING ERRCODE = 'no_data_found';
              END IF;
              IF p_enabled AND p_locale = 'har' AND p_capability IN ('translation', 'transcription') THEN
                RAISE EXCEPTION 'Harari text goes to human translators only' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              PERFORM 1 FROM ai.capability_switches s
              WHERE s.capability = p_capability AND (p_locale IS NULL OR s.locale = p_locale) AND s.enabled <> p_enabled
              FOR UPDATE;
              IF NOT FOUND THEN
                RETURN 0;
              END IF;

              IF p_enabled THEN
                grant_id := access.use_step_up('ai.capability_enable', NULL);
              END IF;

              UPDATE ai.capability_switches s SET enabled = p_enabled, changed_by = actor, changed_at = now_at
              WHERE s.capability = p_capability AND (p_locale IS NULL OR s.locale = p_locale) AND s.enabled <> p_enabled;
              GET DIAGNOSTICS changed = ROW_COUNT;

              INSERT INTO ai.capability_switch_changes (capability, locale, enabled, reason, changed_by, changed_at, step_up_id)
              VALUES (p_capability, p_locale, p_enabled, btrim(p_reason), actor, now_at, grant_id);

              PERFORM audit.append('staff', actor, 'administrator', 'ai.capability_switch_changed', NULL,
                'ai.capability_switches:' || p_capability,
                jsonb_build_object('capability', p_capability, 'locale', p_locale, 'enabled', p_enabled, 'switches', changed),
                p_source_ip);

              RETURN changed;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION ai.set_capability_switch(text, text, boolean, text, inet) IS 'D13: an administrator turns an AI capability on for one language (after a step-up), or off for one or every language, with a reason; returns how many switches changed (Q93).'",
            'REVOKE EXECUTE ON FUNCTION ai.set_capability_switch(text, text, boolean, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION ai.set_capability_switch(text, text, boolean, text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION ai.set_capability_switch(text, text, boolean, text, inet)',
            'DROP FUNCTION config.set_feature_flag(text, boolean, text, inet)',
            'DROP FUNCTION citizen.feature_enabled(text)',
            'DROP FUNCTION ai.capability_enabled(text, text)',
            'DROP FUNCTION config.feature_enabled(text)',
            'DROP TABLE ai.capability_switch_changes',
            'DROP TABLE ai.capability_switches',
            'DROP TABLE config.feature_flag_changes',
            'DROP TABLE config.feature_flags',
        ]);
    }
};
