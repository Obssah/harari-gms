<?php

namespace App\Actions\Demo;

use App\Actions\Access\GrantStepUp;
use App\Actions\Cases\AddInternalNote;
use App\Actions\Cases\CaseTasks;
use App\Actions\Cases\DecideHoldRequest;
use App\Actions\Cases\ListCaseTransitions;
use App\Actions\Cases\ListHoldRequests;
use App\Actions\Cases\ListInternalNotes;
use App\Actions\Cases\ListQueue;
use App\Actions\Cases\ListResolutionProposals;
use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\RequestHold;
use App\Actions\Cases\RequestInformation;
use App\Actions\Cases\SetCategory;
use App\Actions\Cases\ShowCaseOverview;
use App\Actions\Cases\TransitionCase;
use App\Actions\Messaging\CaseThread;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\CaseTaskRefused;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\QueueNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Sleep;
use LogicException;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Throwable;

/**
 * The case work of the staging demo data (gms:demo-data; ADR-0048; issue
 * #1165). The demo staff take the test cases through a spread of states,
 * through the same actions as the staff pages, so every rule of the
 * database applies and the audit trail reads like real work.
 *
 * - The cases are those the demo staff find in their own queues.
 * - A case's plan comes from its number, the last six digits of its
 *   reference (PLAN). Cases 1 and 2 stay new, for triage; a case with a
 *   higher number than the plan has is left as it is.
 * - Each step looks first at where the case is, and is skipped when the
 *   case is past it, so a second run changes nothing.
 * - A state change is taken only when the case page offers it to the
 *   person (ListCaseTransitions), in the role it offers.
 * - A refusal stops that case's plan; the report says why, without the
 *   SQL or its values.
 *
 * The approval of a resolution needs a step-up. It is filled in as a
 * demo session's step-up dialog shows it (ADR-0048): the account's
 * current authenticator code, checked as usual (GrantStepUp).
 *
 * @phpstan-type CaseWork array{reference: string, from: string, to: string, steps: list<string>, stopped: ?string}
 */
final class DemoCaseWork
{
    /**
     * The plan of each test case, by its number: the category it gets,
     * the office it is routed to, and its steps, in order.
     *
     * @var array<int, array{category: ?string, office: ?string, steps: list<string>}>
     */
    public const PLAN = [
        1 => ['category' => null, 'office' => null, 'steps' => []],
        2 => ['category' => null, 'office' => null, 'steps' => []],
        3 => ['category' => 'demo_health_services', 'office' => null, 'steps' => ['triage', 'category', 'note']],
        4 => ['category' => 'demo_land_permits', 'office' => 'O-LAND', 'steps' => ['triage', 'category', 'route']],
        5 => ['category' => 'demo_land_permits', 'office' => 'O-LAND', 'steps' => ['triage', 'category', 'route', 'accept', 'note', 'message']],
        6 => ['category' => 'demo_water_supply', 'office' => 'O-WATER', 'steps' => ['triage', 'category', 'route', 'accept', 'note', 'task', 'propose', 'return']],
        7 => ['category' => 'demo_water_supply', 'office' => 'O-WATER', 'steps' => ['triage', 'category', 'route', 'accept', 'ask']],
        8 => ['category' => 'demo_water_supply', 'office' => 'O-WATER', 'steps' => ['triage', 'category', 'route', 'accept', 'request_hold', 'approve_hold']],
        9 => ['category' => 'demo_water_supply', 'office' => 'O-WATER', 'steps' => ['triage', 'category', 'route', 'accept', 'note', 'propose']],
        10 => ['category' => 'demo_water_supply', 'office' => 'O-WATER', 'steps' => ['triage', 'category', 'route', 'accept', 'message', 'propose', 'approve']],
    ];

    /**
     * Where the demo staff look for the test cases: demo key and queue.
     *
     * @var list<array{0: string, 1: CaseQueue}>
     */
    private const QUEUES = [
        ['triage-officer', CaseQueue::Triage],
        ['case-officer-water', CaseQueue::NotAccepted],
        ['case-officer-water', CaseQueue::MyCases],
        ['case-officer-land', CaseQueue::NotAccepted],
        ['case-officer-land', CaseQueue::MyCases],
    ];

    /** The demo case officer of each office the plan routes to. */
    private const OFFICERS = ['O-WATER' => 'case-officer-water', 'O-LAND' => 'case-officer-land'];

    /** The demo supervisor of each office the plan routes to. */
    private const SUPERVISORS = ['O-WATER' => 'supervisor-water'];

    /** The states of a case being worked on, where notes, messages and tasks belong. */
    private const WORKED = ['triage', 'assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval'];

    /** How each state change is named in the report. */
    private const DONE = [
        'start_triage' => 'triage started',
        'route_case' => 'routed',
        'accept_case' => 'accepted',
        'return_proposal' => 'proposal returned',
    ];

    /** The internal note on a case of each office ('' for a case in triage). Synthetic, marked (TEST). */
    private const NOTES = [
        '' => '(TEST) Demo note: the filing is complete and the category is set. Checking which office handles it.',
        'O-WATER' => '(TEST) Demo note: the meter reading in the file does not match the bill. Asked the bureau for its reading log.',
        'O-LAND' => '(TEST) Demo note: the permit file was found at the land office. Checking why it has not moved.',
    ];

    private const MESSAGE = '(TEST) Demo message: an officer has your grievance and is looking into it. You will hear from us here. This is synthetic demo text.';

    private const TASK = '(TEST) Check the meter reading on site';

    private const QUESTION = '(TEST) Demo question: please send the date and the amount of your last water bill. This is synthetic demo text.';

    private const HOLD = '(TEST) Demo hold: the meter is being tested by the standards office. The case is looked at again by the review date.';

    private const OUTCOME = 'remedied';

    private const EXPLANATION = '(TEST) Demo outcome: the bill was corrected, and the difference is credited to your account. This is synthetic demo text.';

    private const CORRECTIVE_ACTION = '(TEST) Meter readings are checked twice before a bill is sent.';

    /** Why the supervisor returns a proposal: one of the reasons the case page offers. */
    private const RETURN_REASON = 'needs_detail';

    public function __construct(
        private readonly ListQueue $queues,
        private readonly ShowCaseOverview $overview,
        private readonly ListCaseTransitions $transitions,
        private readonly TransitionCase $transition,
        private readonly SetCategory $setCategory,
        private readonly AddInternalNote $addNote,
        private readonly ListInternalNotes $listNotes,
        private readonly CaseThread $thread,
        private readonly CaseTasks $tasks,
        private readonly RequestInformation $requestInformation,
        private readonly RequestHold $requestHold,
        private readonly ListHoldRequests $listHoldRequests,
        private readonly DecideHoldRequest $decideHold,
        private readonly ProposeResolution $proposeResolution,
        private readonly ListResolutionProposals $listProposals,
        private readonly GrantStepUp $grantStepUp,
        private readonly Google2FA $google2fa,
    ) {}

    /**
     * Works each test case with a plan that the demo staff find in their
     * queues, in the order of the references.
     *
     * @param  array<string, StaffUser>  $accounts  the demo accounts, by demo key
     * @param  array<string, string>  $categories  category key => id
     * @param  array<string, string>  $offices  office code => id
     * @return list<CaseWork>
     */
    public function handle(array $accounts, array $categories, array $offices): array
    {
        $done = [];
        foreach ($this->cases($accounts) as $reference => [$caseId, $plan]) {
            $done[] = $this->work($accounts, $categories, $offices, $reference, $caseId, $plan);
        }

        return $done;
    }

    /** A case's number in its year: the last six digits of GMS-<year>-<number>. */
    public static function number(string $reference): ?int
    {
        return preg_match('/^GMS-\d{4}-(\d{6})$/', $reference, $match) === 1 ? (int) $match[1] : null;
    }

    /** Why a step was refused, without the SQL or its values. */
    public static function why(Throwable $e): string
    {
        return $e instanceof QueryException ? 'the database refused it (SQLSTATE '.$e->getCode().')' : $e->getMessage();
    }

    /**
     * @param  array<string, StaffUser>  $accounts
     * @return array<string, array{0: string, 1: array{category: ?string, office: ?string, steps: list<string>}}> reference => [case id, plan], in the order of the references
     */
    private function cases(array $accounts): array
    {
        $found = [];
        foreach (self::QUEUES as [$key, $queue]) {
            try {
                $rows = $this->queues->handle($accounts[$key], $queue);
            } catch (QueueNotAllowed) {
                continue;
            }

            foreach ($rows as $row) {
                $plan = self::PLAN[self::number($row['reference']) ?? 0] ?? null;
                if ($plan !== null) {
                    $found[$row['reference']] = [$row['id'], $plan];
                }
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * @param  array<string, StaffUser>  $accounts
     * @param  array<string, string>  $categories
     * @param  array<string, string>  $offices
     * @param  array{category: ?string, office: ?string, steps: list<string>}  $plan
     * @return CaseWork
     */
    private function work(array $accounts, array $categories, array $offices, string $reference, string $caseId, array $plan): array
    {
        $from = $this->where($accounts['triage-officer'], $caseId);
        $steps = $plan['steps'] === [] ? ['left new, for triage'] : [];
        $stopped = null;

        foreach ($plan['steps'] as $step) {
            try {
                $did = $this->step($step, $plan, $accounts, $categories, $offices, $caseId);
            } catch (RuntimeException|LogicException|AuthorizationException $e) {
                $stopped = "{$step}: ".self::why($e);

                break;
            }

            if ($did !== null) {
                $steps[] = $did;
            }
        }

        return [
            'reference' => $reference,
            'from' => $from,
            'to' => $this->where($accounts['triage-officer'], $caseId),
            'steps' => $steps,
            'stopped' => $stopped,
        ];
    }

    /**
     * Takes one step of a case's plan, as the demo account whose work it
     * is, when the case is where the step starts.
     *
     * @param  array{category: ?string, office: ?string, steps: list<string>}  $plan
     * @param  array<string, StaffUser>  $accounts
     * @param  array<string, string>  $categories
     * @param  array<string, string>  $offices
     * @return ?string what was done; null when the case is past the step
     */
    private function step(string $step, array $plan, array $accounts, array $categories, array $offices, string $caseId): ?string
    {
        $office = $plan['office'] ?? '';
        $user = $accounts[self::actor($step, $office)];
        $case = $this->overview->handle($user, $caseId);
        $at = $case['state'];
        $worked = in_array($at, self::WORKED, true);

        return match ($step) {
            'triage' => $at === 'registered' ? $this->move($user, $caseId, CaseAction::StartTriage) : null,
            'category' => $worked && $case['category_id'] === null ? $this->categorise($user, $caseId, $categories, (string) $plan['category']) : null,
            'route' => $at === 'triage'
                ? $this->move($user, $caseId, CaseAction::RouteCase, officeId: $offices[$office] ?? throw new LogicException("The directory has no office {$office}.")).' to '.$office
                : null,
            'accept' => $at === 'assigned' ? $this->move($user, $caseId, CaseAction::AcceptCase) : null,
            'note' => $worked ? $this->note($user, $caseId, self::NOTES[$office] ?? self::NOTES['']) : null,
            'message' => $worked ? $this->message($user, $caseId) : null,
            'task' => $worked ? $this->task($user, $caseId) : null,
            'ask' => $at === 'investigation' ? $this->ask($user, $caseId) : null,
            'request_hold' => $at === 'investigation' ? $this->askForHold($user, $caseId) : null,
            'approve_hold' => $at === 'investigation' ? $this->approveHold($user, $caseId) : null,
            'propose' => $at === 'investigation' ? $this->propose($user, $caseId) : null,
            'approve' => $at === 'pending_approval' ? $this->approve($user, $caseId) : null,
            'return' => $at === 'pending_approval' ? $this->move($user, $caseId, CaseAction::ReturnProposal, self::RETURN_REASON) : null,
            default => throw new LogicException("No demo step {$step}."),
        };
    }

    /** The demo account whose work $step is, on a case of $office ('' before it is routed). */
    private static function actor(string $step, string $office): string
    {
        return match ($step) {
            'triage', 'category', 'route' => 'triage-officer',
            'approve_hold', 'approve', 'return' => self::SUPERVISORS[$office] ?? throw new LogicException("No demo supervisor for {$office}."),
            default => self::OFFICERS[$office] ?? 'triage-officer',
        };
    }

    /** Where the case is, as $user sees it; "?" when they cannot see it. */
    private function where(StaffUser $user, string $caseId): string
    {
        try {
            return $this->overview->handle($user, $caseId)['state'];
        } catch (CaseNotFound) {
            return '?';
        }
    }

    /**
     * The role the case page offers $action in to $user on the case.
     *
     * @throws TransitionRefused when the page does not offer it
     */
    private function role(StaffUser $user, string $caseId, CaseAction $action): string
    {
        foreach ($this->transitions->handle($user, $caseId) as $offered) {
            if ($offered['action'] === $action->value) {
                return $offered['role'];
            }
        }

        throw new TransitionRefused("{$action->value} is not offered to {$user->name} on this case.");
    }

    /** A state change the case page offers, in the role it offers it in. */
    private function move(StaffUser $user, string $caseId, CaseAction $action, ?string $reasonCode = null, ?string $officeId = null): string
    {
        $this->transition->handle($user, $caseId, $action, $this->role($user, $caseId, $action), $reasonCode, officeId: $officeId);

        return self::DONE[$action->value] ?? $action->value;
    }

    /** @param  array<string, string>  $categories  category key => id */
    private function categorise(StaffUser $user, string $caseId, array $categories, string $key): string
    {
        $this->setCategory->handle($user, $caseId, $categories[$key] ?? throw new LogicException("No category {$key}."));

        return 'category set';
    }

    private function note(StaffUser $user, string $caseId, string $body): ?string
    {
        foreach ($this->listNotes->handle($user, $caseId) as $note) {
            if ($note['author_staff_id'] === $user->id && $note['body'] === $body) {
                return null;
            }
        }
        $this->addNote->handle($user, $caseId, $body, 'en');

        return 'internal note';
    }

    private function message(StaffUser $user, string $caseId): ?string
    {
        if ($this->posted($user, $caseId, self::MESSAGE)) {
            return null;
        }
        $this->thread->post($user, $caseId, self::MESSAGE, 'en');

        return 'message to the citizen';
    }

    /** Whether the case's thread holds $body already. */
    private function posted(StaffUser $user, string $caseId, string $body): bool
    {
        return in_array($body, array_column($this->thread->forCase($user, $caseId), 'body'), true);
    }

    /** A task for the officer themselves, due in five days. */
    private function task(StaffUser $user, string $caseId): ?string
    {
        if (in_array(self::TASK, array_column($this->tasks->forCase($user, $caseId), 'title'), true)) {
            return null;
        }
        if (! array_key_exists($user->id, $this->tasks->assignees($user, $caseId))) {
            throw new CaseTaskRefused("{$user->name} cannot be given a task on this case.");
        }
        $this->tasks->add($user, $caseId, 'task', self::TASK, $user->id, self::today()->addDays(5)->toDateString());

        return 'task';
    }

    /** T7, once: the question goes to the citizen and the case waits. */
    private function ask(StaffUser $officer, string $caseId): ?string
    {
        if ($this->posted($officer, $caseId, self::QUESTION)) {
            return null;
        }
        $this->role($officer, $caseId, CaseAction::RequestInformation);
        $this->requestInformation->handle($officer, $caseId, self::QUESTION, 'en');

        return 'asked the citizen';
    }

    /** The officer asks a supervisor for a hold, once, as the case page offers it to whoever may ask the citizen. */
    private function askForHold(StaffUser $officer, string $caseId): ?string
    {
        if ($this->listHoldRequests->handle($officer, $caseId) !== []) {
            return null;
        }
        $this->role($officer, $caseId, CaseAction::RequestInformation);
        $this->requestHold->handle($officer, $caseId, HoldReason::StatutoryProcess, self::HOLD, 'en', self::today()->addDays(14));

        return 'hold requested';
    }

    /** The supervisor approves the waiting hold request, as the case page offers it to whoever may put the case on hold. */
    private function approveHold(StaffUser $supervisor, string $caseId): ?string
    {
        foreach ($this->listHoldRequests->handle($supervisor, $caseId) as $request) {
            if ($request['decision'] === null) {
                $this->role($supervisor, $caseId, CaseAction::PutOnHold);
                $this->decideHold->approve($supervisor, $request['id']);

                return 'hold approved';
            }
        }

        return null;
    }

    /** T11, once: never again after a proposal was returned. */
    private function propose(StaffUser $officer, string $caseId): ?string
    {
        if ($this->listProposals->handle($officer, $caseId) !== []) {
            return null;
        }
        $this->proposeResolution->handle(
            $officer,
            $caseId,
            $this->role($officer, $caseId, CaseAction::ProposeResolution),
            self::OUTCOME,
            self::EXPLANATION,
            self::CORRECTIVE_ACTION,
        );

        return 'resolution proposed';
    }

    /** T12, by a supervisor who did not propose it, with a step-up. */
    private function approve(StaffUser $supervisor, string $caseId): string
    {
        $role = $this->role($supervisor, $caseId, CaseAction::ApproveResolution);
        if (! $this->stepUp($supervisor, $caseId, CaseAction::ApproveResolution)) {
            throw new TransitionRefused('The demo supervisor\'s authenticator code was refused: run the command again in a minute.');
        }
        $this->transition->handle($supervisor, $caseId, CaseAction::ApproveResolution, $role);

        return 'resolution approved';
    }

    /**
     * The step-up dialog as a demo session fills it in (ADR-0048): the
     * account's current code, checked as usual. A code is taken once, so
     * when a visitor used this 30-second step's code for the same account,
     * it is tried once more with the next one.
     */
    private function stepUp(StaffUser $user, string $caseId, CaseAction $action): bool
    {
        $secret = $user->getAppAuthenticationSecret();
        if ($secret === null) {
            return false;
        }

        if ($this->grantStepUp->handle($user, $action->stepUpAction(), $caseId, $this->google2fa->getCurrentOtp($secret), null)) {
            return true;
        }
        Sleep::for(31 - time() % 30)->seconds();

        return $this->grantStepUp->handle($user, $action->stepUpAction(), $caseId, $this->google2fa->getCurrentOtp($secret), null);
    }

    /** Today in Addis Ababa, where due and review dates are counted. */
    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay();
    }
}
