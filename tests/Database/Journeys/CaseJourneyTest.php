<?php

use App\Actions\Cases\AddInternalNote;
use App\Actions\Cases\CaseTasks;
use App\Actions\Cases\ClaimAppeal;
use App\Actions\Cases\CloseEarly;
use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\DecideHoldRequest;
use App\Actions\Cases\ListCaseClocks;
use App\Actions\Cases\ListQueue;
use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\RequestHold;
use App\Actions\Cases\RequestInformation;
use App\Actions\Cases\SetCategory;
use App\Actions\Cases\SetSensitivity;
use App\Actions\Cases\TransitionCase;
use App\Actions\Citizen\CaseMessages;
use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Citizen\CitizenLetters;
use App\Actions\Citizen\NoticeChoices;
use App\Actions\Citizen\PhoneSignIn;
use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\RegisterCase;
use App\Actions\Letters\IssueLetters;
use App\Actions\Messaging\CaseThread;
use App\Actions\Sla\EscalateCases;
use App\Actions\Sla\EscalateManually;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Identity\AccountSession;
use App\Domain\Intake\RegisteredCase;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\VaultCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The case journey (issue #1167; docs/02-design/workflow-checklist.md).
| Each path goes through the real actions, as the runtime role of the site
| that calls them (gms_citizen, gms_staff, gms_worker), done by different
| staff members. After each step the test checks the case's state, its
| clocks, the notices queued to the citizen and the audit trail. Notices
| made within 15 minutes join one queued notice, so the notice checks
| compare the events queued so far. Synthetic people, offices and text only.
*/

const JNY_PHONE = '+251911117001';
const JNY_PIN = '492107';
const JNY_QUEUE = 'independent_queue';
const JNY_COMPLAINT = 'Synthetic: the water office has not fixed the broken meter for two months.';
const JNY_NOTE = 'Synthetic note: the meter was reported twice before.';
const JNY_MESSAGE = 'Synthetic: we have your complaint and are looking into it.';
const JNY_TASK = 'Synthetic: check the meter';
const JNY_TASK_DONE = 'Synthetic: the meter was checked.';
const JNY_QUESTION = 'Synthetic: on which day did the meter stop working?';
const JNY_ANSWER = 'Synthetic: it stopped on a Monday.';
const JNY_EXPLANATION = 'Synthetic: the meter was replaced and the bill corrected.';
const JNY_CORRECTION = 'Synthetic: the office now checks its meters every month.';
const JNY_GROUNDS = 'Synthetic: the bill is still wrong.';
const JNY_REASONS = 'Synthetic: the bill was checked again and is right.';
const JNY_HOLD = 'Synthetic: a court is hearing the same matter.';
const JNY_ESCALATION = 'Synthetic: the citizen has waited too long for an answer.';
const JNY_SENIOR = 'Synthetic: the complaint names a senior official.';
const JNY_NOT_ACCEPTED = 'Synthetic: this asks for a new meter and is not a complaint.';

/**
 * Runs $callback as $role and keeps what it did; when it throws, nothing of
 * it is kept and the exception goes on.
 */
function jnyAs(string $role, Closure $callback): mixed
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', '', true)");
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $result;
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
}

/** A staff member with $roles, scoped to one office, to the region (null) or to the independent queue. */
function jnyPerson(string $name, array $roles, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    $kind = match ($office) {
        null => 'region',
        JNY_QUEUE => JNY_QUEUE,
        default => 'office',
    };
    foreach ($roles as $role) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $role, $kind, $kind === 'office' ? $office : null, test()->granter, test()->approver],
        );
    }
    // The queue handler has no office or regional scope: they see senior-official cases only.
    if ($kind !== JNY_QUEUE) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $kind === 'office' ? $office : null]);
    }

    return StaffUser::query()->findOrFail($id);
}

/** Signs $phone in with the right code, as the citizen site does. */
function jnySignIn(string $phone): AccountSession
{
    $challenge = jnyAs('gms_citizen', fn (): string => app(PhoneSignIn::class)->start($phone, 'en'));
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    $session = jnyAs('gms_citizen', fn (): ?AccountSession => app(PhoneSignIn::class)->verify($challenge, $code));
    expect($session)->toBeInstanceOf(AccountSession::class);

    return $session;
}

/** T1 on the web, named when a session token is given, then push notices chosen. */
function jnyFile(?string $token = null): RegisteredCase
{
    $submission = new Submission(channel: 'web', locale: 'en', description: JNY_COMPLAINT, descriptionLanguage: 'en');
    $filed = jnyAs('gms_citizen', fn (): RegisteredCase => $token === null
        ? app(RegisterCase::class)->handle($submission, JNY_PIN)
        : app(RegisterCase::class)->handleIdentified($submission, JNY_PIN, $token));
    jnyAs('gms_citizen', fn (): array => app(NoticeChoices::class)->set($filed->caseId, $filed->proof, ['push'], null));

    return $filed;
}

/** A staff member changes the case's state through TransitionCase. */
function jnyMove(StaffUser $user, string $caseId, CaseAction $action, string $role, ?string $reasonCode = null, ?string $officeId = null): string
{
    return jnyAs('gms_staff', fn (): string => app(TransitionCase::class)->handle($user, $caseId, $action, $role, $reasonCode, null, $officeId));
}

/** A fresh step-up for $action on the case, as a right authenticator code records it. */
function jnyStepUp(StaffUser $user, CaseAction $action, string $caseId): string
{
    return jnyAs('gms_staff', fn (): string => test()->stepUp($user->id, $action->stepUpAction(), $caseId));
}

/** T2, the category and T3 to office A, by the triage officer. */
function jnyRouted(string $caseId): void
{
    jnyMove(test()->triage, $caseId, CaseAction::StartTriage, 'triage_officer');
    jnyAs('gms_staff', fn (): string => app(SetCategory::class)->handle(test()->triage, $caseId, test()->water));
    jnyMove(test()->triage, $caseId, CaseAction::RouteCase, 'triage_officer', null, test()->officeA);
}

/** T11 as a case officer. */
function jnyPropose(StaffUser $user, string $caseId, string $outcome): string
{
    return jnyAs('gms_staff', fn (): string => app(ProposeResolution::class)->handle(
        $user, $caseId, 'case_officer', $outcome, JNY_EXPLANATION, JNY_CORRECTION, 'late_service',
    ));
}

/** The case's state, with the closure reason when it is closed. */
function jnyState(string $caseId): string
{
    $case = DB::selectOne('SELECT state, closure_reason FROM cases.cases WHERE id = ?', [$caseId]);

    return $case->state === 'closed' ? 'closed/'.$case->closure_reason : $case->state;
}

function jnyOffice(string $caseId): ?string
{
    $office = DB::scalar('SELECT lead_office_id FROM cases.cases WHERE id = ?', [$caseId]);

    return $office === null ? null : (string) $office;
}

/** The last audit event so far: the next step's events come after it. */
function jnyMark(): int
{
    return (int) DB::scalar('SELECT coalesce(max(id), 0) FROM audit.events');
}

/**
 * The case's audit events after $since, oldest first, as "action by who as role";
 * a state change names its transition too.
 *
 * @return list<string>
 */
function jnyTrail(string $caseId, int $since = 0): array
{
    $names = [];
    foreach (test()->who as $key => $person) {
        $names[$person->id] = $key;
    }

    return array_map(function (object $row) use ($names): string {
        $by = $row->actor_kind === 'staff' ? ($names[$row->actor_ref] ?? 'someone else') : $row->actor_kind;
        $what = $row->action === 'case.state_changed' ? $row->action.' '.$row->transition : $row->action;

        return $what.' by '.$by.' as '.($row->actor_role ?? '-');
    }, DB::select(
        "SELECT action, actor_kind, actor_ref, actor_role, data->>'transition' AS transition FROM audit.events WHERE case_id = ? AND id > ? ORDER BY id",
        [$caseId, $since],
    ));
}

/**
 * The case's transitions, oldest first, as "tN by who as role".
 *
 * @return list<string>
 */
function jnyTransitions(string $caseId): array
{
    $prefix = 'case.state_changed ';

    return array_values(array_map(
        fn (string $line): string => substr($line, strlen($prefix)),
        array_filter(jnyTrail($caseId), fn (string $line): bool => str_starts_with($line, $prefix)),
    ));
}

/**
 * The events of the notices queued to the citizen so far, in order, each once.
 *
 * @return list<string>
 */
function jnyNotices(string $caseId): array
{
    return array_values(array_unique(array_map(fn (object $row): string => $row->event, DB::select(
        "SELECT u.event FROM messaging.notification_outbox o CROSS JOIN LATERAL unnest(o.events) WITH ORDINALITY AS u (event, n)
         WHERE o.case_id = ? AND o.status <> 'cancelled'
         ORDER BY o.created_at, o.id, u.n",
        [$caseId],
    ))));
}

/**
 * The case's clocks as a staff member sees them (the Grievance Office head
 * unless $as is given): kind => running, paused or stopped, the latest
 * generation of each.
 *
 * @return array<string, string>
 */
function jnyClocks(string $caseId, ?StaffUser $as = null): array
{
    $clocks = [];
    foreach (jnyAs('gms_staff', fn (): array => app(ListCaseClocks::class)->handle($as ?? test()->head, $caseId)) as $clock) {
        $clocks[$clock['kind']] = $clock['stopped_at'] !== null ? 'stopped' : ($clock['paused'] ? 'paused' : 'running');
    }
    ksort($clocks);

    return $clocks;
}

/** The running clock of $kind, as ListCaseClocks gives it. */
function jnyRunning(string $caseId, string $kind): array
{
    $running = array_values(array_filter(
        jnyAs('gms_staff', fn (): array => app(ListCaseClocks::class)->handle(test()->head, $caseId)),
        fn (array $clock): bool => $clock['kind'] === $kind && $clock['stopped_at'] === null,
    ));
    expect($running)->toHaveCount(1);

    return $running[0];
}

/**
 * The references in a staff member's queue.
 *
 * @return list<string>
 */
function jnyQueue(StaffUser $user, CaseQueue $queue): array
{
    return array_column(jnyAs('gms_staff', fn (): array => app(ListQueue::class)->handle($user, $queue)), 'reference');
}

/** The case as the citizen sees it. */
function jnyView(string $caseId, string $proof): array
{
    return jnyAs('gms_citizen', fn (): array => app(ViewCase::class)->handle($caseId, $proof));
}

/**
 * The case's messages as the citizen sees them: "author role: body".
 *
 * @return list<string>
 */
function jnyThread(string $caseId, string $proof): array
{
    return array_map(
        fn (array $message): string => $message['author_kind'].' '.($message['author_role'] ?? '-').': '.$message['body'],
        jnyAs('gms_citizen', fn (): array => app(CaseMessages::class)->list($caseId, $proof)),
    );
}

/** The worker's letter run. */
function jnyIssueLetters(): array
{
    return jnyAs('gms_worker', fn (): array => app(IssueLetters::class)->handle());
}

/**
 * The kinds of the letters the citizen can open, sorted.
 *
 * @return list<string>
 */
function jnyLetters(string $caseId, string $proof): array
{
    $kinds = array_column(jnyAs('gms_citizen', fn (): array => app(CitizenLetters::class)->list($caseId, $proof)), 'kind');
    sort($kinds);

    return $kinds;
}

/**
 * The people alerted about the case, as "L<level> <reason>: <name>".
 *
 * @return list<string>
 */
function jnyAlerts(string $caseId): array
{
    return array_map(fn (object $row): string => "L{$row->level} {$row->reason}: {$row->name}", DB::select(
        'SELECT e.level, e.reason, s.name FROM sla.escalation_alerts a
         JOIN sla.escalation_events e ON e.id = a.event_id
         JOIN access.staff_users s ON s.id = a.staff_id
         WHERE e.case_id = ? ORDER BY e.level, s.name',
        [$caseId],
    ));
}

/**
 * Moves the running resolution clock back in time so that it fell due a day
 * ago, as if the weeks had passed. The time inside a test's transaction does
 * not move, so the clock does.
 */
function jnyAge(string $caseId): void
{
    DB::statement('ALTER TABLE sla.case_clocks DISABLE TRIGGER guard_clock');
    DB::update(
        "UPDATE sla.case_clocks
         SET started_at = started_at - (due_at - now() + interval '1 day'),
             original_due_at = original_due_at - (due_at - now() + interval '1 day'),
             due_at = now() - interval '1 day'
         WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL",
        [$caseId],
    );
    DB::statement('ALTER TABLE sla.case_clocks ENABLE TRIGGER guard_clock');
}

function jnyToday(): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay();
}

function jnyLocalDay(): string
{
    return (string) DB::scalar('SELECT sla.local_day(now())::text');
}

/** Runs the deferred checks now, as the commit would. */
function jnyCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

beforeEach(function () {
    $this->granter = $this->staff('Synthetic Granter Jny');
    $this->approver = $this->staff('Synthetic Approver Jny');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-JNY-A', 'Synthetic water office') RETURNING id");
    $this->water = (string) DB::scalar("INSERT INTO config.categories (key, name, active) VALUES ('jny_water', 'Synthetic water supply', true) RETURNING id");

    $this->triage = jnyPerson('Synthetic Triage Officer Jny', ['triage_officer']);
    $this->officer = jnyPerson('Synthetic Officer Jny', ['case_officer'], $this->officeA);
    $this->supervisor = jnyPerson('Synthetic Supervisor Jny', ['supervisor'], $this->officeA);
    $this->appellate = jnyPerson('Synthetic Appellate Officer Jny', ['appellate_officer']);
    $this->head = jnyPerson('Synthetic Grievance Head Jny', ['grievance_office_head']);
    $this->handler = jnyPerson('Synthetic Queue Handler Jny', ['independent_queue_handler'], JNY_QUEUE);

    $this->who = [
        'triage' => $this->triage,
        'officer' => $this->officer,
        'supervisor' => $this->supervisor,
        'appellate' => $this->appellate,
        'head' => $this->head,
        'handler' => $this->handler,
    ];
});

it('walks a named web case from filing through a decision to a dismissed appeal (path A)', function () {
    $inside = jnyPerson('Synthetic Inside Appellate Jny', ['appellate_officer'], $this->officeA);
    $this->who = $this->who + ['inside' => $inside];

    // T1: the signed-in citizen files on the web and picks push notices.
    $session = jnySignIn(JNY_PHONE);
    $filed = jnyFile($session->token);
    $case = $filed->caseId;
    $proof = $filed->proof;
    $ref = $filed->reference;

    expect(jnyTrail($case))->toContain('case.state_changed t1 by citizen as -', 'notice.preferences_changed by citizen as -')
        ->and(jnyState($case))->toBe('registered')
        ->and(DB::scalar('SELECT identity_mode FROM cases.cases WHERE id = ?', [$case]))->toBe('identified')
        ->and(jnyView($case, $proof)['public_stage'])->toBe('received')
        ->and(jnyClocks($case))->toBe(['resolution' => 'running'])
        ->and(jnyNotices($case))->toBe([])
        ->and(jnyQueue($this->triage, CaseQueue::Triage))->toBe([$ref]);

    // T2 and the category, by the triage officer.
    $mark = jnyMark();
    expect(jnyMove($this->triage, $case, CaseAction::StartTriage, 'triage_officer'))->toBe('T2')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t2 by triage as triage_officer'])
        ->and(jnyState($case))->toBe('triage')
        ->and(jnyView($case, $proof)['public_stage'])->toBe('initial_review')
        ->and(jnyNotices($case))->toBe([]);

    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(SetCategory::class)->handle($this->triage, $case, $this->water));
    expect(jnyTrail($case, $mark))->toBe(['case.category_set by triage as triage_officer'])
        ->and(DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$case]))->toBe($this->water);

    // T3 to office A: the first-response clock starts and the citizen is told.
    $mark = jnyMark();
    expect(jnyMove($this->triage, $case, CaseAction::RouteCase, 'triage_officer', null, $this->officeA))->toBe('T3')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t3 by triage as triage_officer'])
        ->and(jnyState($case))->toBe('assigned')
        ->and(jnyOffice($case))->toBe($this->officeA)
        ->and(jnyClocks($case))->toBe(['first_response' => 'running', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t3'])
        ->and(jnyView($case, $proof)['public_stage'])->toBe('being_looked_into')
        ->and(jnyQueue($this->officer, CaseQueue::NotAccepted))->toBe([$ref]);

    // T5 by the case officer: the first response is met.
    $mark = jnyMark();
    expect(jnyMove($this->officer, $case, CaseAction::AcceptCase, 'case_officer'))->toBe('T5')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t5 by officer as case_officer'])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t3'])
        ->and(jnyQueue($this->officer, CaseQueue::NotAccepted))->toBe([])
        ->and(jnyQueue($this->officer, CaseQueue::MyCases))->toBe([$ref]);

    // Work on the case: a note, a message to the citizen, a task done.
    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(AddInternalNote::class)->handle($this->officer, $case, JNY_NOTE, 'en'));
    jnyAs('gms_staff', fn (): string => app(CaseThread::class)->post($this->officer, $case, JNY_MESSAGE, 'en'));
    $task = jnyAs('gms_staff', fn (): string => app(CaseTasks::class)->add(
        $this->officer, $case, 'task', JNY_TASK, $this->officer->id, jnyToday()->addDays(5)->toDateString(),
    ));
    jnyAs('gms_staff', fn () => app(CaseTasks::class)->complete($this->officer, $task, JNY_TASK_DONE));
    expect(jnyTrail($case, $mark))->toBe([
        'note.added by officer as case_officer',
        'message.posted by officer as case_officer',
        'task.added by officer as case_officer',
        'task.done by officer as case_officer',
    ])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyNotices($case))->toBe(['t3', 'message'])
        ->and(jnyThread($case, $proof))->toBe(['staff case_officer: '.JNY_MESSAGE]);

    // T7: the officer asks; the resolution clock pauses.
    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(RequestInformation::class)->handle($this->officer, $case, JNY_QUESTION, 'en'));
    expect(jnyTrail($case, $mark))->toBe([
        'case.state_changed t7 by officer as case_officer',
        'message.posted by officer as case_officer',
    ])
        ->and(jnyState($case))->toBe('awaiting_citizen')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'paused'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7'])
        ->and(jnyAs('gms_citizen', fn (): ?array => app(CaseMessages::class)->openRequest($case, $proof)))->not->toBeNull();

    // T8: the citizen answers; the clock runs again. Their own answer sends no notice.
    $mark = jnyMark();
    jnyAs('gms_citizen', fn (): string => app(CaseMessages::class)->answer($case, $proof, JNY_ANSWER, 'en'));
    expect(jnyTrail($case, $mark))->toBe([
        'message.posted by citizen as -',
        'case.state_changed t8 by citizen as -',
    ])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7'])
        ->and(jnyAs('gms_citizen', fn (): ?array => app(CaseMessages::class)->openRequest($case, $proof)))->toBeNull()
        ->and(jnyThread($case, $proof))->toBe([
            'staff case_officer: '.JNY_MESSAGE,
            'staff case_officer: '.JNY_QUESTION,
            'citizen -: '.JNY_ANSWER,
        ]);

    // T11: the officer proposes; the citizen sees nothing yet.
    $mark = jnyMark();
    jnyPropose($this->officer, $case, 'remedied');
    expect(jnyTrail($case, $mark))->toBe(['case.state_changed t11 by officer as case_officer'])
        ->and(jnyState($case))->toBe('pending_approval')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7'])
        ->and(jnyView($case, $proof)['resolution'])->toBeNull()
        ->and(jnyQueue($this->supervisor, CaseQueue::Approvals))->toBe([$ref])
        ->and(fn () => jnyMove($this->supervisor, $case, CaseAction::ApproveResolution, 'supervisor'))->toThrow(StepUpRequired::class)
        ->and(jnyState($case))->toBe('pending_approval');

    // T12: a supervisor approves with a fresh step-up; the rating window opens.
    $grant = jnyStepUp($this->supervisor, CaseAction::ApproveResolution, $case);
    $mark = jnyMark();
    expect(jnyMove($this->supervisor, $case, CaseAction::ApproveResolution, 'supervisor'))->toBe('T12')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t12 by supervisor as supervisor'])
        ->and(DB::scalar(
            "SELECT data->>'step_up_grant_id' FROM audit.events WHERE id > ? AND case_id = ? AND action = 'case.state_changed'",
            [$mark, $case],
        ))->toBe($grant)
        ->and(jnyState($case))->toBe('resolved')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'rating_window' => 'running', 'resolution' => 'stopped'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7', 't12'])
        ->and(jnyView($case, $proof)['public_stage'])->toBe('decision_made')
        ->and(jnyView($case, $proof)['resolution'])->toBe([
            'outcome' => 'remedied',
            'explanation' => JNY_EXPLANATION,
            'language' => 'en',
            'corrective_action' => JNY_CORRECTION,
            'resolved_on' => jnyLocalDay(),
        ]);

    // The worker issues the decision letter.
    $mark = jnyMark();
    expect(jnyIssueLetters())->toBe(['claimed' => 1, 'issued' => 1, 'failed' => 0])
        ->and(jnyTrail($case, $mark))->toBe(['case.letter_issued by system as -'])
        ->and(jnyLetters($case, $proof))->toBe(['t12']);

    // A Poor rating opens the appeal; T14 starts the appeal clock.
    $mark = jnyMark();
    expect(jnyAs('gms_citizen', fn (): bool => app(CitizenCaseActions::class)->rate($case, $proof, 2)))->toBeTrue()
        ->and(jnyTrail($case, $mark))->toBe(['case.rated by citizen as -'])
        ->and(jnyState($case))->toBe('resolved');

    $mark = jnyMark();
    jnyAs('gms_citizen', fn () => app(CitizenCaseActions::class)->appeal($case, $proof, 'unfair', JNY_GROUNDS, 'en'));
    expect(jnyTrail($case, $mark))->toBe(['case.state_changed t14 by citizen as -'])
        ->and(jnyState($case))->toBe('appeal')
        ->and(jnyClocks($case))->toBe(['appeal' => 'running', 'first_response' => 'stopped', 'rating_window' => 'stopped', 'resolution' => 'stopped'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7', 't12', 't14'])
        ->and(jnyView($case, $proof)['public_stage'])->toBe('appeal')
        ->and(jnyQueue($this->appellate, CaseQueue::Appeals))->toBe([$ref]);

    // An appellate officer of the lead office may not claim it; one outside it does.
    expect(fn () => jnyAs('gms_staff', fn (): string => app(ClaimAppeal::class)->handle($inside, $case)))->toThrow(TransitionRefused::class);

    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(ClaimAppeal::class)->handle($this->appellate, $case));
    expect(jnyTrail($case, $mark))->toBe(['appeal.claimed by appellate as appellate_officer'])
        ->and(DB::scalar('SELECT appellate_officer_id FROM cases.appeals WHERE case_id = ?', [$case]))->toBe($this->appellate->id);

    // T18: dismissed with reasons, after a step-up; the case closes.
    jnyStepUp($this->appellate, CaseAction::DismissAppeal, $case);
    $mark = jnyMark();
    expect(jnyAs('gms_staff', fn (): string => app(DecideAppeal::class)->handle(
        $this->appellate, $case, AppealDecision::Dismissed, 'decision_stands', JNY_REASONS, 'en',
    )))->toBe('T18')
        ->and(jnyTrail($case, $mark))->toBe([
            'case.state_changed t18 by appellate as appellate_officer',
            'appeal.decided by appellate as appellate_officer',
        ])
        ->and(jnyState($case))->toBe('closed/appeal_dismissed')
        ->and(jnyClocks($case))->toBe(['appeal' => 'stopped', 'first_response' => 'stopped', 'rating_window' => 'stopped', 'resolution' => 'stopped'])
        ->and(jnyNotices($case))->toBe(['t3', 'message', 't7', 't12', 't14', 't18']);

    $view = jnyView($case, $proof);
    expect($view['public_stage'])->toBe('closed')
        ->and($view['closure_reason'])->toBe('appeal_dismissed')
        ->and($view['appeal_decision'])->toMatchArray(['decision' => 'dismissed', 'reasons' => JNY_REASONS, 'language' => 'en'])
        ->and($view['resolution']['outcome'] ?? null)->toBe('remedied');

    expect(jnyIssueLetters())->toBe(['claimed' => 1, 'issued' => 1, 'failed' => 0])
        ->and(jnyLetters($case, $proof))->toBe(['t12', 't18'])
        ->and(DB::select('SELECT DISTINCT channel, template_key FROM messaging.notification_outbox WHERE case_id = ?', [$case]))
        ->toEqual([(object) ['channel' => 'push', 'template_key' => 'citizen.notice.generic']])
        ->and(jnyTransitions($case))->toBe([
            't1 by citizen as -',
            't2 by triage as triage_officer',
            't3 by triage as triage_officer',
            't5 by officer as case_officer',
            't7 by officer as case_officer',
            't8 by citizen as -',
            't11 by officer as case_officer',
            't12 by supervisor as supervisor',
            't14 by citizen as -',
            't18 by appellate as appellate_officer',
        ]);

    jnyCommitChecks();
});

it('lets no one approve their own proposal: a supervisor returns it and approves the next (path B)', function () {
    $dual = jnyPerson('Synthetic Dual Officer Jny', ['case_officer', 'supervisor'], $this->officeA);
    $this->who = $this->who + ['dual' => $dual];
    $filed = jnyFile();
    $case = $filed->caseId;
    jnyRouted($case);
    jnyMove($dual, $case, CaseAction::AcceptCase, 'case_officer');
    jnyPropose($dual, $case, 'not_upheld');

    // The maker also holds the supervisor role: four-eyes still refuses them.
    jnyStepUp($dual, CaseAction::ApproveResolution, $case);
    expect(fn () => jnyMove($dual, $case, CaseAction::ApproveResolution, 'supervisor'))->toThrow(TransitionRefused::class)
        ->and(jnyState($case))->toBe('pending_approval')
        ->and(jnyQueue($dual, CaseQueue::Approvals))->toBe([])
        ->and(jnyQueue($this->supervisor, CaseQueue::Approvals))->toBe([$filed->reference]);

    // T13: the other supervisor returns it; the citizen is not told.
    $mark = jnyMark();
    expect(jnyMove($this->supervisor, $case, CaseAction::ReturnProposal, 'supervisor', 'needs_detail'))->toBe('T13')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t13 by supervisor as supervisor'])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t3'])
        ->and(jnyView($case, $filed->proof)['resolution'])->toBeNull();

    // T11 again and T12 by the other supervisor. The proposals are listed
    // returned before approved (descending order of the decision).
    jnyPropose($dual, $case, 'remedied');
    jnyStepUp($this->supervisor, CaseAction::ApproveResolution, $case);
    $mark = jnyMark();
    expect(jnyMove($this->supervisor, $case, CaseAction::ApproveResolution, 'supervisor'))->toBe('T12')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t12 by supervisor as supervisor'])
        ->and(jnyState($case))->toBe('resolved')
        ->and(DB::select(
            'SELECT outcome_code, decision, proposed_by, decided_by FROM cases.resolution_proposals WHERE case_id = ? ORDER BY decision DESC',
            [$case],
        ))->toEqual([
            (object) ['outcome_code' => 'not_upheld', 'decision' => 'returned', 'proposed_by' => $dual->id, 'decided_by' => $this->supervisor->id],
            (object) ['outcome_code' => 'remedied', 'decision' => 'approved', 'proposed_by' => $dual->id, 'decided_by' => $this->supervisor->id],
        ])
        ->and(jnyNotices($case))->toBe(['t3', 't12'])
        ->and(jnyView($case, $filed->proof)['resolution']['outcome'] ?? null)->toBe('remedied')
        ->and(jnyTransitions($case))->toBe([
            't1 by citizen as -',
            't2 by triage as triage_officer',
            't3 by triage as triage_officer',
            't5 by dual as case_officer',
            't11 by dual as case_officer',
            't13 by supervisor as supervisor',
            't11 by dual as case_officer',
            't12 by supervisor as supervisor',
        ]);

    jnyCommitChecks();
});

it('closes a case early, tells the citizen why, and reopens it when the appeal is upheld (path C)', function (ClosureReason $closure, ?string $referral, ?string $explanation, string $reasonCode) {
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-JNY1', 'ombudsman', 'Synthetic ombudsman', 'Synthetic: call 0000', 'Synthetic: weekdays')");
    $filed = jnyFile();
    $case = $filed->caseId;
    jnyMove($this->triage, $case, CaseAction::StartTriage, 'triage_officer');

    // T4 by the triage officer: the case closes and a letter is due.
    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(CloseEarly::class)->handle($this->triage, $case, 'triage_officer', $closure, $reasonCode, $referral, $explanation));
    expect(jnyTrail($case, $mark))->toBe([
        'case.state_changed t4 by triage as triage_officer',
        'case.closed_early by triage as triage_officer',
    ])
        ->and(jnyState($case))->toBe('closed/'.$closure->value)
        ->and(jnyClocks($case))->toBe(['resolution' => 'stopped'])
        ->and(jnyNotices($case))->toBe(['t4'])
        ->and(DB::select('SELECT kind, status FROM cases.letters WHERE case_id = ?', [$case]))->toEqual([(object) ['kind' => 't4', 'status' => 'due']]);

    $view = jnyView($case, $filed->proof);
    expect($view['public_stage'])->toBe('closed')
        ->and($view['closure_reason'])->toBe($closure->value)
        ->and($view['early_closure']['reason_code'] ?? null)->toBe($reasonCode)
        ->and($view['early_closure']['explanation'] ?? null)->toBe($explanation)
        ->and($view['early_closure']['referral']['code'] ?? null)->toBe($referral);

    // T16: the citizen appeals the closure.
    $mark = jnyMark();
    jnyAs('gms_citizen', fn () => app(CitizenCaseActions::class)->appeal($case, $filed->proof, 'wrongly_closed', JNY_GROUNDS, 'en'));
    expect(jnyTrail($case, $mark))->toBe(['case.state_changed t16 by citizen as -'])
        ->and(jnyState($case))->toBe('appeal')
        ->and(jnyClocks($case))->toBe(['appeal' => 'running', 'resolution' => 'stopped'])
        ->and(jnyNotices($case))->toBe(['t4', 't16'])
        ->and(jnyQueue($this->appellate, CaseQueue::Appeals))->toBe([$filed->reference]);

    // T17: an appellate officer claims it and upholds it, to office A.
    jnyAs('gms_staff', fn (): string => app(ClaimAppeal::class)->handle($this->appellate, $case));
    jnyStepUp($this->appellate, CaseAction::UpholdAppeal, $case);
    $mark = jnyMark();
    expect(jnyAs('gms_staff', fn (): string => app(DecideAppeal::class)->handle(
        $this->appellate, $case, AppealDecision::Upheld, 'new_facts', null, null, $this->officeA,
    )))->toBe('T17')
        ->and(jnyTrail($case, $mark))->toBe([
            'case.state_changed t17 by appellate as appellate_officer',
            'appeal.decided by appellate as appellate_officer',
        ])
        ->and(jnyState($case))->toBe('assigned')
        ->and(jnyOffice($case))->toBe($this->officeA)
        ->and(jnyClocks($case))->toBe(['appeal' => 'stopped', 'first_response' => 'running', 'resolution' => 'running'])
        ->and(jnyNotices($case))->toBe(['t4', 't16', 't17'])
        ->and(jnyQueue($this->officer, CaseQueue::NotAccepted))->toBe([$filed->reference]);

    $view = jnyView($case, $filed->proof);
    expect(jnyIssueLetters())->toBe(['claimed' => 2, 'issued' => 2, 'failed' => 0])
        ->and(jnyLetters($case, $filed->proof))->toBe(['t17', 't4'])
        ->and($view['public_stage'])->toBe('being_looked_into')
        ->and($view['appeal_decision']['decision'] ?? null)->toBe('upheld')
        ->and(jnyTransitions($case))->toBe([
            't1 by citizen as -',
            't2 by triage as triage_officer',
            't4 by triage as triage_officer',
            't16 by citizen as -',
            't17 by appellate as appellate_officer',
        ]);

    jnyCommitChecks();
})->with([
    'redirected' => [ClosureReason::Redirected, 'R-JNY1', null, 'outside_mandate'],
    'not accepted' => [ClosureReason::NotAccepted, null, JNY_NOT_ACCEPTED, 'not_a_grievance'],
]);

it('pauses the resolution clock while the case is on hold and runs it again on resume (path D)', function () {
    $filed = jnyFile();
    $case = $filed->caseId;
    jnyRouted($case);
    jnyMove($this->officer, $case, CaseAction::AcceptCase, 'case_officer');

    // The officer asks for a hold; the supervisor sees it to decide.
    $mark = jnyMark();
    $request = jnyAs('gms_staff', fn (): string => app(RequestHold::class)->handle(
        $this->officer, $case, HoldReason::CourtCase, JNY_HOLD, 'en', jnyToday()->addDays(14),
    ));
    expect(jnyTrail($case, $mark))->toBe(['hold.requested by officer as case_officer'])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyNotices($case))->toBe(['t3'])
        ->and(jnyQueue($this->supervisor, CaseQueue::Approvals))->toBe([$filed->reference]);

    // T9 on approval: the public reason goes to the citizen and the clock pauses.
    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(DecideHoldRequest::class)->approve($this->supervisor, $request));
    expect(jnyTrail($case, $mark))->toBe([
        'case.state_changed t9 by supervisor as supervisor',
        'message.posted by supervisor as supervisor',
        'hold.request_approved by supervisor as supervisor',
    ])
        ->and(jnyState($case))->toBe('on_hold')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'paused'])
        ->and(jnyNotices($case))->toBe(['t3', 't9', 'message'])
        ->and(jnyThread($case, $filed->proof))->toBe(['staff supervisor: '.JNY_HOLD]);

    // T10 by the officer: the hold ends and the clock runs again.
    $mark = jnyMark();
    expect(jnyMove($this->officer, $case, CaseAction::ResumeCase, 'case_officer'))->toBe('T10')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t10 by officer as case_officer'])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyClocks($case))->toBe(['first_response' => 'stopped', 'resolution' => 'running'])
        ->and(DB::select('SELECT outcome, ended_at IS NOT NULL AS ended FROM cases.holds WHERE case_id = ?', [$case]))
        ->toEqual([(object) ['outcome' => 'resumed', 'ended' => true]])
        ->and(DB::select(
            'SELECT k.kind, p.cause, p.to_at IS NOT NULL AS ended FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id WHERE k.case_id = ? ORDER BY p.from_at',
            [$case],
        ))->toEqual([(object) ['kind' => 'resolution', 'cause' => 'on_hold', 'ended' => true]])
        ->and(jnyNotices($case))->toBe(['t3', 't9', 'message', 't10']);

    jnyCommitChecks();
});

it('escalates a case by hand and on a breach, alerting the people of each level (path E)', function () {
    $filed = jnyFile();
    $case = $filed->caseId;
    jnyRouted($case);
    jnyMove($this->officer, $case, CaseAction::AcceptCase, 'case_officer');

    // By hand: the officer raises it one level, to their supervisor.
    $mark = jnyMark();
    expect(jnyAs('gms_staff', fn (): int => app(EscalateManually::class)->handle($this->officer, $case, JNY_ESCALATION)))->toBe(1)
        ->and(jnyTrail($case, $mark))->toBe(['sla.escalated_manually by officer as case_officer'])
        ->and(DB::scalar('SELECT escalation_level FROM cases.cases WHERE id = ?', [$case]))->toBe(1)
        ->and(jnyAlerts($case))->toBe(['L1 manual: Synthetic Supervisor Jny'])
        ->and(jnyQueue($this->supervisor, CaseQueue::EscalatedToMe))->toBe([$filed->reference]);

    // The resolution clock falls due with no interim reply.
    jnyAge($case);
    $clock = jnyRunning($case, 'resolution');
    expect((float) $clock['used_pct'])->toBeGreaterThan(100.0)
        ->and(DB::scalar("SELECT due_at < now() FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$case]))->toBeTrue();

    // The worker's run goes straight to the Grievance Office head (L3).
    $mark = jnyMark();
    expect(jnyAs('gms_worker', fn (): array => app(EscalateCases::class)->handle()))->toBe(['cases' => 1, 'steps' => 1])
        ->and(jnyTrail($case, $mark))->toBe(['sla.escalated by system as -'])
        ->and(DB::scalar("SELECT data->>'reason' FROM audit.events WHERE id > ? AND case_id = ? AND action = 'sla.escalated'", [$mark, $case]))
        ->toBe('breach_without_reply')
        ->and(DB::scalar('SELECT escalation_level FROM cases.cases WHERE id = ?', [$case]))->toBe(3)
        ->and(jnyAlerts($case))->toBe([
            'L1 manual: Synthetic Supervisor Jny',
            'L3 breach_without_reply: Synthetic Grievance Head Jny',
        ])
        ->and(jnyQueue($this->head, CaseQueue::EscalatedToMe))->toBe([$filed->reference])
        ->and(jnyNotices($case))->toBe(['t3']);

    // A second run finds nothing more to do.
    expect(jnyAs('gms_worker', fn (): array => app(EscalateCases::class)->handle()))->toBe(['cases' => 1, 'steps' => 0]);

    jnyCommitChecks();
});

it('shows a senior-official case only to the independent queue handler, who takes it on (path F)', function () {
    $filed = jnyFile();
    $case = $filed->caseId;
    $ref = $filed->reference;
    // Routed first: once it is senior-official, no triage officer can see it to route it.
    jnyRouted($case);

    expect($this->visibleTo($this->handler->id))->toBe([])
        ->and($this->visibleTo($this->officer->id))->toBe([$ref]);

    $mark = jnyMark();
    jnyAs('gms_staff', fn (): string => app(SetSensitivity::class)->handle($this->triage, $case, 'senior_official', JNY_SENIOR));
    expect(jnyTrail($case, $mark))->toBe(['case.sensitivity_changed by triage as triage_officer'])
        ->and(DB::scalar('SELECT sensitivity FROM cases.cases WHERE id = ?', [$case]))->toBe('senior_official')
        ->and($this->visibleTo($this->handler->id))->toBe([$ref])
        ->and($this->visibleTo($this->triage->id))->toBe([])
        ->and($this->visibleTo($this->officer->id))->toBe([])
        ->and($this->visibleTo($this->supervisor->id))->toBe([])
        ->and($this->visibleTo($this->appellate->id))->toBe([])
        ->and($this->visibleTo($this->head->id))->toBe([])
        ->and(jnyQueue($this->handler, CaseQueue::IndependentQueue))->toBe([$ref])
        ->and(jnyQueue($this->officer, CaseQueue::NotAccepted))->toBe([])
        ->and(fn () => jnyMove($this->officer, $case, CaseAction::AcceptCase, 'case_officer'))->toThrow(CaseNotFound::class);

    // T5 by the queue handler.
    $mark = jnyMark();
    expect(jnyMove($this->handler, $case, CaseAction::AcceptCase, 'independent_queue_handler'))->toBe('T5')
        ->and(jnyTrail($case, $mark))->toBe(['case.state_changed t5 by handler as independent_queue_handler'])
        ->and(jnyState($case))->toBe('investigation')
        ->and(jnyQueue($this->handler, CaseQueue::MyCases))->toBe([$ref])
        ->and(jnyClocks($case, $this->handler))->toBe(['first_response' => 'stopped', 'resolution' => 'running']);

    jnyCommitChecks();
});
