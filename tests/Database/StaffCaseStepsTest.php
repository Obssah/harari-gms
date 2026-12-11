<?php

use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\RequestInformation;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The staff actions for T7 and T9, which need more than a transition
| (issue #158). The rules themselves are tested with their migrations
| (InformationRequestsTest, CaseHoldsTest).
*/

const SCS_QUESTION = 'Synthetic: please send the permit number on your letter.';
const SCS_REASON = 'Synthetic: a court is hearing the same matter.';

function scsStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function scsState(string $caseId): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]);
}

/** The local date $days from today. */
function scsDay(int $days): CarbonImmutable
{
    return CarbonImmutable::parse((string) DB::scalar('SELECT sla.local_day(clock_timestamp())::text'))->addDays($days);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Scs');
    $this->approver = $this->staff('Approver Scs');
    $this->officer = scsStaff('Officer Scs', 'case_officer');
    $this->supervisor = scsStaff('Supervisor Scs', 'supervisor');
    $this->case = $this->case('GMS-2019-000611', null);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
});

describe('RequestInformation (T7)', function () {
    it('asks the citizen, with the question in the thread', function () {
        $request = (new RequestInformation)->handle($this->officer, $this->case, SCS_QUESTION, 'en', '10.20.0.6');

        expect(scsState($this->case))->toBe('awaiting_citizen')
            ->and(DB::scalar(
                'SELECT m.body FROM messaging.information_requests r JOIN messaging.messages m ON m.id = r.message_id WHERE r.id = ?',
                [$request],
            ))->toBe(SCS_QUESTION)
            ->and(DB::scalar(
                "SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND host(source_ip) = '10.20.0.6'",
                [$this->case],
            ))->toBe(1);
    });

    it('turns each refusal into its exception', function () {
        $action = new RequestInformation;

        expect(fn () => $action->handle($this->officer, $this->case, ' ', 'en'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $action->handle($this->supervisor, $this->case, SCS_QUESTION, 'en'))->toThrow(TransitionRefused::class);

        $action->handle($this->officer, $this->case, SCS_QUESTION, 'en');
        expect(fn () => $action->handle($this->officer, $this->case, SCS_QUESTION, 'en'))->toThrow(TransitionNotAllowed::class);

        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);
        expect(fn () => $action->handle($this->officer, $this->case, SCS_QUESTION, 'en'))->toThrow(CaseNotFound::class);
    });
});

describe('PutOnHold (T9)', function () {
    it('puts the case on hold with its reason and review date', function () {
        $hold = (new PutOnHold)->handle($this->supervisor, $this->case, HoldReason::StatutoryProcess, SCS_REASON, 'am', scsDay(10), '10.20.0.6');

        expect(scsState($this->case))->toBe('on_hold')
            ->and((array) DB::selectOne('SELECT reason_code, review_on::text AS review_on, placed_by FROM cases.holds WHERE id = ?', [$hold]))
            ->toBe(['reason_code' => 'statutory_process', 'review_on' => scsDay(10)->toDateString(), 'placed_by' => $this->supervisor->id]);
    });

    it('turns each refusal into its exception', function () {
        $action = new PutOnHold;

        expect(fn () => $action->handle($this->supervisor, $this->case, HoldReason::CourtCase, SCS_REASON, 'en', scsDay(31)))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $action->handle($this->officer, $this->case, HoldReason::CourtCase, SCS_REASON, 'en', scsDay(10)))
            ->toThrow(TransitionRefused::class);

        $action->handle($this->supervisor, $this->case, HoldReason::CourtCase, SCS_REASON, 'en', scsDay(10));
        expect(fn () => $action->handle($this->supervisor, $this->case, HoldReason::CourtCase, SCS_REASON, 'en', scsDay(10)))
            ->toThrow(TransitionNotAllowed::class);

        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->supervisor->id]);
        expect(fn () => $action->handle($this->supervisor, $this->case, HoldReason::CourtCase, SCS_REASON, 'en', scsDay(10)))
            ->toThrow(CaseNotFound::class);
    });

    it('is refused through TransitionCase, which has no review date', function () {
        expect(fn () => (new TransitionCase)->handle($this->supervisor, $this->case, CaseAction::PutOnHold, 'supervisor', 'court_case'))
            ->toThrow(InvalidArgumentException::class)
            ->and(scsState($this->case))->toBe('investigation');
    });

    it('matches the database: hold reasons', function () {
        $def = (string) DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'cases.holds'::regclass AND conname = 'holds_reason_code_check'");

        expect(preg_match_all("/'([a-z_]+)'::text/", $def, $m) ? $m[1] : [])
            ->toBe(array_map(fn (HoldReason $r): string => $r->value, HoldReason::cases()));
    });
});
