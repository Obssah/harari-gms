<?php

use App\Actions\Audit\SubjectRequests;
use App\Domain\Audit\SubjectRequestNotFound;
use App\Domain\Audit\SubjectRequestRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The register of data-subject requests (C21; issue #319; FM-068; DPIA §7;
| LEG-13; Q120). Synthetic staff, cases and request summaries only.
*/

const DSR_SUMMARY = 'Synthetic: the filer asks for a copy of everything held on the case.';

const DSR_NOTE = 'Synthetic: a copy of the case record was sent through the case messages.';

/** A member of staff holding $role across the region since now. */
function dsrStaff(string $name, string $role): StaffUser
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
function dsrAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function dsrRegister(): SubjectRequests
{
    return app(SubjectRequests::class);
}

/** @param  list<string>  $rights */
function dsrRecord(
    StaffUser $by, ?CarbonImmutable $received = null, string $requester = 'case_filer', ?string $case = 'default', ?string $staff = null,
    array $rights = ['access'], string $channel = 'letter', string $summary = DSR_SUMMARY,
): string {
    $case = $case === 'default' ? test()->case : $case;

    return dsrAsStaff(fn (): string => dsrRegister()->record(
        $by, $received ?? CarbonImmutable::now()->subHour(), $channel, $requester, $case, $staff, $rights, $summary, '192.0.2.72',
    ));
}

/** @return array<string, mixed> */
function dsrEntry(StaffUser $user, string $id): array
{
    $rows = array_values(array_filter(dsrAsStaff(fn (): array => dsrRegister()->list($user)), fn (array $r): bool => $r['id'] === $id));

    return $rows[0];
}

/** Received $days days before today, at 10:00 in Addis Ababa. */
function dsrDaysAgo(int $days): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->subDays($days)->setTime(10, 0);
}

function dsrCode(Closure $callback): string
{
    try {
        DB::transaction(fn () => $callback());
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dsr');
    $this->approver = $this->staff('Approver Dsr');
    $this->dpo = dsrStaff('Dpo Dsr', 'dpo');
    $this->auditor = dsrStaff('Auditor Dsr', 'auditor');
    $this->admin = dsrStaff('Admin Dsr', 'administrator');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DSR', 'Synthetic office') RETURNING id");
    $this->case = $this->case('GMS-2026-007001', $this->office);
});

it('records a request as the DPO, due 30 days after its Addis Ababa date, on the audit chain without the summary or the case', function () {
    // 22:30 on 9 December in UTC is already 10 December in Addis Ababa
    $received = CarbonImmutable::parse('2026-12-09 22:30:00', 'UTC');
    $id = dsrRecord($this->dpo, $received, rights: ['portability', 'access', 'access'], summary: '  '.DSR_SUMMARY.'  ');

    $row = DB::selectOne('SELECT summary, due_on::text AS due_on, rights::text AS rights, case_id, recorded_by FROM audit.data_subject_requests WHERE id = ?', [$id]);
    expect($row->summary)->toBe(DSR_SUMMARY)
        ->and($row->due_on)->toBe('2027-01-09')
        ->and($row->rights)->toBe('{access,portability}')
        ->and($row->case_id)->toBe($this->case)
        ->and($row->recorded_by)->toBe($this->dpo->id);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'subject_request.recorded'");
    expect($event->subject)->toBe('audit.data_subject_requests:'.$id)
        ->and($event->actor_ref)->toBe($this->dpo->id)
        ->and($event->actor_role)->toBe('dpo')
        ->and($event->case_id)->toBeNull()
        ->and(json_decode($event->data, true))->toEqual(['channel' => 'letter', 'requester_kind' => 'case_filer', 'rights' => ['access', 'portability'], 'due_on' => '2027-01-09'])
        ->and($event->data)->not->toContain('copy')
        ->and($event->data)->not->toContain($this->case);

    expect(dsrEntry($this->auditor, $id))->toMatchArray([
        'channel' => 'letter', 'requester_kind' => 'case_filer', 'case_id' => $this->case, 'case_reference' => 'GMS-2026-007001',
        'staff_user_id' => null, 'staff_name' => null, 'rights' => ['access', 'portability'], 'summary' => DSR_SUMMARY,
        'due_on' => '2027-01-09', 'extended_to' => null, 'late' => false, 'recorded_by_name' => 'Dpo Dsr', 'outcome' => null, 'closed_at' => null,
    ]);
});

it('records requests from staff, reported officials and others with only what fits', function () {
    $staffRequest = dsrRecord($this->dpo, requester: 'staff_member', case: null, staff: $this->admin->id, rights: ['access']);
    $official = dsrRecord($this->dpo, requester: 'reported_official', rights: ['rectification', 'objection']);
    $other = dsrRecord($this->dpo, requester: 'other', case: null, channel: 'in_person', rights: ['information']);

    expect(dsrEntry($this->dpo, $staffRequest))->toMatchArray(['staff_user_id' => $this->admin->id, 'staff_name' => 'Admin Dsr', 'case_id' => null])
        ->and(dsrEntry($this->dpo, $official))->toMatchArray(['case_id' => $this->case, 'staff_user_id' => null])
        ->and(dsrEntry($this->dpo, $other))->toMatchArray(['case_id' => null, 'staff_user_id' => null, 'channel' => 'in_person']);

    $bad = 'The request is incomplete or inconsistent: a summary, reason or note of 10 to 2000 characters; a case for a case filer and a staff account for a staff member, and nothing else; and an extension to a date after the due date and at most 30 days later.';
    expect(fn () => dsrRecord($this->dpo, case: null))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, staff: $this->admin->id))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, requester: 'staff_member', case: null))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, requester: 'staff_member', staff: $this->admin->id))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, requester: 'other', case: null, staff: $this->admin->id))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, requester: 'reported_official', staff: $this->admin->id))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => dsrRecord($this->dpo, summary: 'Too short'))->toThrow(InvalidArgumentException::class, $bad)
        ->and(DB::scalar('SELECT count(*) FROM audit.data_subject_requests'))->toBe(3);
});

it('refuses unknown names, ids and future requests', function () {
    $known = 'Name a known channel, a known kind of requester and one or more known rights.';

    expect(fn () => dsrRecord($this->dpo, channel: 'fax'))->toThrow(InvalidArgumentException::class, $known)
        ->and(fn () => dsrRecord($this->dpo, requester: 'lawyer'))->toThrow(InvalidArgumentException::class, $known)
        ->and(fn () => dsrRecord($this->dpo, rights: []))->toThrow(InvalidArgumentException::class, $known)
        ->and(fn () => dsrRecord($this->dpo, rights: ['access', 'forgetting']))->toThrow(InvalidArgumentException::class, $known)
        ->and(fn () => dsrRecord($this->dpo, case: '00000000-0000-7000-8000-000000000000'))->toThrow(SubjectRequestNotFound::class, 'No case has that id.')
        ->and(fn () => dsrRecord($this->dpo, case: 'case-1'))->toThrow(SubjectRequestNotFound::class, 'No case has that id.')
        ->and(fn () => dsrRecord($this->dpo, requester: 'staff_member', case: null, staff: '00000000-0000-7000-8000-000000000000'))->toThrow(SubjectRequestNotFound::class, 'No staff member has that id.')
        ->and(fn () => dsrRecord($this->dpo, requester: 'staff_member', case: null, staff: 'staff-1'))->toThrow(SubjectRequestNotFound::class, 'No staff member has that id.')
        ->and(fn () => dsrRecord($this->dpo, CarbonImmutable::now()->addMinutes(5)))->toThrow(InvalidArgumentException::class, 'A request cannot be received in the future.');
});

it('refuses odd rights and kinds at the database too', function () {
    $call = fn (string $kind, string $rights) => dsrCode(fn () => $this->asRole('gms_staff', $this->dpo->id, fn () => DB::select(
        "SELECT audit.record_subject_request(now() - interval '1 hour', 'email', ?, NULL, NULL, ?::text[], ?, NULL)",
        [$kind, $rights, DSR_SUMMARY],
    )));

    expect($call('other', '{}'))->toBe('23502')
        ->and($call('other', '{access,NULL}'))->toBe('23514')
        ->and($call('other', '{access,forgetting}'))->toBe('23514')
        ->and($call('lawyer', '{access}'))->toBe('23514')
        ->and($call('other', '{erasure,access}'))->toBe('');

    // Only the function sets the due date; the table checks it as well.
    $insert = fn (string $due) => dsrCode(fn () => DB::insert(
        "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, rights, summary, due_on, recorded_by)
         VALUES ('2026-12-01 10:00:00+03', 'email', 'other', '{access}', ?, ?::date, ?)",
        [DSR_SUMMARY, $due, $this->dpo->id],
    ));
    expect($insert('2027-01-01'))->toBe('23514')
        ->and($insert('2026-12-30'))->toBe('23514')
        ->and($insert('2026-12-31'))->toBe('');
});

it('lets only the DPO in force keep the register', function () {
    $ended = StaffUser::query()->findOrFail($this->staff('Ended Dpo Dsr'));
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'dpo', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$ended->id, $this->granter, $this->approver],
    );
    $id = dsrRecord($this->dpo);

    foreach ([$this->auditor, $this->admin, $ended] as $who) {
        expect(fn () => dsrRecord($who))->toThrow(SubjectRequestRefused::class, 'Only the DPO keeps the register of data-subject requests.')
            ->and(fn () => dsrAsStaff(fn () => dsrRegister()->extend($who, $id, CarbonImmutable::now()->addDays(40), 'Synthetic: the records are in storage.')))
            ->toThrow(SubjectRequestRefused::class, 'Only the DPO keeps the register of data-subject requests.')
            ->and(fn () => dsrAsStaff(fn () => dsrRegister()->close($who, $id, 'fulfilled', DSR_NOTE)))
            ->toThrow(SubjectRequestRefused::class, 'Only the DPO keeps the register of data-subject requests.');
    }
    expect(DB::scalar('SELECT count(*) FROM audit.data_subject_requests'))->toBe(1);
});

it('shows the register to the DPO and auditors only', function () {
    dsrRecord($this->dpo);
    $unnamed = $this->case('GMS-2026-007009', $this->office);
    $reference = fn (StaffUser $who, string $case) => $this->asRole('gms_staff', $who->id, fn () => DB::scalar('SELECT audit.subject_request_case_reference(?)', [$case]));
    $officer = dsrStaff('Officer Dsr', 'case_officer');
    $see = fn (StaffUser $who): int => count(dsrAsStaff(fn (): array => dsrRegister()->list($who)));

    expect($see($this->dpo))->toBe(1)
        ->and($see($this->auditor))->toBe(1)
        ->and($see($this->admin))->toBe(0)
        ->and($see($officer))->toBe(0)
        ->and($reference($this->auditor, $this->case))->toBe('GMS-2026-007001')
        ->and($reference($this->dpo, $unnamed))->toBeNull()
        ->and($reference($this->admin, $this->case))->toBeNull()
        ->and(dsrCode(fn () => $this->asRole('gms_staff', $this->dpo->id, fn () => DB::update("UPDATE audit.data_subject_requests SET summary = 'Synthetic: changed by hand.'"))))->toBe('42501')
        ->and(dsrCode(fn () => $this->asRole('gms_staff', $this->dpo->id, fn () => DB::insert(
            "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, rights, summary, due_on, recorded_by) VALUES (now(), 'email', 'other', '{access}', ?, current_date + 30, ?)",
            [DSR_SUMMARY, $this->dpo->id],
        ))))->toBe('42501');
});

it('extends an open request once, by at most 30 days, with a reason', function () {
    $id = dsrRecord($this->dpo, dsrDaysAgo(5));
    $due = CarbonImmutable::parse(dsrEntry($this->dpo, $id)['due_on']);
    $extend = fn (CarbonImmutable $to, string $reason = 'Synthetic: the paper file is in the archive.') => dsrAsStaff(fn () => dsrRegister()->extend($this->dpo, $id, $to, $reason, '192.0.2.72'));
    $bad = 'The request is incomplete or inconsistent: a summary, reason or note of 10 to 2000 characters; a case for a case filer and a staff account for a staff member, and nothing else; and an extension to a date after the due date and at most 30 days later.';

    expect(fn () => $extend($due))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => $extend($due->addDays(31)))->toThrow(InvalidArgumentException::class, $bad)
        ->and(fn () => $extend($due->addDays(10), 'Too short'))->toThrow(InvalidArgumentException::class, $bad);

    $extend($due->addDays(30));

    expect(dsrEntry($this->dpo, $id))->toMatchArray([
        'due_on' => $due->format('Y-m-d'), 'extended_to' => $due->addDays(30)->format('Y-m-d'),
        'extension_reason' => 'Synthetic: the paper file is in the archive.',
    ])
        ->and(fn () => $extend($due->addDays(20)))->toThrow(SubjectRequestRefused::class, 'This request has already been extended once.');

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'subject_request.extended'");
    expect(json_decode($event->data, true))->toEqual(['from' => $due->format('Y-m-d'), 'to' => $due->addDays(30)->format('Y-m-d')])
        ->and($event->data)->not->toContain('archive')
        ->and($event->case_id)->toBeNull();
});

it('says when a request is late, by its due or extended date', function () {
    $fresh = dsrRecord($this->dpo, dsrDaysAgo(30));
    $overdue = dsrRecord($this->dpo, dsrDaysAgo(31));
    $extended = dsrRecord($this->dpo, dsrDaysAgo(31));
    $closedLate = dsrRecord($this->dpo, dsrDaysAgo(40));
    dsrAsStaff(function () use ($extended, $closedLate): void {
        dsrRegister()->extend($this->dpo, $extended, CarbonImmutable::now('Africa/Addis_Ababa')->addDay(), 'Synthetic: the paper file is in the archive.');
        dsrRegister()->close($this->dpo, $closedLate, 'fulfilled', DSR_NOTE);
    });

    $list = dsrAsStaff(fn (): array => dsrRegister()->list($this->dpo));

    expect(array_column($list, 'late', 'id'))->toEqual([$overdue => true, $fresh => false, $extended => false, $closedLate => true])
        ->and(array_column($list, 'id'))->toBe([$overdue, $fresh, $extended, $closedLate]);
});

it('closes a request with its outcome and a note, and never changes it again', function () {
    $id = dsrRecord($this->dpo, rights: ['access', 'erasure']);
    $close = fn (string $outcome, string $note = DSR_NOTE) => dsrAsStaff(fn () => dsrRegister()->close($this->dpo, $id, $outcome, $note, '192.0.2.72'));

    expect(fn () => $close('ignored'))->toThrow(InvalidArgumentException::class, 'Name a known outcome: fulfilled, partly fulfilled, refused or withdrawn.')
        ->and(fn () => $close('refused', 'Too short'))->toThrow(InvalidArgumentException::class);

    $close('partly_fulfilled', '  '.DSR_NOTE.'  ');

    expect(dsrEntry($this->dpo, $id))->toMatchArray(['outcome' => 'partly_fulfilled', 'outcome_note' => DSR_NOTE])
        ->and(dsrEntry($this->dpo, $id)['closed_at'])->not->toBeNull()
        ->and(fn () => $close('fulfilled'))->toThrow(SubjectRequestRefused::class, 'This request is closed.')
        ->and(fn () => dsrAsStaff(fn () => dsrRegister()->extend($this->dpo, $id, CarbonImmutable::now()->addDays(40), 'Synthetic: the paper file is in the archive.')))
        ->toThrow(SubjectRequestRefused::class, 'This request is closed.')
        ->and(DB::scalar('SELECT closed_by FROM audit.data_subject_requests WHERE id = ?', [$id]))->toBe($this->dpo->id);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'subject_request.closed'");
    expect(json_decode($event->data, true))->toEqual(['outcome' => 'partly_fulfilled'])
        ->and($event->case_id)->toBeNull();

    // Even the owner of the tables cannot change or delete it.
    expect(dsrCode(fn () => DB::update("UPDATE audit.data_subject_requests SET outcome_note = 'Synthetic: changed by hand.' WHERE id = ?", [$id])))->toBe('55000')
        ->and(dsrCode(fn () => DB::delete('DELETE FROM audit.data_subject_requests WHERE id = ?', [$id])))->toBe('55000')
        ->and(dsrCode(fn () => DB::statement('TRUNCATE audit.data_subject_requests')))->toBe('42501');
});

it('keeps the recorded facts and an extension as they were', function () {
    $id = dsrRecord($this->dpo, dsrDaysAgo(3));
    dsrAsStaff(fn () => dsrRegister()->extend($this->dpo, $id, CarbonImmutable::now('Africa/Addis_Ababa')->addDays(40), 'Synthetic: the paper file is in the archive.'));
    $set = fn (string $assignment) => dsrCode(fn () => DB::update("UPDATE audit.data_subject_requests SET {$assignment} WHERE id = ?", [$id]));

    expect($set("summary = 'Synthetic: a different summary.'"))->toBe('55000')
        ->and($set("rights = '{erasure}'"))->toBe('55000')
        ->and($set("received_at = received_at - interval '1 day', due_on = due_on - 1"))->toBe('55000')
        ->and($set('extended_to = extended_to - 1'))->toBe('55000')
        ->and($set("extension_reason = 'Synthetic: a different reason.'"))->toBe('55000')
        ->and($set('extended_to = NULL, extension_reason = NULL'))->toBe('55000')
        ->and($set('due_on = due_on + 1'))->toBe('55000');
});

it('never closes erasure of a case under a legal hold as fulfilled', function () {
    $erase = dsrRecord($this->dpo, rights: ['erasure']);
    $access = dsrRecord($this->dpo, rights: ['access']);
    $other = $this->case('GMS-2026-007002', null);
    $elsewhere = dsrRecord($this->dpo, case: $other, rights: ['erasure']);
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, office_id, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('office', ?, 'litigation', 'Synthetic: kept for a court.', ?, gen_random_uuid())",
        [$this->office, $this->auditor->id],
    );
    $close = fn (string $id, string $outcome) => dsrAsStaff(fn () => dsrRegister()->close($this->dpo, $id, $outcome, DSR_NOTE));

    expect(fn () => $close($erase, 'fulfilled'))->toThrow(SubjectRequestRefused::class, 'A legal hold covers the case, so a request to erase it cannot be fulfilled.');

    $close($erase, 'refused');
    $close($access, 'fulfilled');
    $close($elsewhere, 'fulfilled');

    expect(array_column(dsrAsStaff(fn (): array => dsrRegister()->list($this->dpo)), 'outcome', 'id'))
        ->toEqual([$access => 'fulfilled', $elsewhere => 'fulfilled', $erase => 'refused']);
});

it('fulfils erasure with no case even under a hold on all cases', function () {
    $erase = dsrRecord($this->dpo, requester: 'other', case: null, rights: ['erasure']);
    $held = dsrRecord($this->dpo, rights: ['erasure']);
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('all', 'audit', 'Synthetic: kept for the annual audit.', ?, gen_random_uuid())",
        [$this->auditor->id],
    );
    $close = fn (string $id) => dsrAsStaff(fn () => dsrRegister()->close($this->dpo, $id, 'fulfilled', DSR_NOTE));
    $close($erase);

    expect(dsrEntry($this->dpo, $erase)['outcome'])->toBe('fulfilled')
        ->and(fn () => $close($held))->toThrow(SubjectRequestRefused::class, 'A legal hold covers the case, so a request to erase it cannot be fulfilled.');
});

it('judges a closed request by the day it was closed', function () {
    $onTime = (string) DB::scalar(
        "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, rights, summary, due_on, recorded_by, recorded_at, outcome, outcome_note, closed_by, closed_at)
         VALUES ('2026-01-05 10:00:00+03', 'letter', 'other', '{access}', ?, '2026-02-04', ?, '2026-01-05 11:00:00+03', 'fulfilled', ?, ?, '2026-02-04 23:30:00+03')
         RETURNING id",
        [DSR_SUMMARY, $this->dpo->id, DSR_NOTE, $this->dpo->id],
    );
    $late = (string) DB::scalar(
        "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, rights, summary, due_on, recorded_by, recorded_at, outcome, outcome_note, closed_by, closed_at)
         VALUES ('2026-01-05 10:00:00+03', 'letter', 'other', '{access}', ?, '2026-02-04', ?, '2026-01-05 11:00:00+03', 'fulfilled', ?, ?, '2026-02-05 00:30:00+03')
         RETURNING id",
        [DSR_SUMMARY, $this->dpo->id, DSR_NOTE, $this->dpo->id],
    );

    expect(dsrEntry($this->auditor, $onTime)['late'])->toBeFalse()
        ->and(dsrEntry($this->auditor, $late)['late'])->toBeTrue();
});

it('finds no request for an unknown id', function () {
    foreach (['00000000-0000-7000-8000-000000000000', 'request-1'] as $id) {
        expect(fn () => dsrAsStaff(fn () => dsrRegister()->close($this->dpo, $id, 'withdrawn', DSR_NOTE)))->toThrow(SubjectRequestNotFound::class, 'No data-subject request has that id.')
            ->and(fn () => dsrAsStaff(fn () => dsrRegister()->extend($this->dpo, $id, CarbonImmutable::now()->addDays(40), 'Synthetic: the paper file is in the archive.')))
            ->toThrow(SubjectRequestNotFound::class, 'No data-subject request has that id.');
    }
});

it('lets the DPO alone find a case by its reference, to record a request about it (Q171)', function () {
    $find = fn (StaffUser $who, string $reference) => dsrAsStaff(fn (): ?string => dsrRegister()->caseByReference($who, $reference));

    expect($find($this->dpo, 'GMS-2026-007001'))->toBe($this->case)
        ->and($find($this->dpo, ' gms-2026-007001 '))->toBe($this->case)
        ->and($find($this->dpo, 'GMS-2026-007999'))->toBeNull()
        ->and($find($this->dpo, ''))->toBeNull();
    foreach ([$this->auditor, $this->admin] as $who) {
        expect(fn () => $find($who, 'GMS-2026-007001'))
            ->toThrow(SubjectRequestRefused::class, 'Only the DPO keeps the register of data-subject requests.');
    }
    expect(dsrCode(fn () => $this->asRole('gms_worker', null, fn () => DB::scalar("SELECT audit.subject_request_case_id('GMS-2026-007001')"))))->toBe('42501')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action LIKE 'subject_request.%'"))->toBe(0);
});
