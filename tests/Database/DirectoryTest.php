<?php

use Database\Seeders\DirectorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The directory (issue #86; data-model.md §3.6). Synthetic data only.
| Staff statements run as gms_staff with app.staff_id set, as on the site.
*/

/** @param  list<string>  $roles */
function dirStaff(string $name, array $roles): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return $id;
}

/** Run $sql as gms_staff for $staffId; the SQLSTATE, or '' on success. Always rolled back. */
function dirCode(?string $staffId, string $sql, array $bindings = [], string $role = 'gms_staff'): string
{
    return test()->asRole($role, $staffId, function () use ($sql, $bindings): string {
        try {
            DB::statement($sql, $bindings);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
}

/** Run $callback as gms_staff for $staffId, then read the audit events it wrote as the superuser. Rolled back. */
function dirEvents(string $staffId, Closure $callback, string $action): array
{
    return test()->asRole('gms_staff', $staffId, function () use ($callback, $action): array {
        $callback();
        DB::statement('RESET ROLE');

        return DB::select('SELECT actor_kind, actor_ref, actor_role, subject, data FROM audit.events WHERE action = ? ORDER BY id', [$action]);
    });
}

function dirWoreda(string $code, bool $active = true): string
{
    return (string) DB::scalar(
        "INSERT INTO directory.woredas (code, name, kind, active) VALUES (?, 'Synthetic woreda', 'urban', ?) RETURNING id",
        [$code, $active],
    );
}

function dirKebele(string $woreda, string $code, bool $active = true): string
{
    return (string) DB::scalar(
        "INSERT INTO directory.kebeles (woreda_id, code, name, active) VALUES (?, ?, 'Synthetic kebele', ?) RETURNING id",
        [$woreda, $code, $active],
    );
}

/** A position in a fresh synthetic office and unit. */
function dirPosition(string $code, ?string $parent = null): string
{
    $office = DB::scalar("INSERT INTO directory.offices (code, name) VALUES (?, 'Synthetic office') RETURNING id", ['O-'.$code]);
    $unit = DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, 'P-1', 'Synthetic post', 5, ?) RETURNING id",
        [$unit, $parent],
    );
}

function dirOfficial(string $position): string
{
    return (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name) VALUES (?, 'Synthetic official') RETURNING id", [$position]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dir');
    $this->approver = $this->staff('Approver Dir');
    $this->owner = dirStaff('Content Owner Dir', ['content_owner']);
    $this->admin = dirStaff('Admin Dir', ['administrator']);
    $this->admin2 = dirStaff('Admin Two Dir', ['administrator']);
    $this->officer = dirStaff('Officer Dir', ['case_officer']);
});

it('lets the content owner add a woreda and a kebele, and audits each', function () {
    $events = dirEvents($this->owner, function () {
        $w = DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-NEW', 'New woreda', 'rural') RETURNING id");
        DB::insert("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-01', 'New kebele')", [$w]);
    }, 'directory.created');

    expect($events)->toHaveCount(2)
        ->and($events[0]->actor_kind)->toBe('staff')
        ->and($events[0]->actor_ref)->toBe($this->owner)
        ->and($events[0]->actor_role)->toBe('content_owner')
        ->and($events[0]->subject)->toStartWith('directory.woredas:')
        ->and(json_decode($events[0]->data, true)['changes'])->toMatchArray(['code' => 'W-NEW', 'kind' => 'rural'])
        ->and($events[1]->subject)->toStartWith('directory.kebeles:');
});

it('refuses inserts and changes from staff who are not the content owner', function () {
    $w = dirWoreda('W-ONE');

    foreach ([$this->officer, $this->admin] as $staff) {
        expect(dirCode($staff, "INSERT INTO directory.woredas (code, name, kind) VALUES ('W-X', 'X woreda', 'urban')"))->toBe('42501')
            ->and(test()->asRole('gms_staff', $staff, fn () => DB::update("UPDATE directory.woredas SET name = 'Renamed' WHERE id = ?", [$w])))->toBe(0);
    }

    expect(DB::scalar('SELECT name FROM directory.woredas WHERE id = ?', [$w]))->toBe('Synthetic woreda');
});

it('refuses the content owner once the role has ended or the account is disabled', function () {
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->owner]);
    expect(dirCode($this->owner, "INSERT INTO directory.woredas (code, name, kind) VALUES ('W-X', 'X woreda', 'urban')"))->toBe('42501');

    $other = dirStaff('Owner Disabled Dir', ['content_owner']);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$other]);
    expect(dirCode($other, "INSERT INTO directory.woredas (code, name, kind) VALUES ('W-Y', 'Y woreda', 'urban')"))->toBe('42501');
});

it('never lets anyone on the site delete a row, change a code or move a row to another parent', function () {
    $w = dirWoreda('W-ONE');
    $w2 = dirWoreda('W-TWO');
    $k = dirKebele($w, 'K-01');

    expect(dirCode($this->owner, 'DELETE FROM directory.kebeles WHERE id = ?', [$k]))->toBe('42501')
        ->and(dirCode($this->owner, "UPDATE directory.woredas SET code = 'W-OTHER' WHERE id = ?", [$w]))->toBe('42501')
        ->and(dirCode($this->owner, 'UPDATE directory.kebeles SET woreda_id = ? WHERE id = ?', [$w2, $k]))->toBe('42501')
        ->and(dirCode($this->owner, 'UPDATE directory.woredas SET created_at = now() WHERE id = ?', [$w]))->toBe('42501')
        ->and(dirCode(null, 'DELETE FROM directory.woredas WHERE id = ?', [$w], 'gms_worker'))->toBe('42501');
});

it('audits only the columns that changed, and nothing for an empty change', function () {
    $w = dirWoreda('W-ONE');

    $events = dirEvents($this->owner, function () use ($w) {
        DB::update("UPDATE directory.woredas SET name = 'Renamed woreda', active = false WHERE id = ?", [$w]);
        DB::update("UPDATE directory.woredas SET name = 'Renamed woreda' WHERE id = ?", [$w]);
    }, 'directory.updated');

    expect($events)->toHaveCount(1)
        ->and(json_decode($events[0]->data, true)['changes'])->toBe([
            'name' => ['Synthetic woreda', 'Renamed woreda'],
            'active' => [true, false],
        ]);
});

it('stamps updated_at on a change', function () {
    $w = dirWoreda('W-ONE');
    DB::update("UPDATE directory.woredas SET updated_at = now() - interval '1 day' WHERE id = ?", [$w]);

    test()->asRole('gms_staff', $this->owner, function () use ($w) {
        DB::update("UPDATE directory.woredas SET name = 'Renamed woreda' WHERE id = ?", [$w]);
        expect(DB::scalar('SELECT updated_at > now() - interval \'1 minute\' FROM directory.woredas WHERE id = ?', [$w]))->toBeTrue();
    });
});

it('lets every staff member and the worker read the directory', function () {
    dirWoreda('W-ONE');

    expect(test()->asRole('gms_staff', $this->officer, fn () => DB::scalar('SELECT count(*) FROM directory.woredas')))->toBe(1)
        ->and(test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT count(*) FROM directory.woredas')))->toBe(1);
});

it('gives the citizen site the active places and referrals, and no table', function () {
    $w = dirWoreda('W-ONE');
    dirKebele($w, 'K-01');
    dirKebele($w, 'K-02', active: false);
    dirWoreda('W-TWO');
    $off = dirWoreda('W-OFF', active: false);
    dirKebele($off, 'K-01');
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact) VALUES ('R-ON', 'police', 'Synthetic police', 'Synthetic contact'), ('R-OFF', 'court', 'Synthetic court', 'Synthetic contact')");
    DB::update("UPDATE directory.referral_destinations SET active = false WHERE code = 'R-OFF'");

    $places = test()->asRole('gms_citizen', null, fn () => DB::select('SELECT woreda_code, kebele_code FROM citizen.geography()'));
    $referrals = test()->asRole('gms_citizen', null, fn () => DB::select('SELECT code FROM citizen.referral_destinations()'));

    expect(array_map(fn ($r) => [$r->woreda_code, $r->kebele_code], $places))->toBe([['W-ONE', 'K-01'], ['W-TWO', null]])
        ->and(array_column($referrals, 'code'))->toBe(['R-ON'])
        ->and(dirCode(null, 'SELECT * FROM directory.woredas', [], 'gms_citizen'))->toBe('42501')
        ->and(dirCode(null, 'SELECT * FROM directory.referral_destinations', [], 'gms_citizen'))->toBe('42501');
});

it('lets only an administrator link an official to a staff account, and audits it', function () {
    $official = dirOfficial(dirPosition('ONE'));

    expect(dirCode($this->owner, 'SELECT directory.link_official(?, ?, NULL)', [$official, $this->officer]))->toBe('42501')
        ->and(dirCode($this->owner, 'UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [$this->officer, $official]))->toBe('42501')
        ->and(dirCode($this->officer, 'SELECT directory.link_official(?, ?, NULL)', [$official, $this->officer]))->toBe('42501');

    $events = dirEvents($this->admin, function () use ($official) {
        DB::select("SELECT directory.link_official(?, ?, '192.0.2.10')", [$official, $this->officer]);
        DB::select("SELECT directory.link_official(?, ?, '192.0.2.10')", [$official, $this->officer]);
        expect(DB::scalar('SELECT staff_user_id FROM directory.officials WHERE id = ?', [$official]))->toBe($this->officer);
    }, 'directory.official_linked');

    expect($events)->toHaveCount(1)
        ->and($events[0]->actor_ref)->toBe($this->admin)
        ->and($events[0]->actor_role)->toBe('administrator')
        ->and(json_decode($events[0]->data, true))->toBe(['to' => $this->officer, 'from' => null]);

    // The link alone writes no directory.updated event.
    $updated = dirEvents($this->admin, fn () => DB::select('SELECT directory.link_official(?, ?, NULL)', [$official, $this->officer]), 'directory.updated');
    expect($updated)->toBe([]);
});

it('never lets an administrator change a link that involves their own account', function () {
    $official = dirOfficial(dirPosition('ONE'));

    expect(dirCode($this->admin, 'SELECT directory.link_official(?, ?, NULL)', [$official, $this->admin]))->toBe('42501');

    DB::update('UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [$this->admin, $official]);
    expect(dirCode($this->admin, 'SELECT directory.link_official(?, NULL, NULL)', [$official]))->toBe('42501')
        ->and(dirCode($this->admin2, 'SELECT directory.link_official(?, NULL, NULL)', [$official]))->toBe('');
});

it('refuses a link to a disabled or unknown account, an unknown official, or an account already linked', function () {
    $one = dirOfficial(dirPosition('ONE'));
    $two = dirOfficial(dirPosition('TWO'));
    $disabled = dirStaff('Disabled Dir', []);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled]);
    DB::update('UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [$this->officer, $one]);

    expect(dirCode($this->admin, 'SELECT directory.link_official(?, ?, NULL)', [$two, $disabled]))->toBe('22023')
        ->and(dirCode($this->admin, 'SELECT directory.link_official(?, ?, NULL)', [$two, '00000000-0000-7000-8000-000000000999']))->toBe('22023')
        ->and(dirCode($this->admin, 'SELECT directory.link_official(?, ?, NULL)', ['00000000-0000-7000-8000-000000000998', $this->officer]))->toBe('P0002')
        ->and(dirCode($this->admin, 'SELECT directory.link_official(?, ?, NULL)', [$two, $this->officer]))->toBe('23505');
});

it('refuses a position that reports to itself, directly or through its managers', function () {
    $top = dirPosition('TOP');
    $mid = dirPosition('MID', $top);
    $low = dirPosition('LOW', $mid);

    expect(dirCode($this->owner, 'UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$low, $top]))->toBe('23514')
        ->and(dirCode($this->owner, 'UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$top, $top]))->toBe('23514')
        ->and(dirCode($this->owner, 'UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$top, $low]))->toBe('');
});

it('keeps a case inside real, active places, with its kebele in its woreda', function () {
    $w = dirWoreda('W-ONE');
    $w2 = dirWoreda('W-TWO');
    $k = dirKebele($w, 'K-01');
    $k2 = dirKebele($w2, 'K-01');
    $oldWoreda = dirWoreda('W-OLD', active: false);
    $oldKebele = dirKebele($w, 'K-09', active: false);
    $case = $this->case('GMS-2019-086001', null);

    $set = function (?string $woreda, ?string $kebele) use ($case): string {
        DB::beginTransaction();
        try {
            DB::update('UPDATE cases.cases SET woreda_id = ?, kebele_id = ? WHERE id = ?', [$woreda, $kebele, $case]);
            DB::rollBack();

            return '';
        } catch (QueryException $e) {
            DB::rollBack();

            return (string) $e->getCode();
        }
    };

    expect($set($w, $k))->toBe('')
        ->and($set($w, null))->toBe('')
        ->and($set($w, $k2))->toBe('23503')
        ->and($set(null, $k))->toBe('23514')
        ->and($set('00000000-0000-7000-8000-000000000997', null))->toBe('23503')
        ->and($set($oldWoreda, null))->toBe('22023')
        ->and($set($w, $oldKebele))->toBe('22023');
});

it('leaves a case alone when its place is later deactivated', function () {
    $w = dirWoreda('W-ONE');
    $k = dirKebele($w, 'K-01');
    $case = $this->case('GMS-2019-086002', null);
    DB::update('UPDATE cases.cases SET woreda_id = ?, kebele_id = ? WHERE id = ?', [$w, $k, $case]);
    DB::update('UPDATE directory.kebeles SET active = false WHERE id = ?', [$k]);
    DB::update('UPDATE directory.woredas SET active = false WHERE id = ?', [$w]);

    DB::update("UPDATE cases.cases SET description = 'Synthetic: still editable.', description_language = 'en' WHERE id = ?", [$case]);
    // A write that keeps the same place, as a full-row save does, is not refused.
    DB::update('UPDATE cases.cases SET woreda_id = ?, kebele_id = ? WHERE id = ?', [$w, $k, $case]);

    expect(DB::scalar('SELECT kebele_id FROM cases.cases WHERE id = ?', [$case]))->toBe($k);
});

it('seeds the synthetic directory, and seeding again changes nothing', function () {
    $this->seed(DirectorySeeder::class);
    $counts = fn () => DB::selectOne('SELECT
        (SELECT count(*) FROM directory.woredas) AS woredas,
        (SELECT count(*) FROM directory.woredas WHERE kind = \'urban\') AS urban,
        (SELECT count(*) FROM directory.kebeles) AS kebeles,
        (SELECT count(*) FROM directory.offices) AS offices,
        (SELECT count(*) FROM directory.positions) AS positions,
        (SELECT count(*) FROM directory.officials) AS officials,
        (SELECT count(*) FROM directory.referral_destinations) AS referrals,
        (SELECT count(*) FROM audit.events WHERE action = \'directory.created\') AS events');
    $first = $counts();

    $this->seed(DirectorySeeder::class);

    expect($counts())->toEqual($first)
        ->and($first->woredas)->toBe(9)
        ->and($first->urban)->toBe(6)
        ->and($first->kebeles)->toBe(27)
        ->and($first->offices)->toBe(5)
        ->and($first->positions)->toBe(10)
        ->and($first->officials)->toBe(10)
        ->and($first->referrals)->toBe(5)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'directory.created' AND actor_kind = 'system'"))->toBe($first->events)
        ->and(DB::scalar("SELECT count(*) FROM directory.officials WHERE display_name NOT LIKE '%(synthetic)'"))->toBe(0);
});
