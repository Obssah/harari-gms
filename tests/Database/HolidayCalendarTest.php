<?php

use App\Actions\Sla\HolidayCalendar;
use App\Domain\Sla\HolidayChangeRefused;
use App\Domain\Sla\HolidayNotFound;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The holiday calendar actions (D07; issue #287; sla-escalation.md §6).
| Synthetic staff; holiday name keys as the calendar uses them.
*/

function hclStaff(string $name, ?string $role): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

function hclToday(): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay();
}

function hclYear(CarbonImmutable $day): int
{
    return app(EthiopianCalendar::class)->toEthiopian($day)->year;
}

/** What $callback throws, or null. */
function hclThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hcl');
    $this->approver = $this->staff('Approver Hcl');
    $this->owner = hclStaff('Owner A Hcl', 'content_owner');
    $this->second = hclStaff('Owner B Hcl', 'content_owner');
    $this->officer = hclStaff('Officer Hcl', 'case_officer');
    $this->calendar = new HolidayCalendar;
});

it('shows any staff member the year by date: fixed holidays on their date that year, and that year\'s movable ones', function () {
    $day = hclToday()->addDays(30);
    $year = hclYear($day);
    $genna = $this->calendar->enterFixed($this->owner, 'sla.holiday.genna', 4, 29);
    $meskel = $this->calendar->enterFixed($this->owner, 'sla.holiday.meskel', 1, 17);
    $eid = $this->calendar->enterMovable($this->owner, 'sla.holiday.eid_al_fitr', $day->toDateString());
    $this->calendar->confirm($this->second, $genna);

    $rows = $this->calendar->year($this->officer, $year);
    $byId = array_column($rows, null, 'id');
    $gregorian = fn (int $m, int $d): string => app(EthiopianCalendar::class)->toGregorian($year, $m, $d)->format('Y-m-d');

    expect(array_column($rows, 'date'))->toBe(collect($rows)->pluck('date')->sort()->values()->all())
        ->and($byId[$genna])->toBe([
            'id' => $genna, 'name_key' => 'sla.holiday.genna', 'kind' => 'fixed', 'eth_month' => 4, 'eth_day' => 29,
            'date' => $gregorian(4, 29), 'confirmed' => true, 'entered_by_name' => 'Owner A Hcl', 'confirmed_by_name' => 'Owner B Hcl', 'editable' => true,
        ])
        ->and([$byId[$meskel]['date'], $byId[$meskel]['confirmed'], $byId[$meskel]['confirmed_by_name']])->toBe([$gregorian(1, 17), false, null])
        ->and([$byId[$eid]['kind'], $byId[$eid]['date'], $byId[$eid]['eth_month'], $byId[$eid]['editable']])->toBe(['movable', $day->toDateString(), null, true])
        ->and(array_column($this->calendar->year($this->officer, $year + 1), 'id'))->toEqualCanonicalizing([$genna, $meskel]);
});

it('marks a movable holiday that has passed as read-only, and leaves out removed ones', function () {
    $past = hclToday()->subDays(3);
    DB::insert(
        "INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by) VALUES ('sla.holiday.eid_al_adha', ?, ?, ?)",
        [$past->toDateString(), hclYear($past), $this->owner->id],
    );
    $removed = $this->calendar->enterFixed($this->owner, 'sla.holiday.timket', 5, 11);
    $this->calendar->remove($this->second, $removed);

    $rows = $this->calendar->year($this->officer, hclYear($past));
    $today = $this->calendar->enterMovable($this->owner, 'sla.holiday.mawlid', hclToday()->toDateString());
    $todayRow = collect($this->calendar->year($this->officer, hclYear(hclToday())))->firstWhere('id', $today);

    expect(array_column($rows, 'editable', 'name_key'))->toBe(['sla.holiday.eid_al_adha' => false])
        ->and($todayRow['editable'] ?? null)->toBeTrue()
        ->and(fn () => $this->calendar->remove($this->owner, $removed))->toThrow(HolidayNotFound::class);
});

it('moves a movable holiday, which needs a second person again, and removes one', function () {
    $day = hclToday()->addDays(20)->toDateString();
    $moved = hclToday()->addDays(21)->toDateString();
    $eid = $this->calendar->enterMovable($this->owner, 'sla.holiday.eid_al_fitr', $day);
    $this->calendar->confirm($this->second, $eid);
    $this->calendar->move($this->second, $eid, $moved);

    $row = fn (): ?array => collect($this->calendar->year($this->officer, hclYear(CarbonImmutable::parse($moved))))->firstWhere('id', $eid);
    expect([$row()['date'] ?? null, $row()['confirmed'] ?? null, $row()['entered_by_name'] ?? null])->toBe([$moved, false, 'Owner B Hcl'])
        ->and(hclThrown(fn () => $this->calendar->confirm($this->second, $eid)))->toBeInstanceOf(HolidayChangeRefused::class);

    $this->calendar->confirm($this->owner, $eid);
    $this->calendar->remove($this->owner, $eid);
    expect($row())->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action IN ('sla.holiday_entered', 'sla.holiday_confirmed', 'sla.holiday_moved', 'sla.holiday_removed') AND subject = ?", ['sla.holidays:'.$eid]))
        ->toBe(5);
});

it('lets only a content owner change the calendar, and a second one confirm', function () {
    $id = $this->calendar->enterFixed($this->owner, 'sla.holiday.adwa', 6, 23);
    $officer = hclThrown(fn () => $this->calendar->enterFixed($this->officer, 'sla.holiday.labour', 8, 23));
    $self = hclThrown(fn () => $this->calendar->confirm($this->owner, $id));

    expect($officer)->toBeInstanceOf(HolidayChangeRefused::class)
        ->and($officer?->getMessage())->toBe('Only a content owner keeps the holiday calendar.')
        ->and($self)->toBeInstanceOf(HolidayChangeRefused::class)
        ->and($self?->getMessage())->toContain('second content owner')
        ->and(hclThrown(fn () => $this->calendar->confirm($this->officer, $id)))->toBeInstanceOf(HolidayChangeRefused::class)
        ->and(hclThrown(fn () => $this->calendar->remove($this->officer, $id)))->toBeInstanceOf(HolidayChangeRefused::class);
});

it('refuses what the calendar cannot hold', function (Closure $call, string $class) {
    $fixed = $this->calendar->enterFixed($this->owner, 'sla.holiday.genna', 4, 29);

    expect(hclThrown(fn () => $call($this->calendar, $this->owner, $fixed)))->toBeInstanceOf($class);
})->with([
    'a past movable date' => [fn ($c, $o) => $c->enterMovable($o, 'sla.holiday.eid_al_fitr', hclToday()->subDay()->toDateString()), InvalidArgumentException::class],
    'a date that is not one' => [fn ($c, $o) => $c->enterMovable($o, 'sla.holiday.eid_al_fitr', '2027-02-30'), InvalidArgumentException::class],
    'a date in another form' => [fn ($c, $o) => $c->enterMovable($o, 'sla.holiday.eid_al_fitr', '30/01/2027'), InvalidArgumentException::class],
    'a fixed day in Pagume' => [fn ($c, $o) => $c->enterFixed($o, 'sla.holiday.pagume', 13, 1), InvalidArgumentException::class],
    'a day 31' => [fn ($c, $o) => $c->enterFixed($o, 'sla.holiday.x', 1, 31), InvalidArgumentException::class],
    'a name that is not a key' => [fn ($c, $o) => $c->enterFixed($o, 'Genna', 4, 29), InvalidArgumentException::class],
    'the same holiday twice' => [fn ($c, $o) => $c->enterFixed($o, 'sla.holiday.genna', 4, 29), InvalidArgumentException::class],
    'moving a fixed holiday' => [fn ($c, $o, $id) => $c->move($o, $id, hclToday()->addDays(5)->toDateString()), InvalidArgumentException::class],
    'an unknown id' => [fn ($c, $o) => $c->confirm($o, '00000000-0000-7000-8000-000000000000'), HolidayNotFound::class],
    'an id that is not one' => [fn ($c, $o) => $c->remove($o, 'genna'), HolidayNotFound::class],
    'moving to a bad date' => [fn ($c, $o, $id) => $c->move($o, $id, 'soon'), InvalidArgumentException::class],
    'a year off the calendar' => [fn ($c, $o) => $c->year($o, 1999), InvalidArgumentException::class],
    'a year past it' => [fn ($c, $o) => $c->year($o, 2101), InvalidArgumentException::class],
]);

it('refuses to move a holiday into the past', function () {
    $eid = $this->calendar->enterMovable($this->owner, 'sla.holiday.eid_al_fitr', hclToday()->addDays(3)->toDateString());

    expect(hclThrown(fn () => $this->calendar->move($this->owner, $eid, hclToday()->subDay()->toDateString())))
        ->toBeInstanceOf(InvalidArgumentException::class)
        ->and(hclThrown(fn () => $this->calendar->move($this->owner, $eid, hclToday()->subDay()->toDateString()))?->getMessage())
        ->toBe('Past dates are read-only.');
});

it('lets the staff site read a year, and the citizen site not work out holiday dates (issue #414)', function () {
    $genna = $this->calendar->enterFixed($this->owner, 'sla.holiday.genna', 4, 29);
    $year = hclYear(hclToday());

    $rows = $this->asRole('gms_staff', $this->officer->id, fn () => $this->calendar->year($this->officer, $year));

    expect(array_column($rows, 'id'))->toBe([$genna])
        ->and($this->asRole('gms_citizen', null, fn () => $this->isDenied(fn () => DB::select('SELECT sla.gregorian_of(2019, 1, 1)'))))->toBeTrue()
        ->and(DB::select(
            "SELECT r.rolname, has_function_privilege(r.rolname, 'sla.gregorian_of(integer, integer, integer)', 'EXECUTE') AS dates,
                    has_function_privilege(r.rolname, 'sla.local_today()', 'EXECUTE') AS today
             FROM pg_roles r WHERE r.rolname IN ('gms_staff', 'gms_citizen', 'gms_worker') ORDER BY r.rolname",
        ))->toEqual([
            (object) ['rolname' => 'gms_citizen', 'dates' => false, 'today' => false],
            (object) ['rolname' => 'gms_staff', 'dates' => true, 'today' => true],
            (object) ['rolname' => 'gms_worker', 'dates' => false, 'today' => false],
        ]);
});
