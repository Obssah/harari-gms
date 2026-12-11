<?php

use App\Actions\Sla\ApproveExtension;
use App\Actions\Sla\SendInterimReply;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Sla\InterimReason;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The staff actions for interim replies and extensions (issue #160). The
| rules themselves are tested with their migration (SlaExtensionsTest).
| Synthetic cases and texts only.
*/

const SSS_TEXT = 'Synthetic: we are waiting for the land office to reply.';

function sssStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A case registered on 2026-09-11 10:00 local time; its resolution is due 2026-10-02. */
function sssCase(): string
{
    $at = CarbonImmutable::parse('2026-09-11 10:00', 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, created_at, state_changed_at) VALUES (?, ?, ?) RETURNING id',
        ['GMS-2019-000612', $at, $at],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

function sssDate(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

function sssDue(string $caseId): string
{
    return (string) DB::scalar(
        "SELECT to_char(due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD') FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' ORDER BY generation DESC LIMIT 1",
        [$caseId],
    );
}

function sssReply(StaffUser $officer, string $caseId, string $date): string
{
    return (new SendInterimReply)->handle($officer, $caseId, InterimReason::WaitingOtherOffice, SSS_TEXT, 'am', sssDate($date));
}

function sssStepUp(StaffUser $user, string $caseId): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('sla.extension_approve', ?::uuid)", [$caseId]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sss');
    $this->approver = $this->staff('Approver Sss');
    $this->officer = sssStaff('Officer Sss', 'case_officer');
    $this->supervisor = sssStaff('Supervisor Sss', 'supervisor');
    $this->head = sssStaff('Office Head Sss', 'office_head');
    $this->case = sssCase();
});

describe('SendInterimReply', function () {
    it('sends the reason, the explanation and the new date without moving the deadline', function () {
        $reply = (new SendInterimReply)->handle(
            $this->officer, $this->case, InterimReason::FieldVisitNeeded, '  '.SSS_TEXT.'  ', 'om', sssDate('2026-10-12 15:30'), '10.20.0.6',
        );

        expect((array) DB::selectOne('SELECT case_id, reason_code, explanation, explanation_language, new_due_date::text AS new_due_date, sent_by FROM sla.interim_replies WHERE id = ?', [$reply]))
            ->toBe([
                'case_id' => $this->case, 'reason_code' => 'field_visit_needed', 'explanation' => SSS_TEXT,
                'explanation_language' => 'om', 'new_due_date' => '2026-10-12', 'sent_by' => $this->officer->id,
            ])
            ->and(sssDue($this->case))->toBe('2026-10-02')
            ->and(DB::scalar(
                "SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'sla.interim_reply_sent' AND host(source_ip) = '10.20.0.6'",
                [$this->case],
            ))->toBe(1);
    });

    it('turns each refusal into its exception', function () {
        $action = new SendInterimReply;
        $send = fn (StaffUser $user, string $text = SSS_TEXT, string $language = 'en', string $date = '2026-10-12') => $action->handle(
            $user, $this->case, InterimReason::ComplexMatter, $text, $language, sssDate($date),
        );

        expect(fn () => $send($this->officer, 'Too short'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $send($this->officer, str_repeat('x', 2001)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $send($this->officer, SSS_TEXT, 'fr'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $send($this->officer, SSS_TEXT, 'en', '2026-10-02'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $send($this->head))->toThrow(TransitionRefused::class)
            ->and(DB::scalar('SELECT count(*) FROM sla.interim_replies'))->toBe(0);

        $send($this->officer);
        expect(fn () => $send($this->supervisor))->toThrow(TransitionNotAllowed::class);

        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);
        expect(fn () => $send($this->officer))->toThrow(CaseNotFound::class);
    });

    it('matches the database: interim reasons', function () {
        $def = (string) DB::scalar(
            "SELECT pg_get_constraintdef(c.oid) FROM pg_constraint c JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
             WHERE c.conrelid = 'sla.interim_replies'::regclass AND c.contype = 'c' AND a.attname = 'reason_code'",
        );

        expect(preg_match_all("/'([a-z_]+)'::text/", $def, $m) ? $m[1] : [])
            ->toBe(array_map(fn (InterimReason $r): string => $r->value, InterimReason::cases()));
    });
});

describe('ApproveExtension', function () {
    it('lets the supervisor approve the first extension, which moves the deadline', function () {
        $reply = sssReply($this->officer, $this->case, '2026-10-12');
        $ext = (new ApproveExtension)->handle($this->supervisor, $reply, '10.20.0.7');

        expect((array) DB::selectOne('SELECT interim_reply_id, seq, approver_level, approved_by FROM sla.extensions WHERE id = ?', [$ext]))
            ->toBe(['interim_reply_id' => $reply, 'seq' => 1, 'approver_level' => 'supervisor', 'approved_by' => $this->supervisor->id])
            ->and(sssDue($this->case))->toBe('2026-10-12')
            ->and(DB::scalar(
                "SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'sla.extension_approved' AND host(source_ip) = '10.20.0.7'",
                [$this->case],
            ))->toBe(1);
    });

    it('asks for a step-up on the reply\'s case for a later extension', function () {
        (new ApproveExtension)->handle($this->supervisor, sssReply($this->officer, $this->case, '2026-10-12'));
        $second = sssReply($this->officer, $this->case, '2026-10-20');

        try {
            (new ApproveExtension)->handle($this->head, $second);
            $this->fail('A later extension needs a step-up.');
        } catch (StepUpRequired $e) {
            expect($e->action)->toBe('sla.extension_approve')->and($e->caseId)->toBe($this->case);
        }
        expect(sssDue($this->case))->toBe('2026-10-12');

        sssStepUp($this->head, $this->case);
        $ext = (new ApproveExtension)->handle($this->head, $second);

        expect(DB::selectOne('SELECT seq, approver_level, step_up_grant_id IS NOT NULL AS stepped FROM sla.extensions WHERE id = ?', [$ext]))
            ->toEqual((object) ['seq' => 2, 'approver_level' => 'office_head', 'stepped' => true])
            ->and(sssDue($this->case))->toBe('2026-10-20');
    });

    it('turns each refusal into its exception', function () {
        $action = new ApproveExtension;
        $reply = sssReply($this->supervisor, $this->case, '2026-10-12');

        expect(fn () => $action->handle($this->supervisor, $reply))->toThrow(TransitionRefused::class)
            ->and(fn () => $action->handle($this->officer, $reply))->toThrow(TransitionRefused::class)
            ->and(fn () => $action->handle($this->supervisor, '01900000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class);

        $other = sssStaff('Supervisor Two Sss', 'supervisor');
        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $other->id]);
        expect(fn () => $action->handle($other, $reply))->toThrow(CaseNotFound::class);

        $third = sssStaff('Supervisor Three Sss', 'supervisor');
        $action->handle($third, $reply);
        expect(fn () => $action->handle($third, $reply))->toThrow(TransitionNotAllowed::class);
    });
});
