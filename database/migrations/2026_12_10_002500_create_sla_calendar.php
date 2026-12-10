<?php

use App\Database\OwnerMigration;

/*
| SLA policies, the holiday calendar and shutdown declarations (issue #121;
| sla-escalation.md §1, §2.4, §6, §7; data-model.md §3.3). Module M4, Lane 2.
|
| - sla.sla_policies and sla.sla_policy_versions: the numbers, per category
|   and priority, with the region's default (category_id NULL) seeded from
|   A09 and A28. A version is never changed or deleted; an administrator
|   publishes a new one (screen D05), which applies to new cases only.
| - sla.holidays: fixed holidays as Ethiopian month and day, movable ones as
|   a Gregorian date. A content owner enters one; a different content owner
|   confirms it, and only confirmed rows count. Past dates are read-only: a
|   movable holiday is entered, moved, confirmed or removed only for today
|   or later, and a fixed holiday counts only from the day it was confirmed
|   to the day it was removed. sla.holiday_dates() lists the local dates.
| - sla.shutdown_declarations: declared and ended by the Grievance Office
|   head (role grievance_office_head) or a deputy they name (role
|   shutdown_deputy), each with a fresh step-up. The start and the end may
|   be backdated up to 72 hours. One declaration is open at a time.
| - Every change goes through a function here and writes an audit event.
|   Staff and the worker read; nobody writes directly.
|
| Clocks, pauses, interim replies and extensions follow in the next slice.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE sla.sla_policies (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                category_id uuid,
                priority text NOT NULL CHECK (priority IN ('standard', 'urgent')),
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE NULLS NOT DISTINCT (category_id, priority)
            )
            SQL,
            "COMMENT ON TABLE sla.sla_policies IS 'category_id NULL is the region''s default (sla-escalation.md §2.4). No foreign key until the category table lands.'",

            <<<'SQL'
            CREATE TABLE sla.sla_policy_versions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                policy_id uuid NOT NULL REFERENCES sla.sla_policies (id),
                version integer NOT NULL CHECK (version >= 1),
                ack_paper_working_days smallint NOT NULL CHECK (ack_paper_working_days BETWEEN 1 AND 30),
                first_response_working_days smallint NOT NULL CHECK (first_response_working_days BETWEEN 1 AND 30),
                resolution_days smallint NOT NULL CHECK (resolution_days BETWEEN 1 AND 365),
                appeal_days smallint NOT NULL CHECK (appeal_days BETWEEN 1 AND 365),
                rating_window_days smallint NOT NULL CHECK (rating_window_days BETWEEN 1 AND 90),
                transfer_cap smallint NOT NULL CHECK (transfer_cap BETWEEN 0 AND 10),
                no_reply_days_with_channel smallint NOT NULL CHECK (no_reply_days_with_channel BETWEEN 1 AND 90),
                no_reply_days_without_channel smallint NOT NULL CHECK (no_reply_days_without_channel BETWEEN 1 AND 180),
                reopen_days smallint NOT NULL CHECK (reopen_days BETWEEN 1 AND 365),
                at_risk_pct smallint NOT NULL CHECK (at_risk_pct BETWEEN 1 AND 99),
                extension_max_days smallint NOT NULL CHECK (extension_max_days BETWEEN 1 AND 90),
                extension_max_count smallint NOT NULL CHECK (extension_max_count BETWEEN 1 AND 5),
                created_by uuid REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (policy_id, version)
            )
            SQL,
            "COMMENT ON TABLE sla.sla_policy_versions IS 'Never changed or deleted; a case keeps the version it started with (sla-escalation.md §2.3). created_by is NULL only for the seeded defaults.'",

            <<<'SQL'
            CREATE FUNCTION sla.refuse_change() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION '% rows are never changed or deleted', TG_TABLE_NAME USING ERRCODE = '55000';
            END
            $$
            SQL,
            'CREATE TRIGGER versions_never_change BEFORE UPDATE OR DELETE ON sla.sla_policy_versions FOR EACH ROW EXECUTE FUNCTION sla.refuse_change()',

            // The defaults: sla-escalation.md §1 (A09, A28).
            <<<'SQL'
            WITH p AS (
              INSERT INTO sla.sla_policies (category_id, priority)
              VALUES (NULL, 'standard'), (NULL, 'urgent')
              RETURNING id, priority
            )
            INSERT INTO sla.sla_policy_versions (
              policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
              appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
              no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count)
            SELECT p.id, 1,
                   CASE p.priority WHEN 'urgent' THEN 1 ELSE 3 END,
                   CASE p.priority WHEN 'urgent' THEN 1 ELSE 3 END,
                   CASE p.priority WHEN 'urgent' THEN 5 ELSE 21 END,
                   CASE p.priority WHEN 'urgent' THEN 10 ELSE 30 END,
                   14, 2, 14, 28, 90, 75, 21, 2
            FROM p
            SQL,

            // The version a new case gets: the category's own policy for
            // its priority, or the region's default (sla-escalation.md §2.4).
            <<<'SQL'
            CREATE FUNCTION sla.policy_version_for(p_category uuid, p_urgent boolean) RETURNS uuid
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT v.id
              FROM sla.sla_policies p
              JOIN sla.sla_policy_versions v ON v.policy_id = p.id
              WHERE p.priority = CASE WHEN coalesce(p_urgent, false) THEN 'urgent' ELSE 'standard' END
                AND (p.category_id = p_category OR p.category_id IS NULL)
              ORDER BY p.category_id IS NULL, v.version DESC
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.policy_version_for(uuid, boolean) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.policy_version_for(uuid, boolean) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION sla.staff_acts_as(p_roles text[]) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.role
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id
              WHERE a.staff_user_id = access.current_staff_id()
                AND s.status = 'active'
                AND a.role = ANY (p_roles)
                AND now() <@ tstzrange(a.valid_from, a.valid_to)
              ORDER BY array_position(p_roles, a.role)
              LIMIT 1
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.staff_acts_as(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.staff_acts_as(text[]) TO gms_staff',

            // A new version of a policy. Numbers not given are copied from
            // the version in force for that category and priority.
            <<<'SQL'
            CREATE FUNCTION sla.publish_policy_version(p_category uuid, p_priority text, p_numbers jsonb, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              numbers constant text[] := ARRAY['ack_paper_working_days', 'first_response_working_days', 'resolution_days',
                'appeal_days', 'rating_window_days', 'transfer_cap', 'no_reply_days_with_channel',
                'no_reply_days_without_channel', 'reopen_days', 'at_risk_pct', 'extension_max_days', 'extension_max_count'];
              unknown text;
              policy uuid;
              base sla.sla_policy_versions;
              merged jsonb;
              v sla.sla_policy_versions;
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['administrator']) IS NULL THEN
                RAISE EXCEPTION 'only an administrator publishes SLA policies' USING ERRCODE = '42501';
              END IF;
              IF p_priority IS NULL OR p_priority NOT IN ('standard', 'urgent') THEN
                RAISE EXCEPTION 'priority is standard or urgent' USING ERRCODE = '22023';
              END IF;
              IF p_numbers IS NULL OR jsonb_typeof(p_numbers) <> 'object' THEN
                RAISE EXCEPTION 'the numbers are an object' USING ERRCODE = '22023';
              END IF;
              SELECT k INTO unknown FROM jsonb_object_keys(p_numbers) k WHERE k <> ALL (numbers) LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'unknown SLA number %', unknown USING ERRCODE = '22023';
              END IF;

              SELECT * INTO base FROM sla.sla_policy_versions
                WHERE id = sla.policy_version_for(p_category, p_priority = 'urgent');
              merged := (to_jsonb(base) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at') || p_numbers;

              INSERT INTO sla.sla_policies (category_id, priority) VALUES (p_category, p_priority)
                ON CONFLICT (category_id, priority) DO NOTHING;
              SELECT id INTO policy FROM sla.sla_policies
                WHERE category_id IS NOT DISTINCT FROM p_category AND priority = p_priority;

              INSERT INTO sla.sla_policy_versions (
                policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel,
                no_reply_days_without_channel, reopen_days, at_risk_pct, extension_max_days, extension_max_count,
                created_by)
              SELECT policy,
                     coalesce((SELECT max(version) FROM sla.sla_policy_versions WHERE policy_id = policy), 0) + 1,
                     r.ack_paper_working_days, r.first_response_working_days, r.resolution_days,
                     r.appeal_days, r.rating_window_days, r.transfer_cap, r.no_reply_days_with_channel,
                     r.no_reply_days_without_channel, r.reopen_days, r.at_risk_pct, r.extension_max_days,
                     r.extension_max_count, actor
              FROM jsonb_populate_record(NULL::sla.sla_policy_versions, merged) r
              RETURNING * INTO v;

              PERFORM audit.append('staff', actor, 'administrator', 'sla.policy_published', NULL,
                'sla.sla_policy_versions:' || v.id::text,
                jsonb_build_object('category', p_category, 'priority', p_priority, 'version', v.version,
                  'numbers', to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at'),
                p_source_ip);

              RETURN v.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet) TO gms_staff',

            // ---------------------------------------------------------------
            // Holidays (sla-escalation.md §6)
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE TABLE sla.holidays (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name_key text NOT NULL CHECK (name_key ~ '^sla\.holiday\.[a-z][a-z0-9_]*$'),
                eth_month smallint CHECK (eth_month BETWEEN 1 AND 13),
                eth_day smallint CHECK (eth_day BETWEEN 1 AND 30),
                gregorian_date date,
                eth_year integer CHECK (eth_year BETWEEN 2000 AND 2100),
                entered_by uuid NOT NULL REFERENCES access.staff_users (id),
                entered_at timestamptz NOT NULL DEFAULT now(),
                confirmed_by uuid REFERENCES access.staff_users (id),
                confirmed_at timestamptz,
                removed_by uuid REFERENCES access.staff_users (id),
                removed_at timestamptz,
                CONSTRAINT holidays_fixed_or_movable CHECK (
                  (eth_month IS NOT NULL AND eth_day IS NOT NULL AND gregorian_date IS NULL AND eth_year IS NULL)
                  OR (eth_month IS NULL AND eth_day IS NULL AND gregorian_date IS NOT NULL AND eth_year IS NOT NULL)),
                CONSTRAINT holidays_fixed_not_in_pagume CHECK (eth_month IS NULL OR eth_month <= 12),
                CONSTRAINT holidays_second_person CHECK (confirmed_by IS NULL OR confirmed_by <> entered_by),
                CONSTRAINT holidays_confirmation_complete CHECK ((confirmed_by IS NULL) = (confirmed_at IS NULL)),
                CONSTRAINT holidays_removal_complete CHECK ((removed_by IS NULL) = (removed_at IS NULL))
            )
            SQL,
            "COMMENT ON TABLE sla.holidays IS 'Only confirmed rows count. Fixed: Ethiopian month and day, every year from its confirmation to its removal. Movable: one Gregorian date (sla-escalation.md §6).'",
            'CREATE UNIQUE INDEX holidays_fixed_key ON sla.holidays (eth_month, eth_day, name_key) WHERE removed_at IS NULL AND eth_month IS NOT NULL',
            'CREATE UNIQUE INDEX holidays_movable_key ON sla.holidays (gregorian_date, name_key) WHERE removed_at IS NULL AND gregorian_date IS NOT NULL',

            // Ethiopian date to Gregorian, through the Julian day number
            // (Ethiopian epoch: JDN 1724221). Day 1 of 2019 is 2026-09-11.
            <<<'SQL'
            CREATE FUNCTION sla.gregorian_of(p_year integer, p_month integer, p_day integer) RETURNS date
            LANGUAGE sql IMMUTABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT date '2000-01-01'
                + (1724221 + 365 * (p_year - 1) + p_year / 4 + 30 * (p_month - 1) + p_day - 1 - 2451545)
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION sla.local_today() RETURNS date
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT (now() AT TIME ZONE 'Africa/Addis_Ababa')::date $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION sla.audit_holiday(p_actor uuid, p_action text, h sla.holidays, p_extra jsonb, p_source_ip inet)
            RETURNS void
            LANGUAGE sql
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT audit.append('staff', p_actor, 'content_owner', p_action, NULL, 'sla.holidays:' || h.id::text,
                jsonb_strip_nulls(jsonb_build_object('name_key', h.name_key, 'eth_month', h.eth_month, 'eth_day', h.eth_day,
                  'date', h.gregorian_date)) || coalesce(p_extra, '{}'), p_source_ip)
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.audit_holiday(uuid, text, sla.holidays, jsonb, inet) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION sla.require_content_owner() RETURNS uuid
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
            BEGIN
              IF actor IS NULL OR sla.staff_acts_as(ARRAY['content_owner']) IS NULL THEN
                RAISE EXCEPTION 'only a content owner keeps the holiday calendar' USING ERRCODE = '42501';
              END IF;
              RETURN actor;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.require_content_owner() FROM PUBLIC',

            // A fixed holiday: p_month and p_day, p_date NULL. A movable one:
            // p_date (today or later), p_month and p_day NULL.
            <<<'SQL'
            CREATE FUNCTION sla.enter_holiday(p_name_key text, p_month integer, p_day integer, p_date date, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := sla.require_content_owner();
              h sla.holidays;
            BEGIN
              IF p_date IS NOT NULL AND p_date < sla.local_today() THEN
                RAISE EXCEPTION 'past dates are read-only' USING ERRCODE = '55000';
              END IF;

              INSERT INTO sla.holidays (name_key, eth_month, eth_day, gregorian_date, eth_year, entered_by)
              VALUES (p_name_key, p_month, p_day, p_date,
                CASE WHEN p_date IS NULL THEN NULL
                     ELSE cases.ethiopian_year(p_date::timestamp AT TIME ZONE 'Africa/Addis_Ababa') END,
                actor)
              RETURNING * INTO h;

              PERFORM sla.audit_holiday(actor, 'sla.holiday_entered', h, NULL, p_source_ip);

              RETURN h.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.enter_holiday(text, integer, integer, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.enter_holiday(text, integer, integer, date, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION sla.open_holiday(p_id uuid) RETURNS sla.holidays
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              h sla.holidays;
            BEGIN
              SELECT * INTO h FROM sla.holidays WHERE id = p_id AND removed_at IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such holiday' USING ERRCODE = 'P0002';
              END IF;
              IF h.gregorian_date IS NOT NULL AND h.gregorian_date < sla.local_today() THEN
                RAISE EXCEPTION 'past dates are read-only' USING ERRCODE = '55000';
              END IF;
              RETURN h;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.open_holiday(uuid) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION sla.confirm_holiday(p_id uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := sla.require_content_owner();
              h sla.holidays := sla.open_holiday(p_id);
            BEGIN
              IF h.confirmed_by IS NOT NULL THEN
                RETURN;
              END IF;
              IF h.entered_by = actor THEN
                RAISE EXCEPTION 'a second person confirms a holiday' USING ERRCODE = '42501';
              END IF;

              UPDATE sla.holidays SET confirmed_by = actor, confirmed_at = now() WHERE id = p_id RETURNING * INTO h;
              PERFORM sla.audit_holiday(actor, 'sla.holiday_confirmed', h, NULL, p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.confirm_holiday(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.confirm_holiday(uuid, inet) TO gms_staff',

            // Moon-sighting corrections (sla-escalation.md §6): up to the day
            // itself. The new date needs a second person again.
            <<<'SQL'
            CREATE FUNCTION sla.move_holiday(p_id uuid, p_date date, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := sla.require_content_owner();
              h sla.holidays := sla.open_holiday(p_id);
              old_date date := h.gregorian_date;
            BEGIN
              IF h.gregorian_date IS NULL THEN
                RAISE EXCEPTION 'only a movable holiday moves' USING ERRCODE = '22023';
              END IF;
              IF p_date IS NULL OR p_date < sla.local_today() THEN
                RAISE EXCEPTION 'past dates are read-only' USING ERRCODE = '55000';
              END IF;
              IF p_date = old_date THEN
                RETURN;
              END IF;

              UPDATE sla.holidays
                SET gregorian_date = p_date,
                    eth_year = cases.ethiopian_year(p_date::timestamp AT TIME ZONE 'Africa/Addis_Ababa'),
                    entered_by = actor, entered_at = now(), confirmed_by = NULL, confirmed_at = NULL
                WHERE id = p_id
                RETURNING * INTO h;
              PERFORM sla.audit_holiday(actor, 'sla.holiday_moved', h, jsonb_build_object('from', old_date), p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.move_holiday(uuid, date, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.move_holiday(uuid, date, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION sla.remove_holiday(p_id uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := sla.require_content_owner();
              h sla.holidays := sla.open_holiday(p_id);
            BEGIN
              UPDATE sla.holidays SET removed_by = actor, removed_at = now() WHERE id = p_id RETURNING * INTO h;
              PERFORM sla.audit_holiday(actor, 'sla.holiday_removed', h, NULL, p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.remove_holiday(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.remove_holiday(uuid, inet) TO gms_staff',

            // The local dates that are holidays between two dates (at most
            // about three years), for the working-day clocks.
            <<<'SQL'
            CREATE FUNCTION sla.holiday_dates(p_from date, p_to date) RETURNS SETOF date
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF p_from IS NULL OR p_to IS NULL OR p_to < p_from OR p_to - p_from > 1100 THEN
                RAISE EXCEPTION 'a range of at most 1100 days' USING ERRCODE = '22023';
              END IF;

              RETURN QUERY
              SELECT DISTINCT d FROM (
                SELECT h.gregorian_date AS d
                FROM sla.holidays h
                WHERE h.gregorian_date BETWEEN p_from AND p_to
                  AND h.confirmed_at IS NOT NULL AND h.removed_at IS NULL
                UNION ALL
                SELECT sla.gregorian_of(y, h.eth_month, h.eth_day)
                FROM sla.holidays h
                CROSS JOIN generate_series(extract(year FROM p_from)::integer - 8, extract(year FROM p_to)::integer - 7) y
                WHERE h.eth_month IS NOT NULL AND h.confirmed_at IS NOT NULL
                  AND sla.gregorian_of(y, h.eth_month, h.eth_day)
                      >= (h.confirmed_at AT TIME ZONE 'Africa/Addis_Ababa')::date
                  AND (h.removed_at IS NULL OR sla.gregorian_of(y, h.eth_month, h.eth_day)
                      < (h.removed_at AT TIME ZONE 'Africa/Addis_Ababa')::date)
              ) dates
              WHERE d BETWEEN p_from AND p_to
              ORDER BY d;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.holiday_dates(date, date) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.holiday_dates(date, date) TO gms_staff, gms_worker',

            // ---------------------------------------------------------------
            // Shutdowns (sla-escalation.md §7, Q25)
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE TABLE sla.shutdown_declarations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL CHECK (kind IN ('internet', 'sms', 'both')),
                declared_by uuid NOT NULL REFERENCES access.staff_users (id),
                declared_at timestamptz NOT NULL DEFAULT now(),
                started_at timestamptz NOT NULL,
                backdated boolean NOT NULL GENERATED ALWAYS AS (started_at < declared_at) STORED,
                reason text NOT NULL CHECK (char_length(btrim(reason)) BETWEEN 10 AND 2000),
                public_note_key text NOT NULL CHECK (public_note_key ~ '^sla\.shutdown\.[a-z][a-z0-9_]*$'),
                declare_step_up_id uuid NOT NULL REFERENCES access.step_up_grants (id),
                ended_at timestamptz,
                ended_by uuid REFERENCES access.staff_users (id),
                end_recorded_at timestamptz,
                end_reason text CHECK (end_reason IS NULL OR char_length(btrim(end_reason)) BETWEEN 10 AND 2000),
                end_step_up_id uuid REFERENCES access.step_up_grants (id),
                CONSTRAINT shutdown_start_backdated_72h CHECK (started_at >= declared_at - interval '72 hours'),
                CONSTRAINT shutdown_start_not_future CHECK (started_at <= declared_at),
                CONSTRAINT shutdown_end_backdated_72h CHECK (ended_at IS NULL OR ended_at >= end_recorded_at - interval '72 hours'),
                CONSTRAINT shutdown_end_not_future CHECK (ended_at IS NULL OR ended_at <= end_recorded_at),
                CONSTRAINT shutdown_ends_after_start CHECK (ended_at IS NULL OR ended_at > started_at),
                CONSTRAINT shutdown_end_complete CHECK (
                  (ended_at IS NULL) = (ended_by IS NULL) AND (ended_by IS NULL) = (end_recorded_at IS NULL)
                  AND (end_recorded_at IS NULL) = (end_reason IS NULL) AND (end_reason IS NULL) = (end_step_up_id IS NULL))
            )
            SQL,
            "COMMENT ON TABLE sla.shutdown_declarations IS 'Region-wide in the MVP. Every running clock pauses from started_at to ended_at (sla-escalation.md §7).'",
            'CREATE UNIQUE INDEX shutdown_declarations_one_open ON sla.shutdown_declarations ((true)) WHERE ended_at IS NULL',

            <<<'SQL'
            CREATE FUNCTION sla.declare_shutdown(p_kind text, p_started_at timestamptz, p_reason text, p_public_note_key text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['grievance_office_head', 'shutdown_deputy']);
              grant_id uuid;
              s sla.shutdown_declarations;
            BEGIN
              IF actor IS NULL OR actor_role IS NULL THEN
                RAISE EXCEPTION 'only the Grievance Office head or a named deputy declares a shutdown' USING ERRCODE = '42501';
              END IF;
              grant_id := access.use_step_up('sla.shutdown_declare', NULL);

              INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
              VALUES (p_kind, actor, now(), coalesce(p_started_at, now()), btrim(p_reason), p_public_note_key, grant_id)
              RETURNING * INTO s;

              PERFORM audit.append('staff', actor, actor_role, 'sla.shutdown_declared', NULL,
                'sla.shutdown_declarations:' || s.id::text,
                jsonb_build_object('kind', s.kind, 'started_at', s.started_at, 'backdated', s.backdated,
                  'reason', s.reason, 'public_note_key', s.public_note_key),
                p_source_ip);

              RETURN s.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.declare_shutdown(text, timestamptz, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.declare_shutdown(text, timestamptz, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION sla.end_shutdown(p_id uuid, p_ended_at timestamptz, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['grievance_office_head', 'shutdown_deputy']);
              grant_id uuid;
              s sla.shutdown_declarations;
            BEGIN
              IF actor IS NULL OR actor_role IS NULL THEN
                RAISE EXCEPTION 'only the Grievance Office head or a named deputy ends a shutdown' USING ERRCODE = '42501';
              END IF;

              SELECT * INTO s FROM sla.shutdown_declarations WHERE id = p_id AND ended_at IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such open shutdown' USING ERRCODE = 'P0002';
              END IF;
              grant_id := access.use_step_up('sla.shutdown_end', NULL);

              UPDATE sla.shutdown_declarations
                SET ended_at = coalesce(p_ended_at, now()), ended_by = actor, end_recorded_at = now(),
                    end_reason = btrim(p_reason), end_step_up_id = grant_id
                WHERE id = p_id
                RETURNING * INTO s;

              PERFORM audit.append('staff', actor, actor_role, 'sla.shutdown_ended', NULL,
                'sla.shutdown_declarations:' || s.id::text,
                jsonb_build_object('ended_at', s.ended_at, 'backdated', s.ended_at < s.end_recorded_at, 'reason', s.end_reason),
                p_source_ip);
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.end_shutdown(uuid, timestamptz, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.end_shutdown(uuid, timestamptz, text, inet) TO gms_staff',

            // Reads. RLS on, for one rule everywhere; nobody writes directly.
            'ALTER TABLE sla.sla_policies ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.sla_policy_versions ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.holidays ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.shutdown_declarations ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY everyone_reads ON sla.sla_policies FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON sla.sla_policy_versions FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON sla.holidays FOR SELECT TO gms_staff, gms_worker USING (true)',
            'CREATE POLICY everyone_reads ON sla.shutdown_declarations FOR SELECT TO gms_staff, gms_worker USING (true)',
            'GRANT SELECT ON sla.sla_policies, sla.sla_policy_versions, sla.holidays, sla.shutdown_declarations TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION sla.end_shutdown(uuid, timestamptz, text, inet)',
            'DROP FUNCTION sla.declare_shutdown(text, timestamptz, text, text, inet)',
            'DROP TABLE sla.shutdown_declarations',
            'DROP FUNCTION sla.holiday_dates(date, date)',
            'DROP FUNCTION sla.remove_holiday(uuid, inet)',
            'DROP FUNCTION sla.move_holiday(uuid, date, inet)',
            'DROP FUNCTION sla.confirm_holiday(uuid, inet)',
            'DROP FUNCTION sla.open_holiday(uuid)',
            'DROP FUNCTION sla.enter_holiday(text, integer, integer, date, inet)',
            'DROP FUNCTION sla.require_content_owner()',
            'DROP FUNCTION sla.audit_holiday(uuid, text, sla.holidays, jsonb, inet)',
            'DROP FUNCTION sla.local_today()',
            'DROP FUNCTION sla.gregorian_of(integer, integer, integer)',
            'DROP TABLE sla.holidays',
            'DROP FUNCTION sla.publish_policy_version(uuid, text, jsonb, inet)',
            'DROP FUNCTION sla.staff_acts_as(text[])',
            'DROP FUNCTION sla.policy_version_for(uuid, boolean)',
            'DROP TABLE sla.sla_policy_versions',
            'DROP FUNCTION sla.refuse_change()',
            'DROP TABLE sla.sla_policies',
        ]);
    }
};
