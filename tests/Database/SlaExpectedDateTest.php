<?php

use App\Actions\Intake\OpenReceipt;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Ports\KeyManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The citizen's expected decision date (issue #129; sla-escalation.md §8;
| screen A17). Synthetic cases only.
*/

function sexpUtc(string $local): string
{
    return CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
}

function sexpCase(string $local, string $state = 'investigation'): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, created_at, state_changed_at) VALUES (?, ?, ?) RETURNING id',
        ['GMS-2019-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), sexpUtc($local), sexpUtc($local)],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    sexpMove($id, $state, $local);

    return $id;
}

/** @param array<string, string|null> $more */
function sexpMove(string $caseId, string $state, string $local, array $more = []): void
{
    $columns = ['state' => $state, 'state_changed_at' => sexpUtc($local)] + $more;
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The citizen's view of a case, through a receipt and its proof, as gms_citizen. */
function sexpView(string $caseId): object
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);
    $proof = app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];

    return test()->asRole('gms_citizen', null, fn () => DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]));
}

it('shows the local date of the resolution deadline', function () {
    $view = sexpView(sexpCase('2026-09-11 10:00'));

    expect($view->expected_by)->toBe('2026-10-02');
});

it('shows a case registered just before the local midnight on its own local day', function () {
    // 20:59 UTC is 23:59 in Addis Ababa: day 1 is the 12th.
    expect(sexpView(sexpCase('2026-09-11 23:59'))->expected_by)->toBe('2026-10-02')
        ->and(sexpView(sexpCase('2026-09-12 00:00'))->expected_by)->toBe('2026-10-03');
});

it('moves the date with an approved extension', function () {
    $case = sexpCase('2026-09-11 10:00');
    DB::update(
        "UPDATE sla.case_clocks SET extension_days = 10, due_at = due_at + interval '10 days' WHERE case_id = ? AND kind = 'resolution'",
        [$case],
    );

    expect(sexpView($case)->expected_by)->toBe('2026-10-12');
});

it('counts an open pause as if it ended now, so the date never shows as passed', function () {
    $start = CarbonImmutable::now('Africa/Addis_Ababa')->subDays(2)->setTime(10, 0);
    $case = sexpCase($start->format('Y-m-d H:i'));
    sexpMove($case, 'awaiting_citizen', CarbonImmutable::now('Africa/Addis_Ababa')->subHours(3)->format('Y-m-d H:i'));

    $view = sexpView($case);
    expect($view->public_note)->toBe('information_needed')
        ->and($view->expected_by)->toBe($start->addDays(22)->toDateString());
});

it('shows a merged case the date of its primary case', function () {
    $primary = sexpCase('2026-09-15 10:00');
    $merged = sexpCase('2026-09-11 10:00');
    sexpMove($merged, 'closed', '2026-09-16 10:00', [
        'closure_reason' => 'merged', 'closed_at' => sexpUtc('2026-09-16 10:00'), 'primary_case_id' => $primary,
    ]);

    expect(sexpView($merged)->expected_by)->toBe('2026-10-06');
});

it('shows no date once a decision is made, during an appeal or when closed', function () {
    $resolved = sexpCase('2026-09-11 10:00', 'resolved');
    $appeal = sexpCase('2026-09-11 10:00', 'appeal');
    $closed = sexpCase('2026-09-11 10:00');
    sexpMove($closed, 'closed', '2026-09-20 10:00', ['closure_reason' => 'withdrawn', 'closed_at' => sexpUtc('2026-09-20 10:00')]);

    expect([sexpView($resolved)->expected_by, sexpView($appeal)->expected_by, sexpView($closed)->expected_by])
        ->toBe([null, null, null]);
});

it('never shows the citizen SLA health, escalation or deadlines as times', function () {
    expect(array_keys((array) sexpView(sexpCase('2026-09-11 10:00'))))
        ->toBe([
            'reference', 'public_stage', 'public_note', 'closure_reason', 'stage_since', 'expected_by',
            'interim_reason', 'interim_explanation', 'interim_language', 'interim_new_date',
            'appeal_decision', 'appeal_reasons', 'appeal_reasons_language', 'appeal_decided_on',
            'resolution_outcome', 'resolution_explanation', 'resolution_language', 'resolution_corrective_action', 'resolved_on',
            'early_reason_code', 'early_explanation', 'early_language', 'referral_code', 'referral_kind',
            'referral_name', 'referral_name_lang', 'referral_contact', 'referral_hours', 'referral_hours_lang',
        ]);
});
