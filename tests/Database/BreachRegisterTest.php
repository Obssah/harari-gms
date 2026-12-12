<?php

use App\Actions\Audit\BreachRegister;
use App\Domain\Audit\BreachNotFound;
use App\Domain\Audit\BreachRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The breach register (C21; issue #305; DPIA §9; LEG-08 to LEG-10; Q113).
| Synthetic staff and synthetic breach descriptions only.
*/

const BRG_SUMMARY = 'Synthetic: a staff laptop with an export was reported stolen.';

/** A member of staff holding $role across the region since now. */
function brgStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/**
 * Runs $callback as gms_staff, as the staff site does, keeping what it writes.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function brgAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function brgHoursAgo(float $hours): CarbonImmutable
{
    return CarbonImmutable::now()->subSeconds((int) round($hours * 3600));
}

/** @param list<string> $classes */
function brgRecord(StaffUser $by, float $hoursAgo = 10, array $classes = ['identity_contact'], ?int $records = 120, bool $unintelligible = false, string $summary = BRG_SUMMARY): string
{
    return brgAsStaff(fn (): string => app(BreachRegister::class)->record($by, brgHoursAgo($hoursAgo), $summary, $classes, $records, $unintelligible, '192.0.2.71'));
}

/** @return list<array<string, mixed>> */
function brgList(StaffUser $user): array
{
    return brgAsStaff(fn (): array => app(BreachRegister::class)->list($user));
}

/** @return array<string, mixed> */
function brgEntry(StaffUser $user, string $id): array
{
    $rows = array_values(array_filter(brgList($user), fn (array $r): bool => $r['id'] === $id));

    return $rows[0];
}

function brgThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Brg');
    $this->approver = $this->staff('Approver Brg');
    $this->dpo = brgStaff('Dpo Brg', 'dpo');
    $this->auditor = brgStaff('Auditor Brg', 'auditor');
    $this->admin = brgStaff('Admin Brg', 'administrator');
    $this->register = app(BreachRegister::class);
});

it('records a breach as the DPO, on the audit chain without the summary', function () {
    $id = brgRecord($this->dpo, 10, ['identity_contact', 'evidence'], 120, false, '  '.BRG_SUMMARY.'  ');

    $row = DB::selectOne('SELECT * FROM audit.breaches WHERE id = ?', [$id]);
    expect($row->summary)->toBe(BRG_SUMMARY)
        ->and($row->recorded_by)->toBe($this->dpo->id)
        ->and($row->records_affected)->toBe(120)
        ->and($row->unintelligible)->toBeFalse()
        ->and((float) DB::scalar('SELECT extract(epoch FROM now() - aware_at) / 3600 FROM audit.breaches WHERE id = ?', [$id]))->toBeGreaterThan(9.9)->toBeLessThan(10.1);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'breach.recorded' AND subject = ?", ['audit.breaches:'.$id]);
    expect($event->actor_ref)->toBe($this->dpo->id)
        ->and($event->actor_role)->toBe('dpo')
        ->and($event->case_id)->toBeNull()
        ->and(json_decode($event->data, true))->toEqual(['data_classes' => ['identity_contact', 'evidence'], 'records_affected' => 120, 'unintelligible' => false])
        ->and($event->data)->not->toContain('laptop');

    $entry = brgEntry($this->dpo, $id);
    expect($entry['summary'])->toBe(BRG_SUMMARY)
        ->and($entry['data_classes'])->toBe(['identity_contact', 'evidence'])
        ->and($entry['records_affected'])->toBe(120)
        ->and($entry['unintelligible'])->toBeFalse()
        ->and($entry['recorded_by_name'])->toBe('Dpo Brg')
        ->and($entry['regulator_notified_at'])->toBeNull()
        ->and($entry['closed_at'])->toBeNull();

    $unknown = brgRecord($this->dpo, 1, ['backups'], null, true);
    expect(brgEntry($this->auditor, $unknown)['records_affected'])->toBeNull()
        ->and(brgEntry($this->auditor, $unknown)['unintelligible'])->toBeTrue();
});

it('gives the ECA notice 72 hours from awareness, and says when it is late', function () {
    $fresh = brgRecord($this->dpo, 71);
    $overdue = brgRecord($this->dpo, 73);
    $onTime = brgRecord($this->dpo, 100);
    $late = brgRecord($this->dpo, 100);
    brgAsStaff(function () use ($onTime, $late): void {
        $this->register->regulatorNotified($this->dpo, $onTime, brgHoursAgo(29), 'ECA-SYN-0001');
        $this->register->regulatorNotified($this->dpo, $late, brgHoursAgo(27), 'ECA-SYN-0002');
    });

    $late72 = fn (string $id): bool => brgEntry($this->dpo, $id)['regulator_late'];
    expect($late72($fresh))->toBeFalse()
        ->and($late72($overdue))->toBeTrue()
        ->and($late72($onTime))->toBeFalse()
        ->and($late72($late))->toBeTrue()
        ->and(brgEntry($this->dpo, $fresh)['regulator_due_at'])->toBe((string) DB::scalar("SELECT aware_at + interval '72 hours' FROM audit.breaches WHERE id = ?", [$fresh]))
        ->and(brgEntry($this->dpo, $late)['regulator_reference'])->toBe('ECA-SYN-0002');

    $notices = DB::select(
        "SELECT subject, data FROM audit.events WHERE action = 'breach.notice_recorded' ORDER BY id",
    );
    expect(array_map(fn (object $e): array => json_decode($e->data, true), $notices))->toBe([
        ['to' => 'regulator', 'late' => false],
        ['to' => 'regulator', 'late' => true],
    ])->and($notices[0]->subject)->toBe('audit.breaches:'.$onTime);
});

it('records each notice once, and the data subjects either told or exempt', function () {
    $told = brgRecord($this->dpo);
    $exempt = brgRecord($this->dpo, 20);
    brgAsStaff(function () use ($told, $exempt): void {
        $this->register->regulatorNotified($this->dpo, $told, brgHoursAgo(1), ' ECA-SYN-0003 ');
        $this->register->subjectsNotified($this->dpo, $told, brgHoursAgo(2));
        $this->register->subjectsExempt($this->dpo, $exempt, '  Synthetic: the export was encrypted and the key was not taken.  ');
    });

    $row = DB::selectOne('SELECT * FROM audit.breaches WHERE id = ?', [$told]);
    expect($row->regulator_reference)->toBe('ECA-SYN-0003')
        ->and($row->subjects_notified_at)->not->toBeNull()
        ->and($row->subjects_exemption)->toBeNull()
        ->and(DB::scalar('SELECT subjects_exemption FROM audit.breaches WHERE id = ?', [$exempt]))->toBe('Synthetic: the export was encrypted and the key was not taken.')
        ->and(DB::scalar('SELECT subjects_notified_at FROM audit.breaches WHERE id = ?', [$exempt]))->toBeNull()
        ->and(brgEntry($this->dpo, $exempt)['subjects_exemption'])->toBe('Synthetic: the export was encrypted and the key was not taken.');

    $again = [
        'regulator again' => [fn () => $this->register->regulatorNotified($this->dpo, $told, brgHoursAgo(1), 'ECA-SYN-0004'), 'The regulator notice is already recorded.'],
        'subjects again' => [fn () => $this->register->subjectsNotified($this->dpo, $told, brgHoursAgo(1)), 'The data subjects are already dealt with.'],
        'exempt after told' => [fn () => $this->register->subjectsExempt($this->dpo, $told, 'Synthetic: an exemption given too late.'), 'The data subjects are already dealt with.'],
        'told after exempt' => [fn () => $this->register->subjectsNotified($this->dpo, $exempt, brgHoursAgo(1)), 'The data subjects are already dealt with.'],
    ];
    foreach ($again as $name => [$call, $message]) {
        $e = brgThrown(fn () => brgAsStaff($call));
        expect($e)->toBeInstanceOf(BreachRefused::class, $name)
            ->and($e?->getMessage())->toBe($message);
    }
    expect(DB::scalar('SELECT regulator_reference FROM audit.breaches WHERE id = ?', [$told]))->toBe('ECA-SYN-0003')
        ->and(DB::scalar("SELECT data FROM audit.events WHERE action = 'breach.notice_recorded' ORDER BY id DESC LIMIT 1"))->toContain('subjects_exempt');
});

it('closes a breach only once the ECA and the data subjects are dealt with, and then nothing changes', function () {
    $id = brgRecord($this->dpo);
    $close = fn () => brgAsStaff(fn () => $this->register->close($this->dpo, $id, '192.0.2.72'));

    expect(brgThrown($close)?->getMessage())->toBe('The regulator and the data subjects must be dealt with before the breach is closed.');
    brgAsStaff(fn () => $this->register->regulatorNotified($this->dpo, $id, brgHoursAgo(1), 'ECA-SYN-0005'));
    expect(brgThrown($close)?->getMessage())->toBe('The regulator and the data subjects must be dealt with before the breach is closed.');
    brgAsStaff(fn () => $this->register->subjectsNotified($this->dpo, $id, brgHoursAgo(1)));
    $close();

    $exemptOnly = brgRecord($this->dpo, 5);
    brgAsStaff(fn () => $this->register->subjectsExempt($this->dpo, $exemptOnly, 'Synthetic: the export was encrypted at rest.'));
    $e = brgThrown(fn () => brgAsStaff(fn () => $this->register->close($this->dpo, $exemptOnly)));
    expect($e)->toBeInstanceOf(BreachRefused::class)
        ->and($e?->getMessage())->toBe('The regulator and the data subjects must be dealt with before the breach is closed.');

    $row = DB::selectOne('SELECT closed_by, closed_at FROM audit.breaches WHERE id = ?', [$id]);
    expect($row->closed_by)->toBe($this->dpo->id)
        ->and($row->closed_at)->not->toBeNull()
        ->and(brgEntry($this->auditor, $id)['closed_at'])->toBe($row->closed_at)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'breach.closed' AND subject = ? AND actor_ref = ? AND source_ip = '192.0.2.72'", ['audit.breaches:'.$id, $this->dpo->id]))->toBe(1);

    expect(brgThrown($close))->toBeInstanceOf(BreachRefused::class)
        ->and(brgThrown($close)?->getMessage())->toBe('This breach is closed.')
        ->and(brgThrown(fn () => brgAsStaff(fn () => $this->register->subjectsExempt($this->dpo, $id, 'Synthetic: an exemption after closing.')))?->getMessage())->toBe('This breach is closed.');
});

it('lists open entries first, then the most recently known', function () {
    $closed = brgRecord($this->dpo, 1);
    brgAsStaff(function () use ($closed): void {
        $this->register->regulatorNotified($this->dpo, $closed, brgHoursAgo(0.5), 'ECA-SYN-0006');
        $this->register->subjectsExempt($this->dpo, $closed, 'Synthetic: the export was encrypted at rest.');
        $this->register->close($this->dpo, $closed);
    });
    $old = brgRecord($this->dpo, 200);
    $recent = brgRecord($this->dpo, 5);

    expect(array_column(brgList($this->dpo), 'id'))->toBe([$recent, $old, $closed])
        ->and(array_column(brgList($this->auditor), 'id'))->toBe([$recent, $old, $closed])
        ->and(brgList($this->admin))->toBe([]);
});

it('refuses an entry that is incomplete or inconsistent', function (Closure $call, string $message = 'The entry is incomplete or inconsistent') {
    $id = brgRecord($this->dpo, 10);
    $before = DB::scalar('SELECT count(*) FROM audit.breaches');
    $e = brgThrown(fn () => brgAsStaff(fn () => $call($this->register, $this->dpo, $id)));

    expect($e)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($e?->getMessage())->toStartWith($message)
        ->and(DB::scalar('SELECT count(*) FROM audit.breaches'))->toBe($before)
        ->and(DB::scalar('SELECT regulator_notified_at IS NULL AND subjects_notified_at IS NULL AND subjects_exemption IS NULL FROM audit.breaches WHERE id = ?', [$id]))->toBeTrue();
})->with([
    'known in the future' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, CarbonImmutable::now()->addHour(), BRG_SUMMARY, ['vault'], 1, false), 'A breach or notice cannot be dated in the future.'],
    'a short summary' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), '  '.str_repeat('s', 9).'   ', ['vault'], 1, false)],
    'a long summary' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), str_repeat('s', 2001), ['vault'], 1, false)],
    'no kind of data' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), BRG_SUMMARY, [], 1, false), 'Name one or more of the known kinds of data.'],
    'an unknown kind of data' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), BRG_SUMMARY, ['vault', 'emails'], 1, false), 'Name one or more of the known kinds of data.'],
    'case data called unintelligible' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), BRG_SUMMARY, ['evidence', 'case_data'], 1, true)],
    'a negative count' => [fn (BreachRegister $r, StaffUser $u) => $r->record($u, brgHoursAgo(1), BRG_SUMMARY, ['vault'], -1, false)],
    'the ECA told before it was known' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->regulatorNotified($u, $id, brgHoursAgo(11), 'ECA-SYN-0007')],
    'the ECA told in the future' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->regulatorNotified($u, $id, CarbonImmutable::now()->addHour(), 'ECA-SYN-0008'), 'A breach or notice cannot be dated in the future.'],
    'an empty reference' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->regulatorNotified($u, $id, brgHoursAgo(1), '   ')],
    'a long reference' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->regulatorNotified($u, $id, brgHoursAgo(1), str_repeat('r', 201))],
    'subjects told before it was known' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->subjectsNotified($u, $id, brgHoursAgo(11))],
    'subjects told in the future' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->subjectsNotified($u, $id, CarbonImmutable::now()->addHour()), 'A breach or notice cannot be dated in the future.'],
    'a short exemption' => [fn (BreachRegister $r, StaffUser $u, string $id) => $r->subjectsExempt($u, $id, '  too short  ')],
]);

it('accepts the edges of each length', function () {
    $id = brgRecord($this->dpo, 10, ['case_data'], 0, false, str_repeat('s', 2000));
    brgAsStaff(function () use ($id): void {
        $this->register->regulatorNotified($this->dpo, $id, brgHoursAgo(10), str_repeat('r', 200));
        $this->register->subjectsExempt($this->dpo, $id, '0123456789');
    });
    $short = brgRecord($this->dpo, 1, ['vault'], 1, true, '0123456789');
    brgAsStaff(fn () => $this->register->regulatorNotified($this->dpo, $short, brgHoursAgo(0.5), 'R'));

    expect(DB::scalar('SELECT count(*) FROM audit.breaches WHERE regulator_reference IS NOT NULL'))->toBe(2);
});

it('is kept by the DPO alone', function (string $role) {
    $other = brgStaff('Other Brg', $role);
    $id = brgRecord($this->dpo);

    foreach ([
        fn () => brgRecord($other),
        fn () => brgAsStaff(fn () => $this->register->regulatorNotified($other, $id, brgHoursAgo(1), 'ECA-SYN-0009')),
        fn () => brgAsStaff(fn () => $this->register->subjectsExempt($other, $id, 'Synthetic: an exemption by someone else.')),
        fn () => brgAsStaff(fn () => $this->register->close($other, $id)),
    ] as $call) {
        $e = brgThrown($call);
        expect($e)->toBeInstanceOf(BreachRefused::class)->and($e?->getMessage())->toBe('Only the DPO keeps the breach register.');
    }
    expect(DB::scalar('SELECT count(*) FROM audit.breaches'))->toBe(1);
})->with(['auditor', 'administrator', 'supervisor', 'grievance_office_head']);

it('refuses a DPO whose role has ended or whose account is disabled', function () {
    $id = brgRecord($this->dpo);
    $other = brgStaff('Second Dpo Brg', 'dpo');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->dpo->id]);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$other->id]);

    expect(brgThrown(fn () => brgRecord($this->dpo)))->toBeInstanceOf(BreachRefused::class)
        ->and(brgThrown(fn () => brgAsStaff(fn () => $this->register->close($other, $id))))->toBeInstanceOf(BreachRefused::class);
});

it('says when there is no such breach', function (string $id) {
    foreach ([
        fn () => $this->register->regulatorNotified($this->dpo, $id, brgHoursAgo(1), 'ECA-SYN-0010'),
        fn () => $this->register->subjectsNotified($this->dpo, $id, brgHoursAgo(1)),
        fn () => $this->register->close($this->dpo, $id),
    ] as $call) {
        expect(brgThrown(fn () => brgAsStaff($call)))->toBeInstanceOf(BreachNotFound::class);
    }
})->with(['missing' => '019b0000-0000-7000-8000-000000000000', 'not a uuid' => 'breach-1']);

it('keeps the recorded facts, and lets nothing be deleted or changed after closing', function () {
    $id = brgRecord($this->dpo);
    $refused = fn (string $sql) => expect(fn () => DB::transaction(fn () => DB::statement($sql, [$id])))->toThrow(QueryException::class, 'only ever completed, once');

    $refused("UPDATE audit.breaches SET summary = 'Synthetic: a different story.' WHERE id = ?");
    $refused('UPDATE audit.breaches SET aware_at = now() WHERE id = ?');
    $refused("UPDATE audit.breaches SET data_classes = '{vault}' WHERE id = ?");
    $refused('UPDATE audit.breaches SET records_affected = 1 WHERE id = ?');
    $refused('UPDATE audit.breaches SET unintelligible = true WHERE id = ?');
    $refused("UPDATE audit.breaches SET recorded_at = recorded_at - interval '1 second' WHERE id = ?");
    $refused('DELETE FROM audit.breaches WHERE id = ?');
    expect(fn () => DB::transaction(fn () => DB::statement('TRUNCATE audit.breaches')))->toThrow(QueryException::class);

    brgAsStaff(function () use ($id): void {
        $this->register->regulatorNotified($this->dpo, $id, brgHoursAgo(1), 'ECA-SYN-0011');
        $this->register->subjectsNotified($this->dpo, $id, brgHoursAgo(1));
    });
    $refused("UPDATE audit.breaches SET regulator_reference = 'ECA-SYN-0012' WHERE id = ?");
    $refused('UPDATE audit.breaches SET subjects_notified_at = now() WHERE id = ?');
    $refused("UPDATE audit.breaches SET subjects_notified_at = NULL, subjects_exemption = 'Synthetic: changed my mind.' WHERE id = ?");

    brgAsStaff(fn () => $this->register->close($this->dpo, $id));
    $refused('UPDATE audit.breaches SET closed_at = now() WHERE id = ?');

    $exempt = brgRecord($this->dpo);
    brgAsStaff(fn () => $this->register->subjectsExempt($this->dpo, $exempt, 'Synthetic: the export was encrypted at rest.'));
    $refused = fn (string $sql) => expect(fn () => DB::transaction(fn () => DB::statement($sql, [$exempt])))->toThrow(QueryException::class, 'only ever completed, once');
    $refused("UPDATE audit.breaches SET subjects_exemption = 'Synthetic: a different exemption.' WHERE id = ?");
    $refused('UPDATE audit.breaches SET subjects_exemption = NULL, subjects_notified_at = now() WHERE id = ?');
});

it('is not open to citizens or the worker', function (string $role) {
    expect(fn () => $this->asRole($role, null, fn () => DB::select('SELECT * FROM audit.breaches')))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => $this->asRole($role, null, fn () => DB::select("SELECT audit.record_breach(now(), 'Synthetic: a summary here.', '{vault}', 1, false, NULL)")))->toThrow(QueryException::class, 'permission denied');
})->with(['gms_citizen', 'gms_worker']);

it('refuses, in the table itself, rows the functions would never write', function (string $values) {
    expect(fn () => DB::transaction(fn () => DB::statement(
        "INSERT INTO audit.breaches (aware_at, summary, data_classes, records_affected, unintelligible, recorded_by,
            regulator_notified_at, regulator_reference, subjects_notified_at, subjects_exemption, closed_by, closed_at)
         SELECT {$values} FROM access.staff_users s WHERE s.id = ?",
        [$this->dpo->id],
    )))->toThrow(QueryException::class, 'violates check constraint');
})->with([
    'no kind of data' => ["now(), 'Synthetic: a summary.', '{}', 1, false, s.id, NULL, NULL, NULL, NULL, NULL, NULL"],
    'an unknown kind of data' => ["now(), 'Synthetic: a summary.', '{vault,emails}', 1, false, s.id, NULL, NULL, NULL, NULL, NULL, NULL"],
    'known after it was recorded' => ["now() + interval '1 hour', 'Synthetic: a summary.', '{vault}', 1, false, s.id, NULL, NULL, NULL, NULL, NULL, NULL"],
    'a reference without a time' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, NULL, 'ECA-SYN-0013', NULL, NULL, NULL, NULL"],
    'a time without a reference' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, now(), NULL, NULL, NULL, NULL, NULL"],
    'subjects told and exempt' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, now(), 'R', now(), 'Synthetic: an exemption.', NULL, NULL"],
    'closed by nobody' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, now(), 'R', now(), NULL, NULL, now()"],
    'closed with no time' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, now(), 'R', now(), NULL, s.id, NULL"],
    'closed before the ECA was told' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, NULL, NULL, now(), NULL, s.id, now()"],
    'closed before the subjects were dealt with' => ["now(), 'Synthetic: a summary.', '{vault}', 1, false, s.id, now(), 'R', NULL, NULL, s.id, now()"],
]);
