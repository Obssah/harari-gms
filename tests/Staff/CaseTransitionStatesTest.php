<?php

use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\RequestInformation;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\HoldReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Transitions in their allowed states only (staff-console-map.md §8 item 7;
| issue #596; domain-model.md §1.3). One case in each of the ten states,
| and one member of staff who holds every staff role a rule names, across
| the region. On the C05 page, a button that changes the state shows only
| in a state its rule starts from. A forged request for any staff
| transition from any other state is refused by the database, which names
| the state, and the case does not move. Synthetic staff and cases only.
*/

const CST_STATES = ['registered', 'triage', 'assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'resolved', 'appeal', 'closed'];

/**
 * Each C05 header action that changes the case's state, or asks for or
 * decides such a change, => the rule whose starting states it needs.
 */
const CST_BUTTONS = [
    'start_triage' => 'start_triage',
    'redirect' => 'close_early',
    'not_accept' => 'close_early',
    'route_case' => 'route_case',
    'accept_case' => 'accept_case',
    'transfer_case' => 'transfer_case',
    'request_information' => 'request_information',
    'cancel_request' => 'cancel_request',
    'put_on_hold' => 'put_on_hold',
    'request_hold' => 'put_on_hold',
    'approve_hold' => 'put_on_hold',
    'resume_case' => 'resume_case',
    'propose_resolution' => 'propose_resolution',
    'approve_resolution' => 'approve_resolution',
    'return_proposal' => 'return_proposal',
    'claim_appeal' => 'uphold_appeal',
    'reassign_appeal' => 'uphold_appeal',
    'uphold_appeal' => 'uphold_appeal',
    'dismiss_appeal' => 'dismiss_appeal',
    'request_no_response' => 'close_no_response',
    'approve_no_response' => 'close_no_response',
    'close_no_response' => 'close_no_response',
    'merge_case' => 'merge_case',
    'reopen_case' => 'reopen_case',
];

/** Every staff rule: action => [its starting states, the first role it names]. @return array<string, array{0: list<string>, 1: string}> */
function cstRules(): array
{
    $rules = [];
    foreach (DB::select("SELECT action, array_agg(from_state ORDER BY from_state)::text AS states, min(roles[1]) AS role FROM cases.transition_rules WHERE actor_kind = 'staff' GROUP BY action ORDER BY action") as $row) {
        $rules[$row->action] = [explode(',', trim($row->states, '{}')), $row->role];
    }

    return $rules;
}

/** A case of the office in $state, straight into the table. */
function cstCase(string $state): string
{
    static $n = 0;
    $n++;
    $id = test()->case(sprintf('GMS-2019-596%03d', $n), test()->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    if ($state === 'closed') {
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = clock_timestamp() WHERE id = ?", [$id]);
    } else {
        DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    }
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** The case's state, read as the test superuser. */
function cstState(string $case): string
{
    DB::statement('RESET ROLE');
    try {
        return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$case]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** Asks for $action on $case the way the site would, as $user. */
function cstForge(StaffUser $user, string $case, string $action, string $role): void
{
    match ($action) {
        'request_information' => app(RequestInformation::class)->handle($user, $case, 'A synthetic question?', 'en'),
        'put_on_hold' => app(PutOnHold::class)->handle($user, $case, HoldReason::CourtCase, 'A synthetic reason.', 'en', now()->addDays(10)),
        'uphold_appeal' => app(DecideAppeal::class)->handle($user, $case, AppealDecision::Upheld, 'synthetic_reason', 'Synthetic reasons.', 'en', test()->otherOffice),
        'dismiss_appeal' => app(DecideAppeal::class)->handle($user, $case, AppealDecision::Dismissed, 'synthetic_reason', 'Synthetic reasons.', 'en'),
        default => app(TransitionCase::class)->handle($user, $case, CaseAction::from($action), $role, 'synthetic_reason', closureReason: ClosureReason::Redirected, officeId: test()->otherOffice),
    };
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cst');
    $this->approver = $this->staff('Approver Cst');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CST-A', 'Synthetic Office Cst A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CST-B', 'Synthetic Office Cst B') RETURNING id");

    $user = new StaffUser(['name' => 'Staff all roles Cst', 'email' => 'all.cst@gms.invalid']);
    $user->password_hash = 'synthetic-password-cst';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();
    foreach (array_unique(array_column(cstRules(), 1)) as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
            [$user->id, $role, $this->granter, $this->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);
    $this->user = $user->refresh();

    $this->cases = [];
    foreach (CST_STATES as $state) {
        $this->cases[$state] = cstCase($state);
    }

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('knows every staff rule and every state', function () {
    $rules = cstRules();

    expect(array_values(array_unique(CST_BUTTONS)))->toEqualCanonicalizing(array_keys($rules))
        ->and(array_values(array_unique(array_merge(...array_column($rules, 0)))))->toEqualCanonicalizing(CST_STATES);
});

it('shows a state-changing button on C05 only in a state its rule starts from', function () {
    $rules = cstRules();
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->user);

    $shown = [];
    foreach (CST_STATES as $state) {
        $page = Livewire::test(CasePage::class, ['case' => $this->cases[$state]])->instance();
        foreach (CST_BUTTONS as $button => $rule) {
            $action = $page->getAction($button);
            expect($action)->not->toBeNull("C05 has no action {$button}");
            if ($action->isVisible()) {
                $shown[$state][] = $button;
                expect(in_array($state, $rules[$rule][0], true))->toBeTrue("{$button} shows on a case in {$state}, but {$rule} starts only from ".implode(', ', $rules[$rule][0]));
            }
        }
    }

    // The page does offer the buttons in their own states, so the check above can fail.
    expect($shown['registered'])->toContain('start_triage', 'redirect', 'merge_case')
        ->and($shown['triage'])->toContain('route_case', 'not_accept')
        ->and($shown['investigation'])->toContain('request_information', 'put_on_hold', 'propose_resolution', 'transfer_case')
        ->and($shown['pending_approval'])->toContain('approve_resolution', 'return_proposal')
        ->and($shown['on_hold'])->toContain('resume_case')
        ->and($shown['closed'])->toBe(['reopen_case']);
});

it('refuses a forged request for every staff transition from every state it does not start from', function () {
    $refused = 0;
    foreach (cstRules() as $action => [$from, $role]) {
        foreach (array_diff(CST_STATES, $from) as $state) {
            $case = $this->cases[$state];
            DB::statement('SET ROLE gms_staff');

            try {
                cstForge($this->user, $case, $action, $role);
                $this->fail("{$action} was allowed on a case in {$state}");
            } catch (TransitionNotAllowed $e) {
                $previous = $e->getPrevious();
                expect($previous)->toBeInstanceOf(QueryException::class);
                $message = $previous instanceof QueryException ? (string) ($previous->errorInfo[2] ?? '') : '';
                // T20 first asks whether the no-reply period has passed, which it cannot have outside
                // awaiting_citizen; an appeal decision first asks for an appeal under review.
                expect($message)->toContain(match ($action) {
                    'close_no_response' => 'no-reply period',
                    'uphold_appeal', 'dismiss_appeal' => 'only an appeal under review is decided',
                    default => "{$action} is not allowed from {$state}",
                });
            }

            expect(cstState($case))->toBe($state);
            $refused++;
        }
    }

    expect($refused)->toBeGreaterThan(100);
});

it('runs no hidden button, however the request is put together', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->user);

    foreach (['registered' => 'reopen_case', 'closed' => 'start_triage', 'investigation' => 'approve_resolution', 'pending_approval' => 'resume_case', 'awaiting_citizen' => 'propose_resolution'] as $state => $button) {
        $case = $this->cases[$state];
        $page = Livewire::test(CasePage::class, ['case' => $case])->assertActionHidden($button);

        // Mounting it is refused, so there is nothing to run.
        $page->call('mountAction', $button)->assertSet('mountedActions', [])->call('callMountedAction');

        // Nor does a mounted action written straight into the component's state run.
        $page->set('mountedActions', [['name' => $button, 'arguments' => [], 'context' => [], 'data' => ['reason' => 'synthetic_reason']]]);
        try {
            $page->call('callMountedAction');
        } catch (Throwable $e) {
            expect($e)->not->toBeInstanceOf(QueryException::class)->not->toBeInstanceOf(TransitionNotAllowed::class);
        }

        expect(cstState($case))->toBe($state);
    }
});
