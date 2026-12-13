<?php

use App\Actions\Intake\OpenReceipt;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use App\Ports\KeyManager;
use Illuminate\Hashing\Argon2IdHasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
| Threat-model.md §6.1, test 3b (issue #639): a wrong PIN takes the same
| time as a right one, and an unknown receipt the same as a known one, so
| the time of an answer tells a guesser nothing (control 3, TM-3.2).
|
| The time of an attempt is the Argon2id check. So the first test counts
| the checks: one for a right PIN, one for a wrong PIN, one for an unknown
| receipt, each against a hash with the same Argon2id parameters; and
| none at all while a receipt, known or unknown, is locked. The second
| measures the check itself, right against wrong, at a cost near the
| production one. Synthetic data only.
*/

/** The Argon2id checks made since the last call, as the parameters of the hash each checked against. */
final class RtmCountingHasher extends Argon2IdHasher
{
    /** @var list<array<string, mixed>> */
    public static array $checks = [];

    public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        self::$checks[] = password_get_info((string) $hashedValue);

        return parent::check($value, $hashedValue, $options);
    }
}

/** A receipt with the PIN, for one new case. */
function rtmIssue(string $pin): ReceiptCode
{
    $case = test()->case('GMS-2019-639'.random_int(100, 999), null);
    $code = ReceiptCode::generate();
    $id = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash($pin)],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$id, $case]);

    return $code;
}

/**
 * Open the receipt; returns the outcome and the checks it made.
 *
 * @return array{ReceiptOutcome, list<array<string, mixed>>}
 */
function rtmOpen(ReceiptCode $code, string $pin): array
{
    RtmCountingHasher::$checks = [];
    $outcome = app(OpenReceipt::class)->handle($code->display(), $pin)->outcome;

    return [$outcome, RtmCountingHasher::$checks];
}

beforeEach(function () {
    Cache::flush();
    app('hash')->forgetDrivers();
    app('hash')->extend('argon2id', fn () => new RtmCountingHasher(config('hashing.argon')));
});

afterEach(function () {
    app('hash')->forgetDrivers();
});

it('makes one Argon2id check with the same parameters for a right PIN, a wrong PIN and an unknown receipt', function () {
    $known = rtmIssue('492107');
    $stored = password_get_info(ReceiptPin::hash('492107'));

    [$right, $rightChecks] = rtmOpen($known, '492107');
    [$wrong, $wrongChecks] = rtmOpen($known, '861530');
    [$unknown, $unknownChecks] = rtmOpen(ReceiptCode::generate(), '492107');

    expect([$right, $wrong, $unknown])->toBe([ReceiptOutcome::Opened, ReceiptOutcome::Refused, ReceiptOutcome::Refused])
        ->and($stored['algoName'])->toBe('argon2id')
        ->and($rightChecks)->toBe([$stored])
        ->and($wrongChecks)->toBe([$stored])
        ->and($unknownChecks)->toBe([$stored]);
});

it('makes no check while a receipt is locked, whether it is known or not', function () {
    $known = rtmIssue('492107');
    $unknown = ReceiptCode::generate();

    foreach ([$known, $unknown] as $code) {
        for ($i = 1; $i < OpenReceipt::FAILURES_BEFORE_LOCK; $i++) {
            expect(rtmOpen($code, '861530'))->toBe([ReceiptOutcome::Refused, [password_get_info(ReceiptPin::hash('x'))]]);
        }
        [$fifth, $fifthChecks] = rtmOpen($code, '861530');
        [$sixth, $sixthChecks] = rtmOpen($code, '492107');

        expect([$fifth, count($fifthChecks)])->toBe([ReceiptOutcome::Locked, 1])
            ->and([$sixth, $sixthChecks])->toBe([ReceiptOutcome::Locked, []]);
    }
});

it('takes the same time to check a right and a wrong PIN, within 10%', function () {
    // Near the production cost (config/hashing.php), so the check, not
    // the clock's noise, is what is measured.
    $hasher = new Argon2IdHasher(['memory' => 19456, 'time' => 2, 'threads' => 1, 'verify' => true]);
    $hash = $hasher->make('492107');

    $times = ['right' => [], 'wrong' => []];
    for ($round = 0; $round < 11; $round++) {
        foreach (['right' => '492107', 'wrong' => '861530'] as $kind => $pin) {
            $start = hrtime(true);
            $ok = $hasher->check($pin, $hash);
            $times[$kind][] = hrtime(true) - $start;
            expect($ok)->toBe($kind === 'right');
        }
    }

    $median = function (array $values): float {
        sort($values);

        return (float) $values[intdiv(count($values), 2)];
    };
    $right = $median($times['right']);
    $wrong = $median($times['wrong']);

    expect(max($right, $wrong) / min($right, $wrong))->toBeLessThan(1.10);
});
