<?php

use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\CaseState;
use App\Domain\Cases\PublicStage;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The receipt credential (ADR-0017; threat-model.md §6.1 controls 2–4,
| TM-2.2, TM-3.2; data-model.md §11 rule 9). Synthetic data only.
*/

/** Issue a receipt for these cases, as register_case will. Returns [code, receipt id]. */
function rcIssue(array $caseIds, string $pin = '492107'): array
{
    $code = ReceiptCode::generate();
    $lookup = app(KeyManager::class)->hmac('receipt-pepper', $code->normalised());
    $id = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [$lookup, ReceiptPin::hash($pin)],
    );
    foreach ($caseIds as $caseId) {
        DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$id, $caseId]);
    }

    return [$code, $id];
}

/** citizen.case_view as gms_citizen; null when refused. */
function rcView(string $caseId, ?string $proof): ?object
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        $row = DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]);
        DB::statement('RESET ROLE');
        DB::commit();

        return $row;
    } catch (QueryException $e) {
        DB::rollBack();
        expect($e->getCode())->toBe('P0002');

        return null;
    }
}

function rcForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

beforeEach(function () {
    $this->case = $this->case('GMS-2019-000701', null);
    [$this->code, $this->receipt] = rcIssue([$this->case]);
    $this->open = app(OpenReceipt::class);
});

it('opens the case with the right receipt and PIN, and shows only the public stage', function () {
    $result = $this->open->handle(strtolower($this->code->display()), '492107');

    expect($result->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($result->proofs))->toBe([$this->case])
        ->and($result->expiresAt?->getTimestamp())->toBeGreaterThan(time() + 14 * 60);

    $view = rcView($this->case, $result->proofs[$this->case]);
    expect((array) $view)->toBe([
        'reference' => 'GMS-2019-000701',
        'public_stage' => 'received',
        'public_note' => null,
        'closure_reason' => null,
        'stage_since' => $view->stage_since,
        'expected_by' => DB::scalar(
            "SELECT to_char(due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD') FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'",
            [$this->case],
        ),
        'interim_reason' => null,
        'interim_explanation' => null,
        'interim_language' => null,
        'interim_new_date' => null,
        'appeal_decision' => null,
        'appeal_reasons' => null,
        'appeal_reasons_language' => null,
        'appeal_decided_on' => null,
        'resolution_outcome' => null,
        'resolution_explanation' => null,
        'resolution_language' => null,
        'resolution_corrective_action' => null,
        'resolved_on' => null,
        'early_reason_code' => null,
        'early_explanation' => null,
        'early_language' => null,
        'referral_code' => null,
        'referral_kind' => null,
        'referral_name' => null,
        'referral_name_lang' => null,
        'referral_contact' => null,
        'referral_hours' => null,
        'referral_hours_lang' => null,
    ]);
});

it('catches a mistyped receipt before any lookup', function () {
    $typo = substr_replace($this->code->normalised(), $this->code->normalised()[0] === 'A' ? 'B' : 'A', 0, 1);

    expect($this->open->handle($typo, '492107')->outcome)->toBe(ReceiptOutcome::Mistyped);
});

it('locks after 5 wrong PINs and refuses even the right one while locked (control 4a)', function () {
    foreach (range(1, 4) as $n) {
        expect($this->open->handle($this->code->display(), '000001')->outcome)->toBe(ReceiptOutcome::Refused);
    }

    $fifth = $this->open->handle($this->code->display(), '000001');
    expect($fifth->outcome)->toBe(ReceiptOutcome::Locked)
        ->and($fifth->lockedUntil?->getTimestamp())->toBeGreaterThanOrEqual(time() + 14 * 60)
        ->and($this->open->handle($this->code->display(), '492107')->outcome)->toBe(ReceiptOutcome::Locked);
});

it('lifts the lock after it ends, and doubles the next one (control 4b)', function () {
    foreach (range(1, 5) as $n) {
        $this->open->handle($this->code->display(), '000001');
    }
    DB::update("UPDATE identity.receipts SET locked_until = now() - interval '1 second' WHERE id = ?", [$this->receipt]);

    foreach (range(1, 5) as $n) {
        $last = $this->open->handle($this->code->display(), '000001');
    }
    $minutes = ($last->lockedUntil->getTimestamp() - time()) / 60;
    expect($last->outcome)->toBe(ReceiptOutcome::Locked)
        ->and($minutes)->toBeGreaterThan(29)->toBeLessThanOrEqual(30);

    DB::update("UPDATE identity.receipts SET locked_until = now() - interval '1 second' WHERE id = ?", [$this->receipt]);
    expect($this->open->handle($this->code->display(), '492107')->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(DB::selectOne('SELECT failed_attempts, lock_level FROM identity.receipts WHERE id = ?', [$this->receipt]))
        ->failed_attempts->toBe(0)
        ->lock_level->toBe(0);
});

it('caps a lock at 24 hours', function () {
    DB::update('UPDATE identity.receipts SET lock_level = 10, failed_attempts = 4 WHERE id = ?', [$this->receipt]);
    $locked = $this->open->handle($this->code->display(), '000001');

    expect($locked->lockedUntil->getTimestamp() - time())->toBeLessThanOrEqual(86400)->toBeGreaterThan(86000);
});

it('treats an unknown receipt like a known one: same answer, same lock (control 4d, TM-3.2)', function () {
    $unknown = ReceiptCode::generate()->display();

    foreach (range(1, 4) as $n) {
        expect($this->open->handle($unknown, '492107')->outcome)->toBe(ReceiptOutcome::Refused);
    }
    expect($this->open->handle($unknown, '492107')->outcome)->toBe(ReceiptOutcome::Locked)
        ->and($this->open->handle($unknown, '492107')->outcome)->toBe(ReceiptOutcome::Locked);
});

it('counts each wrong PIN checked and each receipt that matches nothing, in 5-minute buckets, and nothing more (control 5, #717)', function () {
    $count = fn (): array => (array) DB::selectOne(
        'SELECT coalesce(sum(wrong_pins), 0)::integer AS wrong, coalesce(sum(unknown_lookups), 0)::integer AS unknown,
                bool_and(bucket = date_bin(\'5 minutes\', bucket, timestamptz \'2000-01-01 00:00:00+00\')) IS NOT FALSE AS aligned
         FROM identity.receipt_guesses',
    );

    // Three wrong, the right one, then five wrong (the fifth locks) and two refused while locked.
    foreach (range(1, 3) as $n) {
        $this->open->handle($this->code->display(), '000001');
    }
    expect($this->open->handle($this->code->display(), '492107')->outcome)->toBe(ReceiptOutcome::Opened);
    foreach (range(1, 7) as $n) {
        $this->open->handle($this->code->display(), '000001');
    }
    // Six tries of a receipt that does not exist, locked or not, and a mistyped one that never reaches the database.
    $unknown = ReceiptCode::generate()->display();
    foreach (range(1, 6) as $n) {
        $this->open->handle($unknown, '492107');
    }
    expect($this->open->handle('not-a-receipt', '492107')->outcome)->toBe(ReceiptOutcome::Mistyped);

    expect($count())->toBe(['wrong' => 8, 'unknown' => 6, 'aligned' => true])
        ->and(array_column(DB::select(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = 'identity' AND table_name = 'receipt_guesses' ORDER BY column_name",
        ), 'column_name'))->toBe(['bucket', 'unknown_lookups', 'wrong_pins']);
});

it('gives staff and the citizen site no way to read or reset a receipt (control 4c)', function (string $role, string $sql) {
    expect($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::statement($sql))))->toBeTrue();
})->with([
    ['gms_staff', 'UPDATE identity.receipts SET locked_until = NULL'],
    ['gms_staff', 'SELECT * FROM identity.receipts'],
    ['gms_staff', "SELECT * FROM citizen.receipt_lookup('x')"],
    ['gms_citizen', 'SELECT * FROM identity.receipts'],
    ['gms_citizen', 'SELECT * FROM identity.proof_secrets'],
    ['gms_citizen', 'SELECT * FROM identity.receipt_guesses'],
    ['gms_citizen', 'SELECT identity.count_receipt_guess(true)'],
    ['gms_staff', 'SELECT * FROM identity.receipt_guesses'],
    ['gms_citizen', 'UPDATE identity.receipts SET locked_until = NULL'],
    ['gms_citizen', "SELECT identity.make_proof(gen_random_uuid(), gen_random_uuid(), now() + interval '1 hour')"],
    ['gms_citizen', 'SELECT identity.rotate_proof_secret()'],
    ['gms_worker', 'SELECT * FROM identity.proof_secrets'],
]);

it('stores no plain hash of the receipt (control 2a)', function () {
    $plain = hash('sha256', $this->code->normalised());
    $row = DB::selectOne('SELECT lookup_hash, pin_hash FROM identity.receipts WHERE id = ?', [$this->receipt]);

    expect($row->lookup_hash)->not->toContain($plain)
        ->and($row->lookup_hash)->not->toContain($this->code->normalised())
        ->and($row->pin_hash)->toStartWith('$argon2id$');

    expect(fn () => DB::insert("INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES ('local:v1:'||repeat('a', 64), '\$2y\$10\$abc')"))
        ->toThrow(QueryException::class);
});

it('opens only the case a proof was made for (data-model §11 rule 9)', function () {
    $other = $this->case('GMS-2019-000702', null);
    rcIssue([$other], '777123');
    $proof = $this->open->handle($this->code->display(), '492107')->proofs[$this->case];

    $tampered = substr($proof, 0, -1).(str_ends_with($proof, '0') ? '1' : '0');
    $forOther = str_replace($this->case, $other, $proof);

    expect(rcView($other, $proof))->toBeNull()
        ->and(rcView($other, $forOther))->toBeNull()
        ->and(rcView($this->case, $tampered))->toBeNull()
        ->and(rcView($this->case, 'not a proof'))->toBeNull()
        ->and(rcView($this->case, null))->toBeNull()
        ->and(rcView($this->case, $proof))->not->toBeNull();
});

it('refuses an expired proof', function () {
    $expired = (string) DB::scalar(
        "SELECT identity.make_proof(?::uuid, ?::uuid, date_trunc('second', now()) - interval '1 second')",
        [$this->receipt, $this->case],
    );

    expect(rcView($this->case, $expired))->toBeNull();
});

it('keeps a proof valid across one secret rotation, not two (threat-model §7.4)', function () {
    $proof = $this->open->handle($this->code->display(), '492107')->proofs[$this->case];

    DB::select('SELECT identity.rotate_proof_secret()');
    expect(rcView($this->case, $proof))->not->toBeNull();

    DB::select('SELECT identity.rotate_proof_secret()');
    expect(rcView($this->case, $proof))->toBeNull()
        ->and((int) DB::scalar('SELECT count(*) FROM identity.proof_secrets'))->toBe(2);
});

it('opens every case of a receipt, and a merged case shows its primary case', function () {
    $second = $this->case('GMS-2019-000703', null);
    $primary = $this->case('GMS-2019-000704', null);
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$this->receipt, $second]);
    rcForce($primary, ['state' => 'awaiting_citizen']);
    rcForce($second, ['state' => 'closed', 'closure_reason' => 'merged', 'closed_at' => now(), 'primary_case_id' => $primary]);

    $proofs = $this->open->handle($this->code->display(), '492107')->proofs;
    $view = rcView($second, $proofs[$second]);

    expect(array_keys($proofs))->toEqualCanonicalizing([$this->case, $second])
        ->and($view->reference)->toBe('GMS-2019-000703')
        ->and($view->public_stage)->toBe('being_looked_into')
        ->and($view->public_note)->toBe('information_needed')
        ->and($view->closure_reason)->toBeNull();
});

it('computes what the citizen sees only from the state and closure reason, whatever the other attributes (domain model §1.8 rule 6)', function () {
    $primary = $this->case('GMS-2019-000705', null);
    rcForce($primary, ['state' => 'awaiting_citizen']);
    $proof = $this->open->handle($this->code->display(), '492107')->proofs[$this->case];

    // The §1.5 table: state (and closure reason) => [stage, sub-note, closure reason shown].
    $expected = [
        'registered' => ['received', null, null],
        'triage' => ['initial_review', null, null],
        'assigned' => ['being_looked_into', null, null],
        'investigation' => ['being_looked_into', null, null],
        'awaiting_citizen' => ['being_looked_into', 'information_needed', null],
        'on_hold' => ['being_looked_into', 'paused', null],
        'pending_approval' => ['being_looked_into', null, null],
        'resolved' => ['decision_made', null, null],
        'appeal' => ['appeal', null, null],
        'closed resolved' => ['closed', null, 'resolved'],
        'closed appeal_dismissed' => ['closed', null, 'appeal_dismissed'],
        'closed redirected' => ['closed', null, 'redirected'],
        'closed not_accepted' => ['closed', null, 'not_accepted'],
        'closed withdrawn' => ['closed', null, 'withdrawn'],
        'closed no_response' => ['closed', null, 'no_response'],
        // A merged case shows its primary case.
        'closed merged' => ['being_looked_into', 'information_needed', null],
    ];
    // Attributes that must not change what the citizen sees.
    $variants = [
        'plain' => [],
        'sensitive' => ['sensitivity' => 'sensitive'],
        'sea_sh' => ['sensitivity' => 'sea_sh'],
        'urgent' => ['is_urgent' => true],
        'escalated' => ['escalation_level' => 3],
        'flagged' => ['flags' => '{duplicate_suspected,retaliation_reported}'],
        'transferred' => ['transfer_count' => 2],
    ];

    $seen = [];
    foreach (array_keys($expected) as $row) {
        [$state, $reason] = array_pad(explode(' ', $row), 2, null);
        foreach ($variants as $variant => $columns) {
            rcForce($this->case, $columns + ['state' => $state, 'closure_reason' => $reason, 'closed_at' => $reason === null ? null : now(),
                'primary_case_id' => $reason === 'merged' ? $primary : null,
                'sensitivity' => 'normal', 'is_urgent' => false, 'escalation_level' => 0, 'flags' => '{}', 'transfer_count' => 0]);
            $view = rcView($this->case, $proof);
            $seen[$row][$variant] = [$view->public_stage, $view->public_note, $view->closure_reason];
        }
    }

    expect($seen)->toBe(array_map(fn (array $shown): array => array_fill_keys(array_keys($variants), $shown), $expected));
});

it('computes the same public stage in the database as in PHP', function (CaseState $state) {
    expect(DB::scalar('SELECT cases.public_stage(?)', [$state->value]))->toBe(PublicStage::of($state)->value);
})->with(CaseState::cases());

it('computes HMAC-SHA256 as PHP does', function (string $key, string $message) {
    $db = DB::scalar("SELECT encode(identity.hmac_sha256(decode(?, 'hex'), convert_to(?, 'UTF8')), 'hex')", [bin2hex($key), $message]);

    expect($db)->toBe(hash_hmac('sha256', $message, $key));
})->with([
    ['key', 'The quick brown fox jumps over the lazy dog'],
    [str_repeat("\x0b", 20), 'Hi There'],
    [str_repeat('k', 100), 'a key longer than one block'],
    [random_bytes(32), 'r|receipt|case|1700000000'],
]);

it('refuses the right PIN at the database while the receipt is locked, whatever the site claims', function () {
    DB::update("UPDATE identity.receipts SET locked_until = now() + interval '10 minutes' WHERE id = ?", [$this->receipt]);

    $rows = $this->asRole('gms_citizen', null, fn () => DB::select(
        'SELECT case_id, proof, locked_until FROM citizen.receipt_attempt(?::uuid, true)', [$this->receipt]));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->case_id)->toBeNull()
        ->and($rows[0]->proof)->toBeNull()
        ->and($rows[0]->locked_until)->not->toBeNull();
});

it('stops a proof once its receipt no longer opens the case', function () {
    $proof = $this->open->handle($this->code->display(), '492107')->proofs[$this->case];
    DB::delete('DELETE FROM identity.receipt_cases WHERE receipt_id = ?', [$this->receipt]);

    expect(rcView($this->case, $proof))->toBeNull();
});

it('tells the citizen how many wrong PINs were tried since the receipt was last opened, locks included (TM-3.3, #699)', function () {
    expect($this->open->handle($this->code->display(), '492107')->failedSinceOpen)->toBe(0);

    foreach (range(1, 5) as $n) {
        $this->open->handle($this->code->display(), '000001');
    }
    // Tried while locked: never checked, so not counted.
    expect($this->open->handle($this->code->display(), '000001')->outcome)->toBe(ReceiptOutcome::Locked);
    DB::update("UPDATE identity.receipts SET locked_until = now() - interval '1 second' WHERE id = ?", [$this->receipt]);
    foreach (range(1, 2) as $n) {
        $this->open->handle($this->code->display(), '000001');
    }

    $opened = $this->open->handle($this->code->display(), '492107');
    expect($opened->outcome)->toBe(ReceiptOutcome::Opened)
        ->and($opened->failedSinceOpen)->toBe(7)
        ->and(DB::scalar('SELECT failed_since_open FROM identity.receipts WHERE id = ?', [$this->receipt]))->toBe(0)
        ->and($this->open->handle($this->code->display(), '492107')->failedSinceOpen)->toBe(0);

    $this->open->handle($this->code->display(), '000001');
    $rows = $this->asRole('gms_citizen', null, fn () => DB::select(
        'SELECT case_id, failed_since_open FROM citizen.receipt_attempt(?::uuid, false)', [$this->receipt]));
    // asRole rolls back, so only the try through OpenReceipt is counted.
    expect($rows[0]->case_id)->toBeNull()
        ->and($rows[0]->failed_since_open)->toBeNull()
        ->and($this->open->handle($this->code->display(), '492107')->failedSinceOpen)->toBe(1);
});
