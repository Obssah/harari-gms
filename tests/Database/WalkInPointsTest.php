<?php

use App\Actions\Directory\WalkInPoints;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Walk-in locations (A29, D01; issue #350; Q135). Synthetic offices and
| places only; the translated name is a sample, not an approved
| translation.
*/

/** A member of staff with $role over the region. */
function wlkStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function wlk(): WalkInPoints
{
    return new WalkInPoints;
}

/** What $callback throws, as "Class: message", or ''. */
function wlkThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

/** A GET request answered as gms_citizen. */
function wlkGet(string $uri, array $headers = []): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->getJson($uri, $headers));
}

/** The SQLSTATE of a statement as the owner, in its own savepoint; '' when it passes. */
function wlkState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Wlk');
    $this->approver = $this->staff('Approver Wlk');
    $this->owner = wlkStaff('Owner Wlk', 'content_owner');
    $this->officer = wlkStaff('Officer Wlk', 'case_officer');
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-WLK1', 'Woreda wlk', 'urban') RETURNING id");
    $this->otherWoreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-WLK2', 'Second woreda wlk', 'rural') RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WLK1', 'Kebele wlk') RETURNING id", [$this->woreda]);
    $this->farKebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-WLK2', 'Far kebele wlk') RETURNING id", [$this->otherWoreda]);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id) VALUES ('OFF-WLK-A', 'Woreda office wlk', ?) RETURNING id", [$this->woreda]);
    $this->region = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-WLK-R', 'Regional office wlk') RETURNING id");
});

it('lets a content owner add a walk-in location, audited, and any staff member list it', function () {
    $id = wlk()->add($this->owner, $this->office, $this->kebele, [5, 1, 3, 1], '08:30', '12:30');

    expect(wlk()->list($this->officer))->toBe([[
        'id' => $id,
        'office_id' => $this->office,
        'office_code' => 'OFF-WLK-A',
        'office_name' => 'Woreda office wlk',
        'kebele_id' => $this->kebele,
        'kebele_name' => 'Kebele wlk',
        'days' => [1, 3, 5],
        'opens' => '08:30',
        'closes' => '12:30',
        'active' => true,
    ]])
        ->and(DB::scalar("SELECT action || ' ' || subject FROM audit.events WHERE subject = ?", ["directory.walk_in_points:{$id}"]))
        ->toBe("directory.created directory.walk_in_points:{$id}");
});

it('changes the days, times and active state, never the office or kebele, with an audit event', function () {
    $id = wlk()->add($this->owner, $this->office, null, [1, 2, 3, 4, 5], '08:00', '17:00');
    wlk()->change($this->owner, $id, ['days' => [6], 'opens' => '09:00', 'closes' => '11:00']);
    wlk()->change($this->owner, $id, ['active' => false]);

    expect(wlk()->list($this->owner)[0])->toMatchArray(['days' => [6], 'opens' => '09:00', 'closes' => '11:00', 'active' => false])
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE subject = ? AND action = 'directory.updated'", ["directory.walk_in_points:{$id}"]))->toBe(2)
        ->and(test()->asRole('gms_staff', $this->owner->id, fn () => wlkState('UPDATE directory.walk_in_points SET office_id = ? WHERE id = ?', [$this->region, $id])))->toBe('42501')
        ->and(test()->asRole('gms_staff', $this->owner->id, fn () => wlkState('DELETE FROM directory.walk_in_points WHERE id = ?', [$id])))->toBe('42501');
});

it('lists active locations first, then by office and kebele', function () {
    $closed = wlk()->add($this->owner, $this->office, null, [1], '08:00', '09:00');
    wlk()->change($this->owner, $closed, ['active' => false]);
    $desk = wlk()->add($this->owner, $this->office, $this->kebele, [2], '08:00', '09:00');
    $regional = wlk()->add($this->owner, $this->region, $this->farKebele, [3], '08:00', '09:00');
    $main = wlk()->add($this->owner, $this->region, null, [3], '08:00', '09:00');

    expect(array_column(wlk()->list($this->owner), 'id'))->toBe([$desk, $main, $regional, $closed]);
});

it('stores the days sorted and without repeats, and moves updated_at on a change', function () {
    $id = wlk()->add($this->owner, $this->office, null, [5, 1, 3, 1], '08:00', '12:00');
    DB::update("UPDATE directory.walk_in_points SET updated_at = '2020-01-01T00:00:00Z' WHERE id = ?", [$id]);
    wlk()->change($this->owner, $id, ['opens' => '09:00']);

    expect(DB::scalar('SELECT days::text FROM directory.walk_in_points WHERE id = ?', [$id]))->toBe('{1,3,5}')
        ->and((bool) DB::scalar("SELECT updated_at > '2020-01-02T00:00:00Z' FROM directory.walk_in_points WHERE id = ?", [$id]))->toBeTrue();
});

it('keeps one walk-in location per office without a kebele', function () {
    wlk()->add($this->owner, $this->office, null, [1], '08:00', '12:00');

    expect(wlkThrown(fn () => wlk()->add($this->owner, $this->office, null, [2], '13:00', '15:00')))
        ->toBe('DirectoryCodeTaken: This office already has a walk-in location at this kebele.');
});

it('refuses a direct insert or update by staff who are not content owners', function () {
    $id = wlk()->add($this->owner, $this->office, null, [1], '08:00', '12:00');

    expect(test()->asRole('gms_staff', $this->officer->id, fn () => wlkState(
        "INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{1}', '08:00', '09:00')",
        [$this->region],
    )))->toBe('42501')
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => DB::update(
            'UPDATE directory.walk_in_points SET active = false WHERE id = ?', [$id],
        )))->toBe(0)
        ->and(wlk()->list($this->owner)[0]['active'])->toBeTrue();
});

it('lets only a content owner add or change one', function () {
    $id = wlk()->add($this->owner, $this->office, null, [1], '08:00', '12:00');

    expect(wlkThrown(fn () => wlk()->add($this->officer, $this->region, null, [1], '08:00', '12:00')))
        ->toBe('DirectoryChangeRefused: Only a content owner keeps the walk-in locations.')
        ->and(wlkThrown(fn () => wlk()->change($this->officer, $id, ['active' => false])))
        ->toBe('DirectoryChangeRefused: Only a content owner keeps the walk-in locations.');
});

it('refuses what a walk-in location cannot be', function (Closure $call, string $expected) {
    wlk()->add($this->owner, $this->office, $this->kebele, [1], '08:00', '12:00');

    expect(wlkThrown(fn () => $call($this)))->toStartWith($expected);
})->with([
    'no day' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [], '08:00', '12:00'), 'InvalidArgumentException: A walk-in location needs'],
    'day 0' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [0, 1], '08:00', '12:00'), 'InvalidArgumentException'],
    'day 8' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [8], '08:00', '12:00'), 'InvalidArgumentException'],
    'bad time' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [1], '8:00', '12:00'), 'InvalidArgumentException'],
    'hour 24' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [1], '08:00', '24:00'), 'InvalidArgumentException'],
    'closes first' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [1], '12:00', '08:00'), 'InvalidArgumentException'],
    'closes at opening' => [fn ($t) => wlk()->add($t->owner, $t->region, null, [1], '12:00', '12:00'), 'InvalidArgumentException'],
    'kebele in another woreda' => [fn ($t) => wlk()->add($t->owner, $t->office, $t->farKebele, [1], '08:00', '12:00'), 'InvalidArgumentException'],
    'same office and kebele' => [fn ($t) => wlk()->add($t->owner, $t->office, $t->kebele, [2], '09:00', '10:00'), 'DirectoryCodeTaken'],
    'unknown office' => [fn ($t) => wlk()->add($t->owner, '00000000-0000-7000-8000-000000000000', null, [1], '08:00', '12:00'), 'InvalidArgumentException'],
    'office not a uuid' => [fn ($t) => wlk()->add($t->owner, 'OFF-WLK-A', null, [1], '08:00', '12:00'), 'DirectoryEntryNotFound: No such office.'],
    'kebele not a uuid' => [fn ($t) => wlk()->add($t->owner, $t->office, 'K-WLK1', [1], '08:00', '12:00'), 'DirectoryEntryNotFound: No such kebele.'],
    'unknown point' => [fn ($t) => wlk()->change($t->owner, '00000000-0000-7000-8000-000000000000', ['active' => false]), 'DirectoryEntryNotFound: No such walk-in location.'],
    'point not a uuid' => [fn ($t) => wlk()->change($t->owner, 'x', ['active' => false]), 'DirectoryEntryNotFound: No such walk-in location.'],
    'no change' => [fn ($t) => wlk()->change($t->owner, (string) DB::scalar('SELECT id FROM directory.walk_in_points'), []), 'InvalidArgumentException'],
    'bad new days' => [fn ($t) => wlk()->change($t->owner, (string) DB::scalar('SELECT id FROM directory.walk_in_points'), ['days' => [9]]), 'InvalidArgumentException'],
    'closing moved before opening' => [fn ($t) => wlk()->change($t->owner, (string) DB::scalar('SELECT id FROM directory.walk_in_points'), ['closes' => '07:00']), 'InvalidArgumentException'],
]);

it('lets a regional office keep a desk in any kebele', function () {
    $id = wlk()->add($this->owner, $this->region, $this->farKebele, [1], '08:00', '12:00');

    expect(wlk()->list($this->owner)[0]['id'])->toBe($id);
});

it('keeps the table to its rules on a row written without the action', function () {
    $insert = fn (string $days, string $opens = '08:00', string $closes = '12:00'): string => wlkState(
        'INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, ?::smallint[], ?::time, ?::time)',
        [$this->region, $days, $opens, $closes],
    );

    expect($insert('{1,2}'))->toBe('')
        ->and($insert('{}'))->toBe('23514')
        ->and($insert('{0}'))->toBe('23514')
        ->and($insert('{8}'))->toBe('23514')
        ->and($insert('{1,NULL}'))->toBe('23514')
        ->and($insert('{1,1,1,1,1,1,1,1}'))->toBe('23514')
        ->and($insert('{1}', '12:00', '12:00'))->toBe('23514')
        ->and(wlkState('TRUNCATE directory.walk_in_points CASCADE'))->toBe('42501');
});

it('shows the citizen the active locations of active offices, by woreda, office and kebele, with translated names', function () {
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.offices', ?, 'name', 'om', 'Synthetic sample: Waajjira aanaa', 'Woreda office wlk', 'approved', ?, ?, now())",
        [$this->office, $this->granter, $this->approver],
    );
    wlk()->add($this->owner, $this->office, $this->kebele, [6, 1], '08:30', '12:30');
    wlk()->add($this->owner, $this->office, null, [1, 2, 3, 4, 5], '08:00', '17:00');
    DB::insert("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{3,1,1}', '09:00', '10:00')", [$this->region]);
    $closed = wlk()->add($this->owner, $this->region, $this->farKebele, [1], '09:00', '10:00');
    wlk()->change($this->owner, $closed, ['active' => false]);
    $retiredOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id, active) VALUES ('OFF-WLK-X', 'Closed office wlk', ?, false) RETURNING id", [$this->woreda]);
    DB::insert("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{1}', '08:00', '09:00')", [$retiredOffice]);
    $quietKebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name, active) VALUES (?, 'K-WLK3', 'Retired kebele wlk', false) RETURNING id", [$this->woreda]);
    DB::insert("INSERT INTO directory.walk_in_points (office_id, kebele_id, days, opens, closes) VALUES (?, ?, '{1}', '08:00', '09:00')", [$this->office, $quietKebele]);

    $response = wlkGet('/api/v1/walk-in-points?lang=om')->assertOk()->assertHeader('Content-Language', 'om');

    expect($response->json('points'))->toBe([
        [
            'office_code' => 'OFF-WLK-R', 'office_name' => 'Regional office wlk', 'office_name_lang' => 'en',
            'woreda_code' => null, 'woreda_name' => null, 'woreda_name_lang' => null,
            'kebele_code' => null, 'kebele_name' => null, 'kebele_name_lang' => null,
            'days' => [1, 3], 'opens' => '09:00', 'closes' => '10:00',
        ],
        [
            'office_code' => 'OFF-WLK-A', 'office_name' => 'Synthetic sample: Waajjira aanaa', 'office_name_lang' => 'om',
            'woreda_code' => 'W-WLK1', 'woreda_name' => 'Woreda wlk', 'woreda_name_lang' => 'en',
            'kebele_code' => null, 'kebele_name' => null, 'kebele_name_lang' => null,
            'days' => [1, 2, 3, 4, 5], 'opens' => '08:00', 'closes' => '17:00',
        ],
        [
            'office_code' => 'OFF-WLK-A', 'office_name' => 'Synthetic sample: Waajjira aanaa', 'office_name_lang' => 'om',
            'woreda_code' => 'W-WLK1', 'woreda_name' => 'Woreda wlk', 'woreda_name_lang' => 'en',
            'kebele_code' => 'K-WLK1', 'kebele_name' => 'Kebele wlk', 'kebele_name_lang' => 'en',
            'days' => [1, 6], 'opens' => '08:30', 'closes' => '12:30',
        ],
    ]);
});

it('gives a regional office desk the woreda of its kebele', function () {
    wlk()->add($this->owner, $this->region, $this->farKebele, [2], '08:00', '12:00');

    expect(wlkGet('/api/v1/walk-in-points?lang=en')->json('points.0'))->toMatchArray([
        'office_code' => 'OFF-WLK-R', 'woreda_code' => 'W-WLK2', 'kebele_code' => 'K-WLK2',
    ]);
});

it('lets caches keep the list for five minutes, one copy per language', function () {
    $response = wlkGet('/api/v1/walk-in-points')->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($response->json('points'))->toBe([]);
});

/** The Addis Ababa day $days from today, Y-m-d. */
function wlkDay(int $days): string
{
    return (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer)::text", [$days]);
}

/** A movable holiday $days from today, confirmed unless $confirmed is false, removed when $removed. */
function wlkHoliday(int $days, string $key, bool $confirmed = true, bool $removed = false): void
{
    DB::insert(
        'INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by, confirmed_by, confirmed_at, removed_by, removed_at)
         VALUES (?, ?::date, 2019, ?, ?, CASE WHEN ? THEN now() END, ?, CASE WHEN ? THEN now() END)',
        [$key, wlkDay($days), test()->granter, $confirmed ? test()->approver : null, $confirmed,
            $removed ? test()->approver : null, $removed],
    );
}

it('gives the citizen the confirmed public holidays from today to 30 days ahead, soonest first', function () {
    wlkHoliday(30, 'sla.holiday.wlk_last');
    wlkHoliday(4, 'sla.holiday.wlk_soon');
    wlkHoliday(0, 'sla.holiday.wlk_today');
    wlkHoliday(31, 'sla.holiday.wlk_too_far');
    wlkHoliday(-1, 'sla.holiday.wlk_yesterday');
    wlkHoliday(6, 'sla.holiday.wlk_unconfirmed', confirmed: false);
    wlkHoliday(8, 'sla.holiday.wlk_removed', removed: true);
    wlkHoliday(4, 'sla.holiday.wlk_same_day');

    expect(wlkGet('/api/v1/walk-in-points')->assertOk()->json('closed_on'))->toBe([wlkDay(0), wlkDay(4), wlkDay(30)]);
});

it('gives the citizen no closed day when no holiday is near', function () {
    wlkHoliday(45, 'sla.holiday.wlk_later');

    expect(wlkGet('/api/v1/walk-in-points')->assertOk()->json('closed_on'))->toBe([]);
});

it('keeps the closed days to the citizen site', function (string $role) {
    expect(test()->asRole($role, null, fn () => wlkState('SELECT citizen.walk_in_closed_days()')))->toBe('42501');
})->with(['gms_staff', 'gms_worker']);
