<?php

use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\TransitionCase;
use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\CaseAction;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/*
| The citizen sees the approved resolution on the case page (issue #238;
| domain-model.md T12; Q86, Q87). Synthetic staff, cases and texts only;
| the Afaan Oromoo texts are placeholders, not real translations.
*/

const CRS_EXPLANATION = 'Synthetic placeholder: waajjirri lafa keessan ragaa isinii kenneera.';
const CRS_CORRECTION = 'Synthetic placeholder: the office will answer within ten working days.';

function crsStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$id, $role, test()->office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, test()->office]);

    return StaffUser::query()->findOrFail($id);
}

/** @param array<string, string|null> $columns */
function crsForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** A case of the office in Afaan Oromoo, routed and accepted by the officer (T3, T5). */
function crsCase(string $reference): string
{
    $case = test()->case($reference, test()->office);
    DB::update("UPDATE cases.cases SET locale = 'om' WHERE id = ?", [$case]);
    crsForce($case, ['state' => 'assigned']);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [test()->officer->id]);
    crsForce($case, ['state' => 'investigation']);
    DB::select("SELECT set_config('app.staff_id', '', true)");

    return $case;
}

function crsPropose(string $case, string $outcome = 'remedied', string $explanation = CRS_EXPLANATION): void
{
    app(ProposeResolution::class)->handle(test()->officer, $case, 'case_officer', $outcome, $explanation, CRS_CORRECTION, 'late_service');
}

function crsDecide(string $case, CaseAction $action = CaseAction::ApproveResolution): void
{
    if ($action->needsStepUp()) {
        StaffContext::run(test()->supervisor->id, fn () => DB::select('SELECT access.record_step_up(?, ?::uuid)', [$action->stepUpAction(), $case]));
    }
    app(TransitionCase::class)->handle(test()->supervisor, $case, $action, 'supervisor', $action === CaseAction::ReturnProposal ? 'needs_detail' : null);
}

/** A receipt holding the case, and a proof for it. */
function crsProof(string $caseId): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);

    return app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];
}

/** @return array<string, mixed>|null the resolution in the filer's view, as gms_citizen sees it */
function crsShown(?string $case = null): ?array
{
    $case ??= test()->case;
    $proof = crsProof($case);
    $row = test()->asRole('gms_citizen', null, fn () => DB::selectOne(
        'SELECT resolution_outcome, resolution_explanation, resolution_language, resolution_corrective_action, resolved_on FROM citizen.case_view(?::uuid, ?)',
        [$case, $proof],
    ));

    return $row->resolution_outcome === null && $row->resolved_on === null && $row->resolution_explanation === null ? null : (array) $row;
}

function crsToday(): string
{
    return (string) DB::scalar('SELECT sla.local_day(now())::text');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Crs');
    $this->approver = $this->staff('Approver Crs');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRS', 'Synthetic office') RETURNING id");
    $this->officer = crsStaff('Officer Crs', 'case_officer');
    $this->supervisor = crsStaff('Supervisor Crs', 'supervisor');
    $this->case = crsCase('HR-2026-CRS01');
});

it('shows nothing while the resolution is only proposed', function () {
    expect(crsShown())->toBeNull();
    crsPropose($this->case);

    expect(crsShown())->toBeNull();
});

it('shows the outcome, the explanation in the case language, the corrective action and the day, once approved', function () {
    crsPropose($this->case);
    // Proposed days before the supervisor approved it: the day shown is the approval's.
    DB::update("UPDATE cases.resolution_proposals SET proposed_at = now() - interval '3 days' WHERE case_id = ?", [$this->case]);
    crsDecide($this->case);

    expect(crsShown())->toBe([
        'resolution_outcome' => 'remedied',
        'resolution_explanation' => CRS_EXPLANATION,
        'resolution_language' => 'om',
        'resolution_corrective_action' => CRS_CORRECTION,
        'resolved_on' => crsToday(),
    ])
        ->and((new ViewCase)->handle($this->case, crsProof($this->case))['resolution'])->toBe([
            'outcome' => 'remedied',
            'explanation' => CRS_EXPLANATION,
            'language' => 'om',
            'corrective_action' => CRS_CORRECTION,
            'resolved_on' => crsToday(),
        ]);
});

it('shows the approved one, never one that was returned, and the latest after a new approval', function () {
    crsPropose($this->case, 'not_upheld', 'Synthetic: the first explanation.');
    crsDecide($this->case, CaseAction::ReturnProposal);
    crsPropose($this->case, 'remedied', 'Synthetic: the second explanation.');
    crsDecide($this->case);
    expect(crsShown()['resolution_explanation'])->toBe('Synthetic: the second explanation.');

    // An upheld appeal sends the case back; a new resolution is approved later.
    crsForce($this->case, ['state' => 'investigation']);
    crsPropose($this->case, 'partly_remedied', 'Synthetic: the third explanation.');
    crsDecide($this->case);

    expect(crsShown())->toMatchArray(['resolution_outcome' => 'partly_remedied', 'resolution_explanation' => 'Synthetic: the third explanation.']);
});

it('keeps it while the resolution stands: under appeal, closed after it, after a dismissed appeal', function (array $columns) {
    crsPropose($this->case);
    crsDecide($this->case);
    crsForce($this->case, $columns);

    expect(crsShown())->toMatchArray(['resolution_outcome' => 'remedied', 'resolution_explanation' => CRS_EXPLANATION]);
})->with([
    'under appeal' => [['state' => 'appeal']],
    'closed after rating' => [['state' => 'closed', 'closure_reason' => 'resolved', 'closed_at' => '2026-12-11 10:00+03']],
    'appeal dismissed' => [['state' => 'closed', 'closure_reason' => 'appeal_dismissed', 'closed_at' => '2026-12-11 10:00+03']],
]);

it('hides it once the case goes back to work, or is withdrawn', function (array $columns) {
    crsPropose($this->case);
    crsDecide($this->case);
    crsForce($this->case, $columns);

    expect(crsShown())->toBeNull();
})->with([
    'appeal upheld' => [['state' => 'assigned']],
    'reopened' => [['state' => 'investigation']],
    'withdrawn' => [['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => '2026-12-11 10:00+03']],
]);

it('shows a merged case nothing, not even its own earlier resolution', function () {
    $primary = crsCase('HR-2026-CRS02');
    crsPropose($primary);
    crsDecide($primary);
    crsPropose($this->case);
    crsDecide($this->case);
    crsForce($this->case, ['state' => 'closed', 'closure_reason' => 'merged', 'closed_at' => '2026-12-11 10:00+03', 'primary_case_id' => $primary]);

    expect(crsShown())->toBeNull()
        ->and(crsShown($primary))->toMatchArray(['resolution_outcome' => 'remedied']);
});

it('never names staff or gives the root cause', function () {
    crsPropose($this->case);
    crsDecide($this->case);
    $view = (new ViewCase)->handle($this->case, crsProof($this->case));

    expect(array_keys($view['resolution'] ?? []))->toBe(['outcome', 'explanation', 'language', 'corrective_action', 'resolved_on'])
        ->and(json_encode($view))->not->toContain('late_service')
        ->and(json_encode($view))->not->toContain('Crs');
});
