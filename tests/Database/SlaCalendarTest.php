<?php

use App\Actions\Sla\HolidayDates;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| SLA policies, the holiday calendar and shutdown declarations (issue #121;
| sla-escalation.md §1, §2.4, §6, §7; data-model.md §11 item 12).
| Synthetic staff and dates only.
*/

const SLC_REASON = 'Synthetic: mobile internet is off across the region.';

const SLC_POLICY_REASON = 'Synthetic: the office asked for more time on water cases.';

/** Publish an SLA policy version with a fresh step-up (issue #285; Q107), as the role and staff already set. */
function slcPublish(?string $category, string $priority, string $numbers, ?string $reason = SLC_POLICY_REASON, bool $stepUp = true): mixed
{
    if ($stepUp) {
        DB::select("SELECT access.record_step_up('sla.policy_publish', NULL)");
    }

    return DB::scalar('SELECT sla.publish_policy_version(?::uuid, ?, ?::jsonb, ?, NULL)', [$category, $priority, $numbers, $reason]);
}

function slcStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );

    return $id;
}

/**
 * Run $callback as gms_staff for $staffId; its result, or the SQLSTATE of
 * the error it raised. Always rolled back.
 */
function slcAs(?string $staffId, Closure $callback, string $role = 'gms_staff'): mixed
{
    return test()->asRole($role, $staffId, function () use ($callback): mixed {
        try {
            return $callback();
        } catch (QueryException $e) {
            return 'SQLSTATE '.$e->getCode();
        }
    });
}

/** Run $callback as gms_staff for $staffId and keep what it did. */
function slcKeep(string $staffId, Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE gms_staff');
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function slcToday(): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay();
}

/** @return list<string> */
function slcDates(string $from, string $to): array
{
    return array_map(fn (object $r): string => $r->d, DB::select('SELECT sla.holiday_dates(?::date, ?::date)::text AS d', [$from, $to]));
}

function slcEvents(string $action): array
{
    return DB::select('SELECT actor_ref, actor_role, subject, data FROM audit.events WHERE action = ? ORDER BY id', [$action]);
}

function slcVersion(string $id): object
{
    return DB::selectOne('SELECT * FROM sla.sla_policy_versions WHERE id = ?', [$id]);
}

function slcDeclare(string $staffId, ?string $startedAt, bool $stepUp = true): mixed
{
    return slcAs($staffId, function () use ($startedAt, $stepUp) {
        if ($stepUp) {
            DB::select("SELECT access.record_step_up('sla.shutdown_declare', NULL)");
        }

        return DB::scalar(
            "SELECT sla.declare_shutdown('internet', ?::timestamptz, ?, 'sla.shutdown.internet', NULL)",
            [$startedAt, SLC_REASON],
        );
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Slc');
    $this->approver = $this->staff('Approver Slc');
});

describe('policies', function () {
    it('are seeded with the defaults of SLA design §1 for the region', function () {
        $standard = slcVersion(DB::scalar('SELECT sla.policy_version_for(NULL, false)'));
        $urgent = slcVersion(DB::scalar('SELECT sla.policy_version_for(NULL, true)'));

        expect([$standard->version, $standard->ack_paper_working_days, $standard->first_response_working_days,
            $standard->resolution_days, $standard->appeal_days, $standard->rating_window_days, $standard->transfer_cap,
            $standard->no_reply_days_with_channel, $standard->no_reply_days_without_channel, $standard->reopen_days,
            $standard->at_risk_pct, $standard->extension_max_days, $standard->extension_max_count])
            ->toBe([1, 3, 3, 21, 30, 14, 2, 14, 28, 90, 75, 21, 2])
            ->and([$urgent->ack_paper_working_days, $urgent->first_response_working_days, $urgent->resolution_days, $urgent->appeal_days])
            ->toBe([1, 1, 5, 10]);
    });

    it('give a category without its own policy the region default', function () {
        expect(DB::scalar('SELECT sla.policy_version_for(gen_random_uuid(), false)'))
            ->toBe(DB::scalar('SELECT sla.policy_version_for(NULL, false)'));
    });

    it('are published as new versions by an administrator, copying the numbers not given', function () {
        $admin = slcStaff('Admin Slc', 'administrator');
        $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('slc_water', 'Synthetic category') RETURNING id");
        $default = DB::scalar('SELECT sla.policy_version_for(NULL, false)');

        $first = slcKeep($admin, fn () => slcPublish($category, 'standard', '{"resolution_days": 14}'));
        $second = slcKeep($admin, fn () => slcPublish($category, 'standard', '{"appeal_days": 20}'));

        expect(slcVersion($first))->version->toBe(1)->resolution_days->toBe(14)->appeal_days->toBe(30)->created_by->toBe($admin)
            ->and(slcVersion($second))->version->toBe(2)->resolution_days->toBe(14)->appeal_days->toBe(20)
            ->and(DB::scalar('SELECT sla.policy_version_for(?::uuid, false)', [$category]))->toBe($second)
            ->and(DB::scalar('SELECT sla.policy_version_for(?::uuid, true)', [$category]))->not->toBe($second)
            ->and(DB::scalar('SELECT sla.policy_version_for(NULL, false)'))->toBe($default);

        $event = slcEvents('sla.policy_published')[1];
        expect($event->actor_role)->toBe('administrator')
            ->and(json_decode($event->data, true))->toMatchArray(['version' => 2, 'priority' => 'standard', 'reason' => SLC_POLICY_REASON])
            ->and(json_decode($event->data, true)['numbers'])->toMatchArray(['appeal_days' => 20, 'resolution_days' => 14])
            ->and(json_decode($event->data, true)['numbers'])->not->toHaveKeys(['reason', 'step_up_id'])
            ->and(slcVersion($second)->reason)->toBe(SLC_POLICY_REASON)
            ->and(DB::scalar('SELECT action FROM access.step_up_grants WHERE id = ? AND used_at IS NOT NULL', [slcVersion($second)->step_up_id]))
            ->toBe('sla.policy_publish');
    });

    it('refuse a publisher who is not an administrator, unknown numbers and numbers out of range', function () {
        $admin = slcStaff('Admin Two Slc', 'administrator');
        $owner = slcStaff('Owner Slc', 'content_owner');
        $publish = fn (string $priority, string $numbers, ?string $reason = SLC_POLICY_REASON, bool $stepUp = true) => fn () => slcPublish(null, $priority, $numbers, $reason, $stepUp);

        expect(slcAs($owner, $publish('standard', '{}')))->toBe('SQLSTATE 42501')
            ->and(slcAs(null, $publish('standard', '{}', stepUp: false)))->toBe('SQLSTATE 42501')
            ->and(slcAs($admin, $publish('standard', '{}', stepUp: false)))->toBe('SQLSTATE 42501')
            ->and(slcAs($admin, $publish('standard', '{}', null)))->toBe('SQLSTATE 23502')
            ->and(slcAs($admin, $publish('standard', '{}', '  Too short  ')))->toBe('SQLSTATE 23514')
            ->and(slcAs($admin, $publish('normal', '{}')))->toBe('SQLSTATE 22023')
            ->and(slcAs($admin, $publish('standard', '[]')))->toBe('SQLSTATE 22023')
            ->and(slcAs($admin, $publish('standard', '{"resolution_dayz": 5}')))->toBe('SQLSTATE 22023')
            ->and(slcAs($admin, $publish('standard', '{"at_risk_pct": 100}')))->toBe('SQLSTATE 23514')
            ->and(slcAs($admin, $publish('urgent', '{"resolution_days": 4}')))->toBeString()->not->toStartWith('SQLSTATE');
    });

    it('never change a version, even for the owner, and take no direct writes from staff', function () {
        $admin = slcStaff('Admin Three Slc', 'administrator');
        $id = DB::scalar('SELECT sla.policy_version_for(NULL, false)');

        expect(slcAs(null, fn () => DB::update('UPDATE sla.sla_policy_versions SET resolution_days = 30 WHERE id = ?', [$id]), 'gms_owner'))
            ->toBe('SQLSTATE 55000')
            ->and(slcAs(null, fn () => DB::delete('DELETE FROM sla.sla_policy_versions WHERE id = ?', [$id]), 'gms_owner'))
            ->toBe('SQLSTATE 55000')
            ->and(slcAs($admin, fn () => DB::update('UPDATE sla.sla_policies SET priority = priority')))->toBe('SQLSTATE 42501')
            ->and(slcAs($admin, fn () => DB::scalar('SELECT count(*) FROM sla.sla_policy_versions')))->toBe(2);
    });
});

describe('holidays', function () {
    beforeEach(function () {
        $this->owner = slcStaff('Owner A Slc', 'content_owner');
        $this->second = slcStaff('Owner B Slc', 'content_owner');
    });

    it('convert Ethiopian dates as the PHP calendar does', function () {
        $calendar = app(EthiopianCalendar::class);
        foreach ([[2019, 1, 1], [2019, 1, 17], [2019, 4, 29], [2019, 13, 5], [2015, 13, 6], [2019, 5, 11], [2020, 1, 1], [2023, 13, 6]] as [$y, $m, $d]) {
            expect(DB::scalar('SELECT sla.gregorian_of(?, ?, ?)::text', [$y, $m, $d]))
                ->toBe($calendar->toGregorian($y, $m, $d)->format('Y-m-d'), "{$y}-{$m}-{$d}");
        }
        expect(DB::scalar('SELECT sla.gregorian_of(2019, 1, 1)::text'))->toBe('2026-09-11');
    });

    it('count a fixed holiday every year once a second content owner confirms it', function () {
        $calendar = app(EthiopianCalendar::class);
        $today = slcToday();
        $year = $calendar->toEthiopian($today)->year;
        $genna = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.genna', 4, 29, NULL, NULL)"));
        $range = [$today->toDateString(), $today->addDays(800)->toDateString()];

        expect(slcDates(...$range))->toBe([]);

        slcKeep($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$genna]));

        $expected = collect(range($year, $year + 3))
            ->map(fn (int $y) => $calendar->toGregorian($y, 4, 29)->format('Y-m-d'))
            ->filter(fn (string $d) => $d >= $range[0] && $d <= $range[1])
            ->values()->all();
        expect(slcDates(...$range))->toBe($expected)->and(count($expected))->toBeGreaterThanOrEqual(2)
            ->and(collect(slcEvents('sla.holiday_confirmed'))->pluck('actor_ref')->all())->toBe([$this->second]);
    });

    it('are never confirmed by the person who entered them, by the function or by a direct write (data-model §11)', function () {
        $id = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.meskel', 1, 17, NULL, NULL)"));

        expect(slcAs($this->owner, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$id])))->toBe('SQLSTATE 42501')
            ->and(fn () => DB::update('UPDATE sla.holidays SET confirmed_by = entered_by, confirmed_at = now() WHERE id = ?', [$id]))
            ->toThrow(QueryException::class, 'holidays_second_person');
    });

    it('take a movable date from today on, and a moon-sighting correction needs a second person again', function () {
        $date = slcToday()->addDays(40)->toDateString();
        $moved = slcToday()->addDays(41)->toDateString();
        $range = [slcToday()->toDateString(), slcToday()->addDays(60)->toDateString()];
        $eid = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.eid_al_fitr', NULL, NULL, ?::date, NULL)", [$date]));
        slcKeep($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$eid]));

        expect(slcDates(...$range))->toBe([$date])
            ->and(DB::scalar('SELECT eth_year FROM sla.holidays WHERE id = ?', [$eid]))
            ->toBe(app(EthiopianCalendar::class)->toEthiopian(CarbonImmutable::parse($date, 'Africa/Addis_Ababa'))->year);

        slcKeep($this->second, fn () => DB::select('SELECT sla.move_holiday(?::uuid, ?::date, NULL)', [$eid, $moved]));
        expect(slcDates(...$range))->toBe([])
            ->and(slcAs($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$eid])))->toBe('SQLSTATE 42501');

        slcKeep($this->owner, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$eid]));
        expect(slcDates(...$range))->toBe([$moved])
            ->and(json_decode(slcEvents('sla.holiday_moved')[0]->data, true))->toMatchArray(['from' => $date, 'date' => $moved]);
    });

    it('keep past dates read-only', function () {
        $yesterday = slcToday()->subDay()->toDateString();
        $past = (string) DB::scalar(
            "INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by, confirmed_by, confirmed_at) VALUES ('sla.holiday.fasika', ?, 2019, ?, ?, now()) RETURNING id",
            [$yesterday, $this->owner, $this->second],
        );
        $future = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.siklet', NULL, NULL, ?::date, NULL)", [slcToday()->addDays(3)->toDateString()]));

        expect(slcAs($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.mawlid', NULL, NULL, ?::date, NULL)", [$yesterday])))->toBe('SQLSTATE 55000')
            ->and(slcAs($this->owner, fn () => DB::select('SELECT sla.remove_holiday(?::uuid, NULL)', [$past])))->toBe('SQLSTATE 55000')
            ->and(slcAs($this->owner, fn () => DB::select('SELECT sla.move_holiday(?::uuid, ?::date, NULL)', [$past, slcToday()->addDay()->toDateString()])))->toBe('SQLSTATE 55000')
            ->and(slcAs($this->owner, fn () => DB::select('SELECT sla.move_holiday(?::uuid, ?::date, NULL)', [$future, $yesterday])))->toBe('SQLSTATE 55000')
            ->and(slcAs($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$past])))->toBe('SQLSTATE 55000')
            ->and(slcDates($yesterday, $yesterday))->toBe([$yesterday]);
    });

    it('stop counting when removed, and a fixed one only from its removal on', function () {
        $date = slcToday()->addDays(10)->toDateString();
        $movable = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.eid_al_adha', NULL, NULL, ?::date, NULL)", [$date]));
        $fixed = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.adwa', 6, 23, NULL, NULL)"));
        foreach ([$movable, $fixed] as $id) {
            slcKeep($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$id]));
        }
        $range = [slcToday()->toDateString(), slcToday()->addDays(400)->toDateString()];
        expect(slcDates(...$range))->toHaveCount(2);

        foreach ([$movable, $fixed] as $id) {
            slcKeep($this->second, fn () => DB::select('SELECT sla.remove_holiday(?::uuid, NULL)', [$id]));
        }

        expect(slcDates(...$range))->toBe([])
            ->and(slcEvents('sla.holiday_removed'))->toHaveCount(2)
            ->and(slcAs($this->owner, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$fixed])))->toBe('SQLSTATE P0002');
    });

    it('refuse staff who are not content owners, bad forms and long ranges', function () {
        $officer = slcStaff('Officer Slc', 'case_officer');

        expect(slcAs($officer, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.meskel', 1, 17, NULL, NULL)")))->toBe('SQLSTATE 42501')
            ->and(slcAs($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.meskel', 1, 17, '2099-01-01', NULL)")))->toBe('SQLSTATE 23514')
            ->and(slcAs($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.pagume', 13, 1, NULL, NULL)")))->toBe('SQLSTATE 23514')
            ->and(slcAs($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('Meskel', 1, 17, NULL, NULL)")))->toBe('SQLSTATE 23514')
            ->and(slcAs($this->owner, fn () => DB::select("SELECT sla.move_holiday(sla.enter_holiday('sla.holiday.meskel', 1, 17, NULL, NULL), '2099-01-01', NULL)")))->toBe('SQLSTATE 22023')
            ->and(slcAs($officer, fn () => DB::insert("INSERT INTO sla.holidays (name_key, eth_month, eth_day, entered_by) VALUES ('sla.holiday.x', 1, 1, ?)", [$officer])))->toBe('SQLSTATE 42501')
            ->and(fn () => slcDates('2026-01-01', '2029-12-31'))->toThrow(QueryException::class, 'at most 1100 days');
    });

    it('feed the working-day clocks through HolidayDates', function () {
        $date = slcToday()->addDays(5)->toDateString();
        $id = slcKeep($this->owner, fn () => DB::scalar("SELECT sla.enter_holiday('sla.holiday.timket', NULL, NULL, ?::date, NULL)", [$date]));
        slcKeep($this->second, fn () => DB::select('SELECT sla.confirm_holiday(?::uuid, NULL)', [$id]));

        expect(app(HolidayDates::class)->between(slcToday(), slcToday()->addDays(30)))->toBe([$date]);
    });
});

describe('shutdowns', function () {
    beforeEach(function () {
        $this->head = slcStaff('Head Slc', 'grievance_office_head');
        $this->deputy = slcStaff('Deputy Slc', 'shutdown_deputy');
    });

    it('are declared by the Grievance Office head with a fresh step-up, backdated up to 72 hours', function () {
        $start = CarbonImmutable::now()->subHours(71)->toIso8601String();
        $id = slcKeep($this->head, function () use ($start) {
            DB::select("SELECT access.record_step_up('sla.shutdown_declare', NULL)");

            return DB::scalar("SELECT sla.declare_shutdown('both', ?::timestamptz, ?, 'sla.shutdown.both', NULL)", [$start, SLC_REASON]);
        });

        $row = DB::selectOne('SELECT kind, backdated, declared_by, declare_step_up_id FROM sla.shutdown_declarations WHERE id = ?', [$id]);
        expect($row->kind)->toBe('both')->and($row->backdated)->toBeTrue()->and($row->declared_by)->toBe($this->head)
            ->and($row->declare_step_up_id)->not->toBeNull();

        $event = slcEvents('sla.shutdown_declared')[0];
        expect($event->actor_role)->toBe('grievance_office_head')
            ->and(json_decode($event->data, true))->toMatchArray(['backdated' => true, 'kind' => 'both', 'reason' => SLC_REASON]);
    });

    it('are not backdated when no start is given', function () {
        $id = slcDeclare($this->deputy, null);

        expect($id)->not->toStartWith('SQLSTATE');
    });

    it('refuse a start more than 72 hours back or in the future, and a missing step-up (data-model §11)', function () {
        $officer = slcStaff('Officer Two Slc', 'case_officer');

        expect(slcDeclare($this->head, CarbonImmutable::now()->subHours(73)->toIso8601String()))->toBe('SQLSTATE 23514')
            ->and(slcDeclare($this->head, CarbonImmutable::now()->addHour()->toIso8601String()))->toBe('SQLSTATE 23514')
            ->and(slcDeclare($this->head, null, false))->toBe('SQLSTATE 42501')
            ->and(slcDeclare($officer, null))->toBe('SQLSTATE 42501')
            ->and(fn () => DB::insert(
                "INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id) VALUES ('sms', ?, now(), now() - interval '73 hours', ?, 'sla.shutdown.sms', ?)",
                [$this->head, SLC_REASON, DB::scalar("INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'sla.shutdown_declare', now(), now() + interval '5 minutes') RETURNING id", [$this->head])],
            ))->toThrow(QueryException::class, 'shutdown_start_backdated_72h');
    });

    it('allow one open declaration at a time, and end with a step-up, backdated up to 72 hours', function () {
        $id = slcKeep($this->head, function () {
            DB::select("SELECT access.record_step_up('sla.shutdown_declare', NULL)");

            return DB::scalar("SELECT sla.declare_shutdown('sms', now() - interval '60 hours', ?, 'sla.shutdown.sms', NULL)", [SLC_REASON]);
        });
        $end = fn (string $endedAt, bool $stepUp = true) => slcAs($this->deputy, function () use ($id, $endedAt, $stepUp) {
            if ($stepUp) {
                DB::select("SELECT access.record_step_up('sla.shutdown_end', NULL)");
            }

            return DB::select("SELECT sla.end_shutdown(?::uuid, now() + ?::interval, 'Synthetic: SMS is back everywhere.', NULL)", [$id, $endedAt]);
        });

        expect(slcDeclare($this->deputy, null))->toBe('SQLSTATE 23505')
            ->and($end('-1 hour', false))->toBe('SQLSTATE 42501')
            ->and($end('1 hour'))->toBe('SQLSTATE 23514')
            ->and($end('-61 hours'))->toBe('SQLSTATE 23514')
            ->and($end('-73 hours'))->toBe('SQLSTATE 23514')
            ->and(slcAs($this->deputy, fn () => DB::select("SELECT sla.end_shutdown(gen_random_uuid(), NULL, 'Synthetic: nothing to end here.', NULL)")))->toBe('SQLSTATE P0002');

        slcKeep($this->deputy, function () use ($id) {
            DB::select("SELECT access.record_step_up('sla.shutdown_end', NULL)");
            DB::select("SELECT sla.end_shutdown(?::uuid, now() - interval '2 hours', 'Synthetic: SMS is back everywhere.', NULL)", [$id]);
        });

        $event = slcEvents('sla.shutdown_ended')[0];
        expect($event->actor_role)->toBe('shutdown_deputy')
            ->and(json_decode($event->data, true)['backdated'])->toBeTrue()
            ->and(slcDeclare($this->head, null))->not->toStartWith('SQLSTATE');
    });

    it('refuse an end backdated more than 72 hours, even for a long shutdown', function () {
        $grant = DB::scalar("INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'sla.shutdown_declare', now() - interval '5 days', now() - interval '5 days' + interval '5 minutes') RETURNING id", [$this->head]);
        $id = DB::scalar(
            "INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id) VALUES ('internet', ?, now() - interval '5 days', now() - interval '5 days', ?, 'sla.shutdown.internet', ?) RETURNING id",
            [$this->head, SLC_REASON, $grant],
        );
        $end = fn (string $back) => slcAs($this->head, function () use ($id, $back) {
            DB::select("SELECT access.record_step_up('sla.shutdown_end', NULL)");

            return DB::select("SELECT sla.end_shutdown(?::uuid, now() - ?::interval, 'Synthetic: the internet is back.', NULL)", [$id, $back]);
        });

        expect($end('73 hours'))->toBe('SQLSTATE 23514')
            ->and($end('71 hours'))->toBeArray();
    });

    it('take no direct writes from staff', function () {
        expect(slcAs($this->head, fn () => DB::update('UPDATE sla.shutdown_declarations SET ended_at = now()')))->toBe('SQLSTATE 42501')
            ->and(slcAs($this->head, fn () => DB::scalar('SELECT count(*) FROM sla.shutdown_declarations')))->toBe(0);
    });
});
