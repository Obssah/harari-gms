<?php

use App\Database\OwnerMigration;

/*
| Case clocks and their pauses (issue #123; domain-model.md §1.6;
| sla-escalation.md §2; data-model.md §3.3). Module M4, Lane 2.
|
| - sla.case_clocks: one row per clock run. Which clocks run follows the
|   case's state, through triggers on cases.cases:
|     resolution      registered … pending_approval (a new run after T17 or
|                     a reopen; a transfer never restarts it)
|     first_response  assigned (a new run at each transfer)
|     rating_window   resolved
|     appeal          appeal
|   A clock stops when its state is left; met_original is set then, once.
| - sla.clock_pauses: the resolution clock pauses in awaiting_citizen and
|   on_hold; every running clock pauses during a declared shutdown, from its
|   (possibly backdated) start to its end. Overlaps count once.
| - sla.deadline() computes a deadline by the same rules as
|   App\Domain\Sla\DeadlineCalculator; a test holds the two together.
|   original_due_at has pauses but no extensions; due_at adds the extension
|   days (next slice). Neither ever moves earlier.
| - A case gets its SLA policy version when it is registered and keeps it.
| - The acknowledgement clock (paper intake) and the no-reply and reopen
|   periods come with the features that need them.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE sla.case_clocks (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                kind text NOT NULL CHECK (kind IN ('first_response', 'resolution', 'rating_window', 'appeal')),
                generation smallint NOT NULL CHECK (generation >= 1),
                policy_version_id uuid NOT NULL REFERENCES sla.sla_policy_versions (id),
                started_at timestamptz NOT NULL,
                original_due_at timestamptz NOT NULL,
                due_at timestamptz NOT NULL,
                extension_days smallint NOT NULL DEFAULT 0 CHECK (extension_days >= 0),
                paused_seconds integer NOT NULL DEFAULT 0 CHECK (paused_seconds >= 0),
                stopped_at timestamptz,
                met_original boolean,
                UNIQUE (case_id, kind, generation),
                CONSTRAINT case_clocks_due_after_start CHECK (original_due_at > started_at AND due_at >= original_due_at),
                CONSTRAINT case_clocks_stop_complete CHECK ((stopped_at IS NULL) = (met_original IS NULL)),
                CONSTRAINT case_clocks_stop_after_start CHECK (stopped_at IS NULL OR stopped_at >= started_at)
            )
            SQL,
            "COMMENT ON TABLE sla.case_clocks IS 'original_due_at: with pauses, without extensions; due_at: with both. met_original: stopped by original_due_at, set once (sla-escalation.md §3.4).'",
            'CREATE UNIQUE INDEX case_clocks_one_running ON sla.case_clocks (case_id, kind) WHERE stopped_at IS NULL',
            'CREATE INDEX case_clocks_running_due ON sla.case_clocks (due_at) WHERE stopped_at IS NULL',

            <<<'SQL'
            CREATE TABLE sla.clock_pauses (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                clock_id uuid NOT NULL REFERENCES sla.case_clocks (id),
                cause text NOT NULL CHECK (cause IN ('awaiting_citizen', 'on_hold', 'shutdown')),
                shutdown_id uuid REFERENCES sla.shutdown_declarations (id),
                from_at timestamptz NOT NULL,
                to_at timestamptz,
                CONSTRAINT clock_pauses_shutdown_named CHECK ((cause = 'shutdown') = (shutdown_id IS NOT NULL)),
                CONSTRAINT clock_pauses_ordered CHECK (to_at IS NULL OR to_at >= from_at)
            )
            SQL,
            'CREATE INDEX clock_pauses_clock_idx ON sla.clock_pauses (clock_id)',
            'CREATE INDEX clock_pauses_open_shutdown_idx ON sla.clock_pauses (shutdown_id) WHERE to_at IS NULL',

            // A stopped clock is final; a running one never moves earlier.
            <<<'SQL'
            CREATE FUNCTION sla.guard_clock() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'clocks are never deleted' USING ERRCODE = '55000';
              END IF;
              IF OLD.stopped_at IS NOT NULL THEN
                RAISE EXCEPTION 'a stopped clock never changes' USING ERRCODE = '55000';
              END IF;
              IF (NEW.case_id, NEW.kind, NEW.generation, NEW.policy_version_id, NEW.started_at)
                 IS DISTINCT FROM (OLD.case_id, OLD.kind, OLD.generation, OLD.policy_version_id, OLD.started_at)
                 OR NEW.original_due_at < OLD.original_due_at OR NEW.due_at < OLD.due_at
                 OR NEW.extension_days < OLD.extension_days THEN
                RAISE EXCEPTION 'a clock only moves later' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER guard_clock BEFORE UPDATE OR DELETE ON sla.case_clocks FOR EACH ROW EXECUTE FUNCTION sla.guard_clock()',

            // ---------------------------------------------------------------
            // Deadlines (sla-escalation.md §2.1, §2.2, §6)
            // ---------------------------------------------------------------
            <<<'SQL'
            CREATE FUNCTION sla.local_day(p_at timestamptz) RETURNS date
            LANGUAGE sql STABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT (p_at AT TIME ZONE 'Africa/Addis_Ababa')::date $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION sla.end_of_day(p_day date) RETURNS timestamptz
            LANGUAGE sql STABLE STRICT
            SET search_path = pg_catalog, pg_temp
            AS $$ SELECT (p_day + time '23:59:59') AT TIME ZONE 'Africa/Addis_Ababa' $$
            SQL,

            // The p_count-th working day after p_day. Holidays are looked up
            // over a window wide enough for any policy's numbers; beyond it,
            // a day counts as a working day (the stricter reading for staff).
            <<<'SQL'
            CREATE FUNCTION sla.add_working_days(p_day date, p_count integer) RETURNS date
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              d date := p_day;
              n integer := p_count;
              off date[] := ARRAY(SELECT sla.holiday_dates(p_day + 1, p_day + 1 + least(1099, 3 * p_count + 60)));
            BEGIN
              WHILE n > 0 LOOP
                d := d + 1;
                IF extract(isodow FROM d) <= 5 AND NOT d = ANY (off) THEN
                  n := n - 1;
                END IF;
              END LOOP;
              RETURN d;
            END
            $$
            SQL,

            // Whole seconds of p_ranges that fall on local working days.
            <<<'SQL'
            CREATE FUNCTION sla.working_seconds(p_ranges tstzmultirange) RETURNS bigint
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              first_day date;
              last_day date;
              days tstzmultirange;
              total bigint;
            BEGIN
              IF isempty(p_ranges) THEN
                RETURN 0;
              END IF;
              first_day := sla.local_day(lower(p_ranges));
              last_day := sla.local_day(upper(p_ranges));

              SELECT coalesce(range_agg(tstzrange(g.d::timestamp AT TIME ZONE 'Africa/Addis_Ababa',
                                                  (g.d + 1)::timestamp AT TIME ZONE 'Africa/Addis_Ababa')), '{}')
              INTO days
              FROM (SELECT generate_series(first_day, last_day, interval '1 day')::date AS d) g
              WHERE extract(isodow FROM g.d) <= 5
                AND g.d NOT IN (SELECT sla.holiday_dates(first_day, last_day));

              SELECT coalesce(sum(floor(extract(epoch FROM upper(r) - lower(r)))), 0)::bigint INTO total
              FROM unnest(p_ranges * days) r;
              RETURN total;
            END
            $$
            SQL,

            // The same rules as App\Domain\Sla\DeadlineCalculator::due().
            <<<'SQL'
            CREATE FUNCTION sla.deadline(p_started timestamptz, p_working boolean, p_days integer, p_paused tstzmultirange)
            RETURNS timestamptz
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              paused tstzmultirange := coalesce(p_paused, '{}') * tstzmultirange(tstzrange(p_started, NULL));
              start_day date := sla.local_day(p_started);
              base_day date;
              seconds bigint;
            BEGIN
              IF p_days IS NULL OR p_days < 1 THEN
                RAISE EXCEPTION 'a clock runs for at least one day' USING ERRCODE = '22023';
              END IF;

              IF NOT p_working THEN
                base_day := start_day + p_days;
                SELECT coalesce(sum(floor(extract(epoch FROM upper(r) - lower(r)))), 0)::bigint INTO seconds FROM unnest(paused) r;
                IF seconds = 0 THEN
                  RETURN sla.end_of_day(base_day);
                END IF;
                RETURN sla.end_of_day(sla.local_day(sla.end_of_day(base_day) + make_interval(secs => seconds)));
              END IF;

              base_day := sla.add_working_days(start_day, p_days);
              seconds := sla.working_seconds(paused);
              IF seconds = 0 THEN
                RETURN sla.end_of_day(base_day);
              END IF;
              RETURN sla.end_of_day(sla.add_working_days(base_day, ((seconds + 86399) / 86400)::integer));
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION sla.deadline(timestamptz, boolean, integer, tstzmultirange) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION sla.deadline(timestamptz, boolean, integer, tstzmultirange) TO gms_staff, gms_worker',

            <<<'SQL'
            CREATE FUNCTION sla.clock_days(p_kind text, p_version uuid) RETURNS integer
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_kind
                WHEN 'first_response' THEN v.first_response_working_days
                WHEN 'resolution' THEN v.resolution_days
                WHEN 'rating_window' THEN v.rating_window_days
                WHEN 'appeal' THEN v.appeal_days
              END
              FROM sla.sla_policy_versions v WHERE v.id = p_version
            $$
            SQL,

            // ---------------------------------------------------------------
            // Running the clocks
            // ---------------------------------------------------------------
            // Recompute a running clock from its closed pauses. Never earlier.
            <<<'SQL'
            CREATE FUNCTION sla.refresh_clock(p_clock uuid) RETURNS void
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              k sla.case_clocks;
              paused tstzmultirange;
              original timestamptz;
            BEGIN
              SELECT * INTO k FROM sla.case_clocks WHERE id = p_clock AND stopped_at IS NULL FOR UPDATE;
              IF NOT FOUND THEN
                RETURN;
              END IF;

              SELECT coalesce(range_agg(tstzrange(p.from_at, p.to_at)), '{}') INTO paused
              FROM sla.clock_pauses p WHERE p.clock_id = k.id AND p.to_at IS NOT NULL;
              paused := paused * tstzmultirange(tstzrange(k.started_at, NULL));

              original := greatest(k.original_due_at,
                sla.deadline(k.started_at, k.kind = 'first_response', sla.clock_days(k.kind, k.policy_version_id), paused));

              UPDATE sla.case_clocks
                SET original_due_at = original,
                    due_at = greatest(due_at, sla.end_of_day(sla.local_day(original) + extension_days)),
                    paused_seconds = (SELECT coalesce(sum(floor(extract(epoch FROM upper(r) - lower(r)))), 0)::integer FROM unnest(paused) r)
                WHERE id = k.id;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION sla.start_clock(p_case uuid, p_kind text, p_version uuid, p_at timestamptz) RETURNS uuid
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              due timestamptz := sla.deadline(p_at, p_kind = 'first_response', sla.clock_days(p_kind, p_version), '{}');
              clock uuid;
            BEGIN
              INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at)
              VALUES (p_case, p_kind,
                coalesce((SELECT max(generation) FROM sla.case_clocks WHERE case_id = p_case AND kind = p_kind), 0) + 1,
                p_version, p_at, due, due)
              RETURNING id INTO clock;

              -- A clock that starts during a shutdown starts paused.
              INSERT INTO sla.clock_pauses (clock_id, cause, shutdown_id, from_at)
              SELECT clock, 'shutdown', s.id, greatest(s.started_at, p_at)
              FROM sla.shutdown_declarations s WHERE s.ended_at IS NULL;

              RETURN clock;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION sla.stop_clock(p_clock uuid, p_at timestamptz) RETURNS void
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE sla.clock_pauses SET to_at = greatest(from_at, p_at) WHERE clock_id = p_clock AND to_at IS NULL;
              PERFORM sla.refresh_clock(p_clock);
              UPDATE sla.case_clocks SET stopped_at = greatest(started_at, p_at), met_original = p_at <= original_due_at
                WHERE id = p_clock AND stopped_at IS NULL;
            END
            $$
            SQL,

            // Bring a case's clocks in line with its state (domain model §1.6).
            <<<'SQL'
            CREATE FUNCTION sla.sync_clocks(c cases.cases, p_old_state text, p_transferred boolean) RETURNS void
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := c.state_changed_at;
              wanted text[] := CASE c.state
                WHEN 'assigned' THEN ARRAY['resolution', 'first_response']
                WHEN 'resolved' THEN ARRAY['rating_window']
                WHEN 'appeal' THEN ARRAY['appeal']
                WHEN 'closed' THEN ARRAY[]::text[]
                ELSE ARRAY['resolution']
              END;
              k sla.case_clocks;
              want text;
            BEGIN
              -- Leaving awaiting_citizen or on_hold ends that pause.
              IF p_old_state IN ('awaiting_citizen', 'on_hold') AND c.state <> p_old_state THEN
                UPDATE sla.clock_pauses p SET to_at = greatest(p.from_at, moment)
                FROM sla.case_clocks k2
                WHERE p.clock_id = k2.id AND k2.case_id = c.id AND k2.stopped_at IS NULL
                  AND p.cause = p_old_state AND p.to_at IS NULL;
                FOR k IN SELECT * FROM sla.case_clocks WHERE case_id = c.id AND stopped_at IS NULL AND kind = 'resolution' LOOP
                  PERFORM sla.refresh_clock(k.id);
                END LOOP;
              END IF;

              FOR k IN SELECT * FROM sla.case_clocks WHERE case_id = c.id AND stopped_at IS NULL LOOP
                IF NOT k.kind = ANY (wanted) OR (p_transferred AND k.kind = 'first_response') THEN
                  PERFORM sla.stop_clock(k.id, moment);
                END IF;
              END LOOP;

              FOREACH want IN ARRAY wanted LOOP
                IF NOT EXISTS (SELECT 1 FROM sla.case_clocks x WHERE x.case_id = c.id AND x.kind = want AND x.stopped_at IS NULL) THEN
                  PERFORM sla.start_clock(c.id, want, c.sla_policy_version_id, moment);
                END IF;
              END LOOP;

              -- Entering awaiting_citizen or on_hold pauses the resolution clock.
              IF c.state IN ('awaiting_citizen', 'on_hold') AND c.state IS DISTINCT FROM p_old_state THEN
                INSERT INTO sla.clock_pauses (clock_id, cause, from_at)
                SELECT id, c.state, moment FROM sla.case_clocks
                WHERE case_id = c.id AND kind = 'resolution' AND stopped_at IS NULL;
              END IF;
            END
            $$
            SQL,

            // A case gets its policy version at registration and keeps it.
            <<<'SQL'
            CREATE FUNCTION sla.case_policy() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'INSERT' THEN
                NEW.sla_policy_version_id := coalesce(NEW.sla_policy_version_id, sla.policy_version_for(NEW.category_id, NEW.is_urgent));
              ELSIF OLD.sla_policy_version_id IS NOT NULL AND NEW.sla_policy_version_id IS DISTINCT FROM OLD.sla_policy_version_id THEN
                RAISE EXCEPTION 'a case keeps its SLA policy version' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'CREATE TRIGGER sla_policy BEFORE INSERT OR UPDATE OF sla_policy_version_id ON cases.cases FOR EACH ROW EXECUTE FUNCTION sla.case_policy()',

            <<<'SQL'
            CREATE FUNCTION sla.case_changed() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'INSERT' THEN
                PERFORM sla.sync_clocks(NEW, NULL, false);
              ELSIF NEW.state IS DISTINCT FROM OLD.state OR NEW.transfer_count > OLD.transfer_count THEN
                PERFORM sla.sync_clocks(NEW, OLD.state, NEW.transfer_count > OLD.transfer_count);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'CREATE TRIGGER sla_clocks AFTER INSERT OR UPDATE OF state, transfer_count ON cases.cases FOR EACH ROW EXECUTE FUNCTION sla.case_changed()',

            // A shutdown pauses every running clock (sla-escalation.md §7).
            <<<'SQL'
            CREATE FUNCTION sla.shutdown_changed() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              clock uuid;
            BEGIN
              IF TG_OP = 'INSERT' THEN
                INSERT INTO sla.clock_pauses (clock_id, cause, shutdown_id, from_at)
                SELECT k.id, 'shutdown', NEW.id, greatest(NEW.started_at, k.started_at)
                FROM sla.case_clocks k WHERE k.stopped_at IS NULL;
              ELSIF OLD.ended_at IS NULL AND NEW.ended_at IS NOT NULL THEN
                FOR clock IN
                  UPDATE sla.clock_pauses SET to_at = greatest(from_at, NEW.ended_at)
                  WHERE shutdown_id = NEW.id AND to_at IS NULL
                  RETURNING clock_id
                LOOP
                  PERFORM sla.refresh_clock(clock);
                END LOOP;
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'CREATE TRIGGER pause_clocks AFTER INSERT OR UPDATE OF ended_at ON sla.shutdown_declarations FOR EACH ROW EXECUTE FUNCTION sla.shutdown_changed()',

            // A holiday change recomputes running working-day clocks; they
            // never move earlier (sla-escalation.md §6).
            <<<'SQL'
            CREATE FUNCTION sla.holiday_changed() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              clock uuid;
            BEGIN
              FOR clock IN SELECT id FROM sla.case_clocks WHERE stopped_at IS NULL AND kind = 'first_response' LOOP
                PERFORM sla.refresh_clock(clock);
              END LOOP;
              RETURN NULL;
            END
            $$
            SQL,
            'CREATE TRIGGER refresh_clocks AFTER UPDATE OF confirmed_at, removed_at, gregorian_date ON sla.holidays FOR EACH STATEMENT EXECUTE FUNCTION sla.holiday_changed()',

            // Cases registered before this migration (none outside tests).
            'ALTER TABLE cases.cases DISABLE TRIGGER guard_state',
            'UPDATE cases.cases SET sla_policy_version_id = sla.policy_version_for(category_id, is_urgent) WHERE sla_policy_version_id IS NULL',
            'ALTER TABLE cases.cases ENABLE TRIGGER guard_state',

            // Reads: staff see the clocks of the cases they can see.
            'ALTER TABLE sla.case_clocks ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE sla.clock_pauses ENABLE ROW LEVEL SECURITY',
            'CREATE POLICY case_visible ON sla.case_clocks FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = case_id))',
            'CREATE POLICY case_visible ON sla.clock_pauses FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM sla.case_clocks k WHERE k.id = clock_id))',
            'CREATE POLICY worker_reads ON sla.case_clocks FOR SELECT TO gms_worker USING (true)',
            'CREATE POLICY worker_reads ON sla.clock_pauses FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON sla.case_clocks, sla.clock_pauses TO gms_staff, gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER refresh_clocks ON sla.holidays',
            'DROP FUNCTION sla.holiday_changed()',
            'DROP TRIGGER pause_clocks ON sla.shutdown_declarations',
            'DROP FUNCTION sla.shutdown_changed()',
            'DROP TRIGGER sla_clocks ON cases.cases',
            'DROP FUNCTION sla.case_changed()',
            'DROP TRIGGER sla_policy ON cases.cases',
            'DROP FUNCTION sla.case_policy()',
            'DROP FUNCTION sla.sync_clocks(cases.cases, text, boolean)',
            'DROP FUNCTION sla.stop_clock(uuid, timestamptz)',
            'DROP FUNCTION sla.start_clock(uuid, text, uuid, timestamptz)',
            'DROP FUNCTION sla.refresh_clock(uuid)',
            'DROP FUNCTION sla.clock_days(text, uuid)',
            'DROP FUNCTION sla.deadline(timestamptz, boolean, integer, tstzmultirange)',
            'DROP FUNCTION sla.working_seconds(tstzmultirange)',
            'DROP FUNCTION sla.add_working_days(date, integer)',
            'DROP FUNCTION sla.end_of_day(date)',
            'DROP FUNCTION sla.local_day(timestamptz)',
            'DROP TABLE sla.clock_pauses',
            'DROP TABLE sla.case_clocks',
            'DROP FUNCTION sla.guard_clock()',
        ]);
    }
};
