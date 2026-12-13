<?php

namespace App\Actions\Intake;

use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\ReceiptResult;
use App\Ports\KeyManager;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * A citizen opens their cases with the receipt and PIN (screen A16;
 * ADR-0017; threat-model.md §6.1 controls 2–4 and TM-3.2).
 *
 * - The receipt is checked on its check character first; a typo never
 *   reaches the database.
 * - It is looked up by its HMAC under receipt-pepper, which only the key
 *   manager holds.
 * - The PIN is checked here with Argon2id. The database keeps the lockout
 *   and, on success, returns a 15-minute proof per case.
 * - On success, it also says how many wrong PINs were tried since the
 *   receipt was last opened, so the citizen notices someone else trying
 *   (TM-3.3).
 * - An unknown receipt behaves like a known one: the same Argon2id work
 *   against a dummy hash, the same answer, and the same lockout, counted in
 *   the cache by lookup hash.
 */
final class OpenReceipt
{
    public const FAILURES_BEFORE_LOCK = 5;

    public const FIRST_LOCK_SECONDS = 900;

    public const LONGEST_LOCK_SECONDS = 86400;

    private static ?string $dummyHash = null;

    public function __construct(
        private readonly KeyManager $keys,
        private readonly Repository $cache,
    ) {}

    public function handle(string $receipt, #[\SensitiveParameter] string $pin): ReceiptResult
    {
        $code = ReceiptCode::fromInput($receipt);
        if ($code === null) {
            return new ReceiptResult(ReceiptOutcome::Mistyped);
        }

        $lookup = $this->keys->hmac('receipt-pepper', $code->normalised());
        $row = DB::selectOne('SELECT receipt_id, pin_hash, locked_until FROM citizen.receipt_lookup(?)', [$lookup]);

        if ($row === null) {
            return $this->unknown($lookup, $pin);
        }

        if ($row->locked_until !== null) {
            return new ReceiptResult(ReceiptOutcome::Locked, lockedUntil: new DateTimeImmutable($row->locked_until));
        }

        $ok = ReceiptPin::verify($pin, $row->pin_hash);
        $rows = DB::select(
            'SELECT case_id, proof, expires_at, locked_until, failed_since_open FROM citizen.receipt_attempt(?::uuid, ?)',
            [$row->receipt_id, $ok],
        );

        $proofs = [];
        $expiresAt = null;
        $lockedUntil = null;
        $failedSinceOpen = 0;
        foreach ($rows as $r) {
            if ($r->case_id !== null) {
                $proofs[(string) $r->case_id] = (string) $r->proof;
                $expiresAt = new DateTimeImmutable($r->expires_at);
                $failedSinceOpen = (int) $r->failed_since_open;
            }
            if ($r->locked_until !== null) {
                $lockedUntil = new DateTimeImmutable($r->locked_until);
            }
        }

        return match (true) {
            $proofs !== [] => new ReceiptResult(ReceiptOutcome::Opened, $proofs, $expiresAt, failedSinceOpen: $failedSinceOpen),
            $lockedUntil !== null => new ReceiptResult(ReceiptOutcome::Locked, lockedUntil: $lockedUntil),
            default => new ReceiptResult(ReceiptOutcome::Refused),
        };
    }

    private function unknown(string $lookup, #[\SensitiveParameter] string $pin): ReceiptResult
    {
        $key = 'receipt-unknown:'.hash('sha256', $lookup);
        $now = time();

        /** @var array{failed: int, level: int, locked_until: int} $state */
        $state = $this->cache->get($key, ['failed' => 0, 'level' => 0, 'locked_until' => 0]);

        if ($state['locked_until'] > $now) {
            return new ReceiptResult(ReceiptOutcome::Locked, lockedUntil: new DateTimeImmutable('@'.$state['locked_until']));
        }

        ReceiptPin::verify($pin, self::dummyHash());

        $state['failed']++;
        if ($state['failed'] >= self::FAILURES_BEFORE_LOCK) {
            $state = [
                'failed' => 0,
                'level' => $state['level'] + 1,
                'locked_until' => $now + min(self::FIRST_LOCK_SECONDS * 2 ** $state['level'], self::LONGEST_LOCK_SECONDS),
            ];
        }
        $this->cache->put($key, $state, 2 * self::LONGEST_LOCK_SECONDS);

        return $state['locked_until'] > $now
            ? new ReceiptResult(ReceiptOutcome::Locked, lockedUntil: new DateTimeImmutable('@'.$state['locked_until']))
            : new ReceiptResult(ReceiptOutcome::Refused);
    }

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= ReceiptPin::hash(bin2hex(random_bytes(16)));
    }
}
