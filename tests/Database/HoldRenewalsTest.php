<?php

use App\Actions\Cases\ListQueue;
use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\RenewHold;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Renewing a hold's review date (issue #180; Q61). Synthetic staff, cases
| and texts only. The case's lead office is A; the supervisor sees the
| region.
*/

const HR_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const HR_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const HR_REASON = 'Synthetic: a court is hearing the same matter.';
const HR_NOTE = 'Synthetic: the court has set its next hearing; we will look at your case again after it.';

/** A staff member with one role, scoped to one office or to the region (null). */
function hrStaff(string $name, string $role, ?string $office = null, bool $independent = false): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $independent ? 'independent_queue' : ($office === null ? 'region' : 'office'), $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** @param array<string, string|null> $columns */
function hrForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The local date (Africa/Addis_Ababa) $days from today. */
function hrDay(int $days): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days);
}

/** A case of office A under investigation, put on hold by the supervisor with a review date 14 days ahead. */
function hrHeld(string $reference, string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, HR_OFFICE_A, $sensitivity);
    hrForce($id, ['state' => 'investigation']);
    (new PutOnHold)->handle(test()->supervisor, $id, HoldReason::StatutoryProcess, HR_REASON, 'en', hrDay(14));

    return $id;
}

function hrRenew(StaffUser $user, string $caseId, int $days, ?string $note = HR_NOTE, string $language = 'om'): string
{
    return (new RenewHold)->handle($user, $caseId, (string) $note, $language, hrDay($days), '192.0.2.10');
}

/** @return list<object{reason_code: string, review_on: string, placed_by: string, outcome: ?string, ended: bool}> */
function hrHolds(string $caseId): array
{
    /** @var list<object{reason_code: string, review_on: string, placed_by: string, outcome: ?string, ended: bool}> $rows */
    $rows = DB::select(
        'SELECT reason_code, review_on::text AS review_on, placed_by, outcome, ended_at IS NOT NULL AS ended
         FROM cases.holds WHERE case_id = ? ORDER BY placed_at, id',
        [$caseId],
    );

    return $rows;
}

function hrState(string $caseId): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hr');
    $this->approver = $this->staff('Approver Hr');
    $this->supervisor = hrStaff('Supervisor Hr', 'supervisor');
    $this->officer = hrStaff('Officer Hr', 'case_officer', HR_OFFICE_A);
    $this->case = hrHeld('GMS-2019-001301');
});

it('renews a hold with a later review date and a public note, and keeps the case paused', function () {
    expect($this->asRole('gms_staff', null, fn () => hrRenew($this->supervisor, $this->case, 20)))->toBeString();

    $previous = (string) DB::scalar('SELECT id FROM cases.holds WHERE case_id = ?', [$this->case]);
    $hold = hrRenew($this->supervisor, $this->case, 20);
    $row = DB::selectOne('SELECT * FROM cases.holds WHERE id = ?', [$hold]);
    $note = DB::selectOne('SELECT author_kind, author_staff_id, author_role, body, language FROM messaging.messages WHERE id = ?', [$row->message_id]);

    expect(hrState($this->case))->toBe('on_hold')
        ->and(hrHolds($this->case))->toEqual([
            (object) ['reason_code' => 'statutory_process', 'review_on' => hrDay(14)->toDateString(), 'placed_by' => $this->supervisor->id, 'outcome' => 'renewed', 'ended' => true],
            (object) ['reason_code' => 'statutory_process', 'review_on' => hrDay(20)->toDateString(), 'placed_by' => $this->supervisor->id, 'outcome' => null, 'ended' => false],
        ])
        ->and((array) $note)->toBe(['author_kind' => 'staff', 'author_staff_id' => $this->supervisor->id, 'author_role' => 'supervisor', 'body' => HR_NOTE, 'language' => 'om'])
        ->and(DB::scalar(
            "SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id
             WHERE k.case_id = ? AND k.kind = 'resolution' AND p.cause = 'on_hold'",
            [$this->case],
        ))->toBe(1)
        ->and(DB::scalar(
            'SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id WHERE k.case_id = ? AND p.to_at IS NULL',
            [$this->case],
        ))->toBe(1);

    $event = DB::selectOne(
        "SELECT actor_ref, actor_role, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'hold.renewed'",
        [$this->case],
    );
    expect($event)
        ->actor_ref->toBe($this->supervisor->id)->actor_role->toBe('supervisor')->subject->toBe("cases.holds:{$hold}")->ip->toBe('192.0.2.10')
        ->and(json_decode($event->data, true))->toEqualCanonicalizing([
            'previous_hold' => $previous, 'from' => hrDay(14)->toDateString(), 'to' => hrDay(20)->toDateString(),
        ]);
});

it('takes a new review date after today and the current one, up to 30 days ahead', function (int $days, bool $taken) {
    $renew = fn () => hrRenew($this->supervisor, $this->case, $days);

    if ($taken) {
        expect($renew())->toBeString();
    } else {
        expect($renew)->toThrow(InvalidArgumentException::class)
            ->and(hrHolds($this->case))->toHaveCount(1);
    }
})->with([
    'the current date' => [14, false],
    'before the current date' => [13, false],
    'the day after it' => [15, true],
    '30 days' => [30, true],
    '31 days' => [31, false],
]);

it('takes a new date after today even when the current one has passed', function () {
    DB::update('ALTER TABLE cases.holds DISABLE TRIGGER guard_hold');
    DB::update('UPDATE cases.holds SET review_on = ?, placed_at = placed_at - interval \'20 days\' WHERE case_id = ?', [hrDay(-5)->toDateString(), $this->case]);
    DB::update('ALTER TABLE cases.holds ENABLE TRIGGER guard_hold');

    expect(fn () => hrRenew($this->supervisor, $this->case, 0))->toThrow(InvalidArgumentException::class)
        ->and(hrRenew($this->supervisor, $this->case, 1))->toBeString();
});

it('refuses a renewal without its note or date', function () {
    expect(fn () => hrRenew($this->supervisor, $this->case, 20, null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => hrRenew($this->supervisor, $this->case, 20, " \n\t"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => hrRenew($this->supervisor, $this->case, 20, HR_NOTE, 'xx'))->toThrow(InvalidArgumentException::class)
        ->and($this->asRole('gms_staff', $this->supervisor->id, function () {
            try {
                DB::scalar('SELECT cases.renew_hold(?::uuid, ?, ?, NULL, NULL)', [$this->case, HR_NOTE, 'en']);
            } catch (QueryException $e) {
                return $e->getCode();
            }

            return null;
        }))->toBe('22023')
        ->and(hrHolds($this->case))->toHaveCount(1);
});

it('lets only a supervisor or the queue handler renew, on a case they see', function () {
    $outsider = hrStaff('Outsider Hr', 'supervisor', HR_OFFICE_B);

    expect(fn () => hrRenew($this->officer, $this->case, 20))->toThrow(TransitionRefused::class)
        ->and(fn () => hrRenew($outsider, $this->case, 20))->toThrow(CaseNotFound::class)
        ->and(hrHolds($this->case))->toHaveCount(1);

    $handler = hrStaff('Queue Handler Hr', 'independent_queue_handler', independent: true);
    $senior = test()->case('GMS-2019-001302', HR_OFFICE_A, 'senior_official');
    hrForce($senior, ['state' => 'investigation']);
    (new PutOnHold)->handle($handler, $senior, HoldReason::CourtCase, HR_REASON, 'en', hrDay(14));

    $hold = hrRenew($handler, $senior, 20);
    expect(DB::scalar("SELECT actor_role FROM audit.events WHERE case_id = ? AND action = 'hold.renewed'", [$senior]))->toBe('independent_queue_handler')
        ->and(DB::scalar('SELECT m.author_role FROM cases.holds h JOIN messaging.messages m ON m.id = h.message_id WHERE h.id = ?', [$hold]))
        ->toBe('independent_queue_handler');

    // refused as such, before anything is written
    expect($this->asRole('gms_staff', $this->officer->id, function () {
        try {
            DB::scalar('SELECT cases.renew_hold(?::uuid, ?, ?, ?::date, NULL)', [$this->case, HR_NOTE, 'en', hrDay(20)->toDateString()]);
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    }))->toBe('42501');
});

it('records who renewed the hold, whoever placed it', function () {
    $other = hrStaff('Second Supervisor Hr', 'supervisor');
    hrRenew($other, $this->case, 20);

    expect(array_column(hrHolds($this->case), 'placed_by'))->toBe([$this->supervisor->id, $other->id]);
});

it('holds the outcomes in the table too', function () {
    $outcome = function (string $value, string $reference): ?string {
        $case = test()->case($reference, HR_OFFICE_A);
        try {
            DB::transaction(fn () => DB::insert(
                "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by, ended_at, outcome)
                 VALUES (?, 'court_case', (SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?), ?, ?, clock_timestamp(), ?)",
                [$case, test()->supervisor->id, HR_REASON, $case, hrDay(10)->toDateString(), test()->supervisor->id, $value],
            ));
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    };

    expect($outcome('renewed', 'GMS-2019-001306'))->toBeNull()
        ->and($outcome('extended', 'GMS-2019-001307'))->toBe('23514');
});

it('renews only a case on hold with an open hold', function () {
    $investigation = test()->case('GMS-2019-001303', HR_OFFICE_A);
    hrForce($investigation, ['state' => 'investigation']);
    // on hold through the back door, with no hold row
    $bare = test()->case('GMS-2019-001304', HR_OFFICE_A);
    hrForce($bare, ['state' => 'on_hold']);

    expect(fn () => hrRenew($this->supervisor, $investigation, 20))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => hrRenew($this->supervisor, $bare, 20))->toThrow(TransitionNotAllowed::class);
});

it('renews again and again, and the case resumes from the last hold', function () {
    hrRenew($this->supervisor, $this->case, 20);
    hrRenew($this->supervisor, $this->case, 30);
    (new TransitionCase)->handle($this->officer, $this->case, CaseAction::ResumeCase, 'case_officer');

    expect(array_map(fn (object $h): array => [$h->review_on, $h->outcome], hrHolds($this->case)))->toBe([
        [hrDay(14)->toDateString(), 'renewed'],
        [hrDay(20)->toDateString(), 'renewed'],
        [hrDay(30)->toDateString(), 'resumed'],
    ])
        ->and(hrState($this->case))->toBe('investigation');
});

it('moves the review-due queue and lifts the overdue escalation', function () {
    $late = test()->case('GMS-2019-001305', HR_OFFICE_A);
    hrForce($late, ['state' => 'on_hold', 'state_changed_at' => now()->subDays(40)->toIso8601String()]);
    DB::insert(
        "INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by, placed_at)
         VALUES (?, 'court_case', (SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?), ?, ?, clock_timestamp() - interval '40 days')",
        [$late, $this->supervisor->id, HR_REASON, $late, hrDay(-30)->toDateString(), $this->supervisor->id],
    );
    $due = fn (): array => array_column((new ListQueue)->handle($this->supervisor, CaseQueue::OnHoldReviewDue), 'id');

    expect((int) DB::scalar('SELECT sla.escalate_at(?::uuid, clock_timestamp())', [$late]))->toBe(1)
        ->and($due())->toContain($late);

    hrRenew($this->supervisor, $late, 10);

    expect((int) DB::scalar('SELECT sla.escalate_at(?::uuid, clock_timestamp())', [$late]))->toBe(0)
        ->and(DB::select('SELECT trigger, reason, level FROM sla.escalation_events WHERE case_id = ? ORDER BY occurred_at, id', [$late]))
        ->toEqual([
            (object) ['trigger' => 'on_hold_review', 'reason' => 'hold_review_overdue', 'level' => 1],
            (object) ['trigger' => 'reset', 'reason' => 'left_breach', 'level' => 0],
        ])
        ->and($due())->not->toContain($late);
});

it('keeps other roles from renewing', function () {
    expect($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::scalar(
        'SELECT cases.renew_hold(?::uuid, ?, ?, ?::date, NULL)', [$this->case, HR_NOTE, 'en', hrDay(20)->toDateString()],
    ))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::scalar(
            'SELECT cases.renew_hold(?::uuid, ?, ?, ?::date, NULL)', [$this->case, HR_NOTE, 'en', hrDay(20)->toDateString()],
        ))))->toBeTrue()
        ->and(hrHolds($this->case))->toHaveCount(1);
});
