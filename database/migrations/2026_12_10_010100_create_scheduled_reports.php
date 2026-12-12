<?php

use App\Database\OwnerMigration;

/*
| Scheduled reports, part a (issue #313; staff-console-map.md C19;
| screen-index.md C19: a monthly report in PDF and DOCX in each language,
| a distribution list, no personal data; Q117). Module M8, Lane 1.
|
| - analytics.scorecard_rows(first, last, offices, today): the C18 query
|   (Q116) without its access check, so the scorecards and the reports
|   count the same way. analytics.office_scorecards now calls it.
| - analytics.report_schedules: a monthly report for the region or for one
|   office, in one language and one or both formats, owned by the person
|   who scheduled it. The President's Office viewer schedules a report for
|   the region; the viewer or an office head of that office schedules one
|   for an office. The owner changes the language and formats while they
|   hold that role, and stops the schedule at any time; a stopped schedule
|   never changes again.
| - analytics.report_recipients: the distribution list, staff accounts
|   only; each recipient can read that scope themselves when added.
| - analytics.report_runs: one run per schedule and month, built by the
|   worker after the nightly facts: a snapshot of the scorecards for that
|   month, office names and counts only. When the owner no longer holds a
|   role for the scope, the run is recorded as skipped. Append-only.
| - The owner and the recipients read the runs while they can read the
|   scope; recipients see built runs only. Scheduling, changes, the list
|   and each run are on the audit chain; reading is not (aggregates only,
|   as in C17 and C18).
| - What waits (part b): rendering each run to PDF and DOCX, and the
|   "report ready" item in the notification centre.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION analytics.scorecard_rows(p_first date, p_last date, p_offices uuid[], p_today date)
            RETURNS TABLE (office_id uuid, office_name text, office_active boolean,
                           filed integer, still_open integer, on_time_rate numeric, mean_rating numeric,
                           appeal_rate numeric, overturn_rate numeric,
                           actions_open integer, actions_overdue integer, actions_done integer,
                           actions_done_late integer, actions_dropped integer)
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              k constant integer := 5;
            BEGIN
              RETURN QUERY
              WITH cells AS (
                SELECT o.id, o.name, o.active,
                       count(f.case_key)::integer AS filed,
                       (count(f.case_key) FILTER (WHERE NOT f.closed))::integer AS still_open,
                       count(f.on_time) AS timed,
                       avg(f.on_time::integer) AS on_time_rate,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating,
                       avg(f.appealed::integer) AS appeal_rate,
                       count(f.case_key) FILTER (WHERE f.appealed) AS appealed,
                       avg(f.appeal_upheld::integer) FILTER (WHERE f.appealed) AS overturn_rate
                FROM directory.offices o
                LEFT JOIN analytics.case_facts f ON f.office_id = o.id AND f.month BETWEEN p_first AND p_last
                WHERE p_offices IS NULL OR o.id = ANY (p_offices)
                GROUP BY o.id, o.name, o.active
              ),
              ranked AS (
                SELECT c.*,
                       count(*) FILTER (WHERE c.filed < k) OVER () AS filed_hidden,
                       row_number() OVER (PARTITION BY c.filed >= k ORDER BY c.filed, c.id) AS filed_rank,
                       count(*) FILTER (WHERE c.still_open < k) OVER () AS open_hidden,
                       row_number() OVER (PARTITION BY c.still_open >= k ORDER BY c.still_open, c.id) AS open_rank
                FROM cells c
              ),
              actions AS (
                SELECT a.office_id,
                       (count(*) FILTER (WHERE a.status = 'open'))::integer AS open,
                       (count(*) FILTER (WHERE a.status = 'open' AND a.due_on < p_today))::integer AS overdue,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN p_first AND x.period_end))::integer AS done,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN p_first AND x.period_end
                                          AND x.closed_on > a.due_on))::integer AS done_late,
                       (count(*) FILTER (WHERE a.status = 'dropped' AND x.closed_on BETWEEN p_first AND x.period_end))::integer AS dropped
                FROM cases.corrective_actions a
                CROSS JOIN LATERAL (
                  SELECT (a.closed_at AT TIME ZONE 'Africa/Addis_Ababa')::date AS closed_on,
                         (p_last + interval '1 month - 1 day')::date AS period_end) x
                GROUP BY a.office_id
              )
              SELECT r.id, r.name, r.active,
                     CASE WHEN r.filed >= k AND NOT (r.filed_hidden = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.still_open >= k AND NOT (r.open_hidden = 1 AND r.open_rank = 1) THEN r.still_open END,
                     CASE WHEN r.timed >= k THEN round(r.on_time_rate, 3) END,
                     CASE WHEN r.rated >= k THEN round(r.mean_rating, 2) END,
                     CASE WHEN r.filed >= k THEN round(r.appeal_rate, 3) END,
                     CASE WHEN r.appealed >= k THEN round(r.overturn_rate, 3) END,
                     coalesce(ac.open, 0), coalesce(ac.overdue, 0), coalesce(ac.done, 0),
                     coalesce(ac.done_late, 0), coalesce(ac.dropped, 0)
              FROM ranked r
              LEFT JOIN actions ac ON ac.office_id = r.id
              ORDER BY r.name, r.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.scorecard_rows(date, date, uuid[], date) IS 'C18 and C19: the office scorecards for the months from p_first to p_last, for the offices given (NULL: every office), with k = 5; no access check, owner only (Q116, Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.scorecard_rows(date, date, uuid[], date) FROM PUBLIC',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION analytics.office_scorecards(p_from date, p_to date)
            RETURNS TABLE (office_id uuid, office_name text, office_active boolean,
                           filed integer, still_open integer, on_time_rate numeric, mean_rating numeric,
                           appeal_rate numeric, overturn_rate numeric,
                           actions_open integer, actions_overdue integer, actions_done integer,
                           actions_done_late integer, actions_dropped integer, built_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              k constant integer := 5;
              staff uuid := access.current_staff_id();
              regional boolean;
              offices uuid[];
              first_month date;
              last_month date;
              today date := (now() AT TIME ZONE 'Africa/Addis_Ababa')::date;
            BEGIN
              SELECT coalesce(bool_or(a.role = 'president_office_viewer'), false),
                     array_agg(a.scope_id) FILTER (WHERE a.role = 'office_head')
                INTO regional, offices
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
               WHERE a.staff_user_id = staff
                 AND s.status = 'active'
                 AND now() <@ tstzrange(a.valid_from, a.valid_to)
                 AND ((a.role = 'president_office_viewer' AND a.scope_kind = 'region')
                   OR (a.role = 'office_head' AND a.scope_kind = 'office'));

              IF NOT regional AND offices IS NULL THEN
                RAISE EXCEPTION 'only the President''s Office viewer or an office head reads the scorecards' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_from IS NULL OR p_to IS NULL THEN
                RAISE EXCEPTION 'the scorecards need a from month and a to month' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              first_month := date_trunc('month', p_from)::date;
              last_month := date_trunc('month', p_to)::date;
              IF first_month > last_month OR last_month >= first_month + interval '12 months' THEN
                RAISE EXCEPTION 'the scorecards cover 1 to 12 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              SELECT s.office_id, s.office_name, s.office_active, s.filed, s.still_open, s.on_time_rate, s.mean_rating,
                     s.appeal_rate, s.overturn_rate, s.actions_open, s.actions_overdue, s.actions_done,
                     s.actions_done_late, s.actions_dropped, (SELECT b.built_at FROM analytics.facts_built b)
              FROM analytics.scorecard_rows(first_month, last_month, CASE WHEN regional THEN NULL ELSE offices END, today) s
              ORDER BY s.office_name, s.office_id;
            END
            $$
            SQL,

            // The role in force by which a person reads a report's scope (NULL: the region), else NULL.
            <<<'SQL'
            CREATE FUNCTION analytics.report_role(p_staff uuid, p_office uuid, p_at timestamptz) RETURNS text
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT a.role
              FROM access.role_assignments a
              JOIN access.staff_users s ON s.id = a.staff_user_id
              WHERE a.staff_user_id = p_staff
                AND s.status = 'active'
                AND p_at <@ tstzrange(a.valid_from, a.valid_to)
                AND ((a.role = 'president_office_viewer' AND a.scope_kind = 'region')
                  OR (p_office IS NOT NULL AND a.role = 'office_head' AND a.scope_kind = 'office' AND a.scope_id = p_office))
              ORDER BY a.role = 'president_office_viewer' DESC
              LIMIT 1
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.report_role(uuid, uuid, timestamptz) IS 'C19: the role in force at p_at by which a person reads a report''s scope (NULL office: the region), else NULL (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.report_role(uuid, uuid, timestamptz) FROM PUBLIC',

            <<<'SQL'
            CREATE TABLE analytics.report_schedules (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                owner_id uuid NOT NULL REFERENCES access.staff_users (id),
                office_id uuid REFERENCES directory.offices (id),
                locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),
                formats text[] NOT NULL CHECK (formats IN (ARRAY['docx'], ARRAY['pdf'], ARRAY['docx', 'pdf'])),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                stopped_at timestamptz
            )
            SQL,
            "COMMENT ON TABLE analytics.report_schedules IS 'C19: a monthly report for the region (no office) or one office, in one language and format(s), owned by the person who scheduled it; a stopped schedule never changes (Q117).'",
            'CREATE UNIQUE INDEX report_schedules_one_active ON analytics.report_schedules (owner_id, office_id) NULLS NOT DISTINCT WHERE stopped_at IS NULL',
            <<<'SQL'
            CREATE FUNCTION analytics.guard_report_schedule() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' OR OLD.stopped_at IS NOT NULL
                 OR (NEW.id, NEW.owner_id, NEW.office_id, NEW.created_at)
                    IS DISTINCT FROM (OLD.id, OLD.owner_id, OLD.office_id, OLD.created_at) THEN
                RAISE EXCEPTION 'a report schedule keeps its owner and scope, and a stopped one never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard BEFORE UPDATE OR DELETE ON analytics.report_schedules FOR EACH ROW EXECUTE FUNCTION analytics.guard_report_schedule()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON analytics.report_schedules FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE TABLE analytics.report_recipients (
                schedule_id uuid NOT NULL REFERENCES analytics.report_schedules (id),
                staff_user_id uuid NOT NULL REFERENCES access.staff_users (id),
                added_by uuid NOT NULL REFERENCES access.staff_users (id),
                added_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (schedule_id, staff_user_id)
            )
            SQL,
            "COMMENT ON TABLE analytics.report_recipients IS 'C19: a report''s distribution list, staff accounts only; additions and removals are on the audit chain (Q117).'",
            'CREATE INDEX report_recipients_staff_idx ON analytics.report_recipients (staff_user_id)',
            'CREATE TRIGGER no_update BEFORE UPDATE ON analytics.report_recipients FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON analytics.report_recipients FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            <<<'SQL'
            CREATE TABLE analytics.report_runs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                schedule_id uuid NOT NULL REFERENCES analytics.report_schedules (id),
                month date NOT NULL CHECK (month = date_trunc('month', month)::date),
                status text NOT NULL CHECK (status IN ('built', 'skipped')),
                body jsonb,
                built_at timestamptz NOT NULL,
                CONSTRAINT report_runs_body_when_built CHECK ((status = 'built') = (body IS NOT NULL)),
                CONSTRAINT report_runs_once UNIQUE (schedule_id, month)
            )
            SQL,
            "COMMENT ON TABLE analytics.report_runs IS 'C19: one monthly run per schedule, a snapshot of the scorecards for that month (office names and counts only), or skipped when the owner no longer holds a role for the scope; append-only (Q117).'",
            'CREATE TRIGGER append_only BEFORE UPDATE OR DELETE ON analytics.report_runs FOR EACH ROW EXECUTE FUNCTION audit.refuse_change()',
            'CREATE TRIGGER no_truncate BEFORE TRUNCATE ON analytics.report_runs FOR EACH STATEMENT EXECUTE FUNCTION audit.refuse_change()',

            // No policy and no table right: staff and the worker reach these tables through the functions below.
            'ALTER TABLE analytics.report_schedules ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.report_schedules FORCE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.report_recipients ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.report_recipients FORCE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.report_runs ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE analytics.report_runs FORCE ROW LEVEL SECURITY',

            // The signed-in person's own schedule, locked, else P0002.
            <<<'SQL'
            CREATE FUNCTION analytics.owned_report_schedule(p_schedule uuid) RETURNS analytics.report_schedules
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s analytics.report_schedules;
            BEGIN
              SELECT * INTO s FROM analytics.report_schedules r
              WHERE r.id = p_schedule AND r.owner_id = access.current_staff_id()
              FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such report schedule' USING ERRCODE = 'no_data_found';
              END IF;
              RETURN s;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION analytics.owned_report_schedule(uuid) FROM PUBLIC',

            // The owner's role for a live schedule they may still change, else 42501 or 55000.
            <<<'SQL'
            CREATE FUNCTION analytics.report_owner_role(s analytics.report_schedules) RETURNS text
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              r text := analytics.report_role(s.owner_id, s.office_id, now());
            BEGIN
              IF r IS NULL THEN
                RAISE EXCEPTION 'only the President''s Office viewer, or an office head for their office, changes this report' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF s.stopped_at IS NOT NULL THEN
                RAISE EXCEPTION 'a stopped report schedule never changes' USING ERRCODE = '55000';
              END IF;
              RETURN r;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION analytics.report_owner_role(analytics.report_schedules) FROM PUBLIC',

            <<<'SQL'
            CREATE FUNCTION analytics.schedule_report(p_office uuid, p_locale text, p_formats text[], p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := analytics.report_role(actor, p_office, now());
              fmts text[] := ARRAY(SELECT DISTINCT f FROM unnest(p_formats) f ORDER BY f);
              made uuid;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only the President''s Office viewer, or an office head for their office, schedules a report' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_office IS NOT NULL AND NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office AND o.active) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'no_data_found';
              END IF;

              INSERT INTO analytics.report_schedules (owner_id, office_id, locale, formats)
              VALUES (actor, p_office, p_locale, fmts)
              RETURNING id INTO made;

              PERFORM audit.append('staff', actor, actor_role, 'report.scheduled', NULL, 'analytics.report_schedules:' || made::text,
                                   jsonb_build_object('office', p_office, 'locale', p_locale, 'formats', to_jsonb(fmts)), p_source_ip);
              RETURN made;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.schedule_report(uuid, text, text[], inet) IS 'C19: schedule a monthly report for the region (NULL office) or one active office; the caller owns it (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.schedule_report(uuid, text, text[], inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.schedule_report(uuid, text, text[], inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.change_report_schedule(p_schedule uuid, p_locale text, p_formats text[], p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s analytics.report_schedules := analytics.owned_report_schedule(p_schedule);
              actor_role text := analytics.report_owner_role(s);
              fmts text[] := ARRAY(SELECT DISTINCT f FROM unnest(p_formats) f ORDER BY f);
            BEGIN
              IF (p_locale, fmts) IS NOT DISTINCT FROM (s.locale, s.formats) THEN
                RAISE EXCEPTION 'nothing to change' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              UPDATE analytics.report_schedules SET locale = p_locale, formats = fmts WHERE id = s.id;

              PERFORM audit.append('staff', s.owner_id, actor_role, 'report.schedule_changed', NULL, 'analytics.report_schedules:' || s.id::text,
                                   jsonb_build_object('locale', p_locale, 'formats', to_jsonb(fmts),
                                                      'previous', jsonb_build_object('locale', s.locale, 'formats', to_jsonb(s.formats))),
                                   p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.change_report_schedule(uuid, text, text[], inet) IS 'C19: the owner changes a live schedule''s language and formats while they hold a role for its scope (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.change_report_schedule(uuid, text, text[], inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.change_report_schedule(uuid, text, text[], inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.stop_report_schedule(p_schedule uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s analytics.report_schedules := analytics.owned_report_schedule(p_schedule);
            BEGIN
              IF s.stopped_at IS NOT NULL THEN
                RAISE EXCEPTION 'the report schedule is already stopped' USING ERRCODE = '55000';
              END IF;

              UPDATE analytics.report_schedules SET stopped_at = clock_timestamp() WHERE id = s.id;

              PERFORM audit.append('staff', s.owner_id, analytics.report_role(s.owner_id, s.office_id, now()), 'report.stopped', NULL,
                                   'analytics.report_schedules:' || s.id::text, '{}'::jsonb, p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.stop_report_schedule(uuid, inet) IS 'C19: the owner stops their schedule, even after their role has ended (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.stop_report_schedule(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.stop_report_schedule(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.add_report_recipient(p_schedule uuid, p_staff uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s analytics.report_schedules := analytics.owned_report_schedule(p_schedule);
              actor_role text := analytics.report_owner_role(s);
            BEGIN
              IF p_staff = s.owner_id THEN
                RAISE EXCEPTION 'the owner always receives the report' USING ERRCODE = '55000';
              END IF;
              IF analytics.report_role(p_staff, s.office_id, now()) IS NULL THEN
                RAISE EXCEPTION 'a recipient must be able to read the report''s scope themselves' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO analytics.report_recipients (schedule_id, staff_user_id, added_by) VALUES (s.id, p_staff, s.owner_id);

              PERFORM audit.append('staff', s.owner_id, actor_role, 'report.recipient_added', NULL, 'analytics.report_schedules:' || s.id::text,
                                   jsonb_build_object('staff', p_staff), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.add_report_recipient(uuid, uuid, inet) IS 'C19: the owner adds a staff account that can read the scope to a live schedule''s distribution list (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.add_report_recipient(uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.add_report_recipient(uuid, uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.remove_report_recipient(p_schedule uuid, p_staff uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s analytics.report_schedules := analytics.owned_report_schedule(p_schedule);
              actor_role text := analytics.report_owner_role(s);
            BEGIN
              DELETE FROM analytics.report_recipients r WHERE r.schedule_id = s.id AND r.staff_user_id = p_staff;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such recipient' USING ERRCODE = 'no_data_found';
              END IF;

              PERFORM audit.append('staff', s.owner_id, actor_role, 'report.recipient_removed', NULL, 'analytics.report_schedules:' || s.id::text,
                                   jsonb_build_object('staff', p_staff), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.remove_report_recipient(uuid, uuid, inet) IS 'C19: the owner takes a person off a live schedule''s distribution list (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.remove_report_recipient(uuid, uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.remove_report_recipient(uuid, uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.my_report_schedules()
            RETURNS TABLE (schedule_id uuid, office_id uuid, office_name text, locale text, formats text[],
                           created_at timestamptz, stopped_at timestamptz, recipient_ids uuid[], recipient_names text[])
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT s.id, s.office_id, o.name, s.locale, s.formats, s.created_at, s.stopped_at,
                     coalesce(array_agg(u.id ORDER BY u.name, u.id) FILTER (WHERE u.id IS NOT NULL), '{}'),
                     coalesce(array_agg(u.name ORDER BY u.name, u.id) FILTER (WHERE u.id IS NOT NULL), '{}')
              FROM analytics.report_schedules s
              LEFT JOIN directory.offices o ON o.id = s.office_id
              LEFT JOIN analytics.report_recipients r ON r.schedule_id = s.id
              LEFT JOIN access.staff_users u ON u.id = r.staff_user_id
              WHERE s.owner_id = access.current_staff_id()
              GROUP BY s.id, o.name
              ORDER BY s.stopped_at IS NOT NULL, s.created_at DESC, s.id
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.my_report_schedules() IS 'C19: the signed-in person''s own schedules, live first, with their distribution lists (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.my_report_schedules() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.my_report_schedules() TO gms_staff',

            // The runs the signed-in person may read now: their own schedules' runs, and built runs of schedules they receive.
            <<<'SQL'
            CREATE FUNCTION analytics.my_reports()
            RETURNS TABLE (run_id uuid, schedule_id uuid, office_id uuid, office_name text, month date, locale text,
                           formats text[], status text, built_at timestamptz, owned boolean)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT x.id, s.id, s.office_id, o.name, x.month, s.locale, s.formats, x.status, x.built_at,
                     s.owner_id = access.current_staff_id()
              FROM analytics.report_runs x
              JOIN analytics.report_schedules s ON s.id = x.schedule_id
              LEFT JOIN directory.offices o ON o.id = s.office_id
              WHERE analytics.report_role(access.current_staff_id(), s.office_id, now()) IS NOT NULL
                AND (s.owner_id = access.current_staff_id()
                  OR (x.status = 'built' AND EXISTS (SELECT 1 FROM analytics.report_recipients r
                                                     WHERE r.schedule_id = s.id AND r.staff_user_id = access.current_staff_id())))
              ORDER BY x.month DESC, o.name NULLS FIRST, x.id
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.my_reports() IS 'C19: the report runs the signed-in person reads now, newest month first: their own schedules'' runs and the built runs they receive, while they can read the scope (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.my_reports() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.my_reports() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION analytics.report_run(p_run uuid)
            RETURNS TABLE (run_id uuid, office_id uuid, office_name text, month date, locale text, formats text[],
                           built_at timestamptz, body jsonb)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RETURN QUERY
              SELECT m.run_id, m.office_id, m.office_name, m.month, m.locale, m.formats, m.built_at, x.body
              FROM analytics.my_reports() m
              JOIN analytics.report_runs x ON x.id = m.run_id
              WHERE m.run_id = p_run AND m.status = 'built';
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such report' USING ERRCODE = 'no_data_found';
              END IF;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.report_run(uuid) IS 'C19: one built report the signed-in person reads now, with its snapshot (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.report_run(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.report_run(uuid) TO gms_staff',

            // The worker builds last month's run of each live schedule; owner only, so tests choose the time.
            <<<'SQL'
            CREATE FUNCTION analytics.build_reports_at(p_at timestamptz) RETURNS integer
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              today date := (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date;
              last_month date := (date_trunc('month', today) - interval '1 month')::date;
              s analytics.report_schedules;
              snapshot jsonb;
              made uuid;
              runs integer := 0;
            BEGIN
              FOR s IN
                SELECT * FROM analytics.report_schedules r
                WHERE r.stopped_at IS NULL
                  AND r.created_at <= p_at
                  AND NOT EXISTS (SELECT 1 FROM analytics.report_runs x WHERE x.schedule_id = r.id AND x.month = last_month)
                ORDER BY r.created_at, r.id
                FOR UPDATE
              LOOP
                IF analytics.report_role(s.owner_id, s.office_id, p_at) IS NULL THEN
                  snapshot := NULL;
                ELSE
                  SELECT jsonb_build_object(
                           'month', last_month,
                           'facts_built_at', (SELECT b.built_at FROM analytics.facts_built b),
                           'offices', coalesce(jsonb_agg(to_jsonb(c) ORDER BY c.office_name, c.office_id), '[]'::jsonb))
                    INTO snapshot
                    FROM analytics.scorecard_rows(last_month, last_month,
                                                  CASE WHEN s.office_id IS NULL THEN NULL ELSE ARRAY[s.office_id] END, today) c;
                END IF;

                INSERT INTO analytics.report_runs (schedule_id, month, status, body, built_at)
                VALUES (s.id, last_month, CASE WHEN snapshot IS NULL THEN 'skipped' ELSE 'built' END, snapshot, p_at)
                RETURNING id INTO made;

                PERFORM audit.append('system', NULL, NULL, CASE WHEN snapshot IS NULL THEN 'report.skipped' ELSE 'report.built' END, NULL,
                                     'analytics.report_runs:' || made::text,
                                     jsonb_build_object('schedule', s.id, 'month', last_month), NULL);
                runs := runs + 1;
              END LOOP;
              RETURN runs;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION analytics.build_reports_at(timestamptz) IS 'C19: builds, or records as skipped, last month''s run of each live schedule that has none, as at p_at (Addis Ababa months); owner only (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.build_reports_at(timestamptz) FROM PUBLIC',
            <<<'SQL'
            CREATE FUNCTION analytics.build_reports() RETURNS integer
            LANGUAGE sql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT analytics.build_reports_at(clock_timestamp()) $$
            SQL,
            "COMMENT ON FUNCTION analytics.build_reports() IS 'C19: daily on the worker after the facts are rebuilt (gms:reports-build); returns the runs made (Q117).'",
            'REVOKE EXECUTE ON FUNCTION analytics.build_reports() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION analytics.build_reports() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION analytics.build_reports()',
            'DROP FUNCTION analytics.build_reports_at(timestamptz)',
            'DROP FUNCTION analytics.report_run(uuid)',
            'DROP FUNCTION analytics.my_reports()',
            'DROP FUNCTION analytics.my_report_schedules()',
            'DROP FUNCTION analytics.remove_report_recipient(uuid, uuid, inet)',
            'DROP FUNCTION analytics.add_report_recipient(uuid, uuid, inet)',
            'DROP FUNCTION analytics.stop_report_schedule(uuid, inet)',
            'DROP FUNCTION analytics.change_report_schedule(uuid, text, text[], inet)',
            'DROP FUNCTION analytics.schedule_report(uuid, text, text[], inet)',
            'DROP FUNCTION analytics.report_owner_role(analytics.report_schedules)',
            'DROP FUNCTION analytics.owned_report_schedule(uuid)',
            'DROP TABLE analytics.report_runs',
            'DROP TABLE analytics.report_recipients',
            'DROP TABLE analytics.report_schedules',
            'DROP FUNCTION analytics.guard_report_schedule()',
            'DROP FUNCTION analytics.report_role(uuid, uuid, timestamptz)',
            <<<'SQL'
            CREATE OR REPLACE FUNCTION analytics.office_scorecards(p_from date, p_to date)
            RETURNS TABLE (office_id uuid, office_name text, office_active boolean,
                           filed integer, still_open integer, on_time_rate numeric, mean_rating numeric,
                           appeal_rate numeric, overturn_rate numeric,
                           actions_open integer, actions_overdue integer, actions_done integer,
                           actions_done_late integer, actions_dropped integer, built_at timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              k constant integer := 5;
              staff uuid := access.current_staff_id();
              regional boolean;
              offices uuid[];
              first_month date;
              last_month date;
              today date := (now() AT TIME ZONE 'Africa/Addis_Ababa')::date;
            BEGIN
              SELECT coalesce(bool_or(a.role = 'president_office_viewer'), false),
                     array_agg(a.scope_id) FILTER (WHERE a.role = 'office_head')
                INTO regional, offices
                FROM access.role_assignments a
                JOIN access.staff_users s ON s.id = a.staff_user_id
               WHERE a.staff_user_id = staff
                 AND s.status = 'active'
                 AND now() <@ tstzrange(a.valid_from, a.valid_to)
                 AND ((a.role = 'president_office_viewer' AND a.scope_kind = 'region')
                   OR (a.role = 'office_head' AND a.scope_kind = 'office'));

              IF NOT regional AND offices IS NULL THEN
                RAISE EXCEPTION 'only the President''s Office viewer or an office head reads the scorecards' USING ERRCODE = 'insufficient_privilege';
              END IF;

              IF p_from IS NULL OR p_to IS NULL THEN
                RAISE EXCEPTION 'the scorecards need a from month and a to month' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              first_month := date_trunc('month', p_from)::date;
              last_month := date_trunc('month', p_to)::date;
              IF first_month > last_month OR last_month >= first_month + interval '12 months' THEN
                RAISE EXCEPTION 'the scorecards cover 1 to 12 months' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
              WITH cells AS (
                SELECT o.id, o.name, o.active,
                       count(f.case_key)::integer AS filed,
                       (count(f.case_key) FILTER (WHERE NOT f.closed))::integer AS still_open,
                       count(f.on_time) AS timed,
                       avg(f.on_time::integer) AS on_time_rate,
                       count(f.rating) AS rated,
                       avg(f.rating) AS mean_rating,
                       avg(f.appealed::integer) AS appeal_rate,
                       count(f.case_key) FILTER (WHERE f.appealed) AS appealed,
                       avg(f.appeal_upheld::integer) FILTER (WHERE f.appealed) AS overturn_rate
                FROM directory.offices o
                LEFT JOIN analytics.case_facts f ON f.office_id = o.id AND f.month BETWEEN first_month AND last_month
                WHERE regional OR o.id = ANY (offices)
                GROUP BY o.id, o.name, o.active
              ),
              ranked AS (
                SELECT c.*,
                       count(*) FILTER (WHERE c.filed < k) OVER () AS filed_hidden,
                       row_number() OVER (PARTITION BY c.filed >= k ORDER BY c.filed, c.id) AS filed_rank,
                       count(*) FILTER (WHERE c.still_open < k) OVER () AS open_hidden,
                       row_number() OVER (PARTITION BY c.still_open >= k ORDER BY c.still_open, c.id) AS open_rank
                FROM cells c
              ),
              actions AS (
                SELECT a.office_id,
                       (count(*) FILTER (WHERE a.status = 'open'))::integer AS open,
                       (count(*) FILTER (WHERE a.status = 'open' AND a.due_on < today))::integer AS overdue,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN first_month AND x.period_end))::integer AS done,
                       (count(*) FILTER (WHERE a.status = 'done' AND x.closed_on BETWEEN first_month AND x.period_end
                                          AND x.closed_on > a.due_on))::integer AS done_late,
                       (count(*) FILTER (WHERE a.status = 'dropped' AND x.closed_on BETWEEN first_month AND x.period_end))::integer AS dropped
                FROM cases.corrective_actions a
                CROSS JOIN LATERAL (
                  SELECT (a.closed_at AT TIME ZONE 'Africa/Addis_Ababa')::date AS closed_on,
                         (last_month + interval '1 month - 1 day')::date AS period_end) x
                GROUP BY a.office_id
              )
              SELECT r.id, r.name, r.active,
                     CASE WHEN r.filed >= k AND NOT (r.filed_hidden = 1 AND r.filed_rank = 1) THEN r.filed END,
                     CASE WHEN r.still_open >= k AND NOT (r.open_hidden = 1 AND r.open_rank = 1) THEN r.still_open END,
                     CASE WHEN r.timed >= k THEN round(r.on_time_rate, 3) END,
                     CASE WHEN r.rated >= k THEN round(r.mean_rating, 2) END,
                     CASE WHEN r.filed >= k THEN round(r.appeal_rate, 3) END,
                     CASE WHEN r.appealed >= k THEN round(r.overturn_rate, 3) END,
                     coalesce(ac.open, 0), coalesce(ac.overdue, 0), coalesce(ac.done, 0),
                     coalesce(ac.done_late, 0), coalesce(ac.dropped, 0),
                     (SELECT b.built_at FROM analytics.facts_built b)
              FROM ranked r
              LEFT JOIN actions ac ON ac.office_id = r.id
              ORDER BY r.name, r.id;
            END
            $$
            SQL,
            'DROP FUNCTION analytics.scorecard_rows(date, date, uuid[], date)',
        ]);
    }
};
