<?php

namespace App\Actions\Audit;

use App\Domain\Audit\BreachNotFound;
use App\Domain\Audit\BreachRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The breach register on screen C21 (issue #305; DPIA §9; LEG-08 to
 * LEG-10; Q113). The DPO records a personal-data breach, then the notice
 * to the Ethiopian Communications Authority (due within 72 hours of
 * becoming aware of it), the notice to the data subjects or the exemption
 * relied on instead (⚠ LQ-07), and closes it. Auditors and the DPO read
 * the register.
 */
final class BreachRegister
{
    public const DATA_CLASSES = ['case_data', 'identity_contact', 'vault', 'vault_contact', 'evidence', 'backups'];

    public const REGULATOR_HOURS = 72;

    /**
     * Every entry, open ones first, then the most recent: with when the
     * regulator notice is due and whether it is (or was) late.
     *
     * @return list<array{id: string, aware_at: string, summary: string, data_classes: list<string>, records_affected: ?int, unintelligible: bool, recorded_by_name: string, recorded_at: string, regulator_due_at: string, regulator_late: bool, regulator_notified_at: ?string, regulator_reference: ?string, subjects_notified_at: ?string, subjects_exemption: ?string, closed_at: ?string}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, aware_at: string, summary: string, data_classes: string, records_affected: ?int, unintelligible: bool, recorded_by_name: string, recorded_at: string, regulator_due_at: string, regulator_late: bool, regulator_notified_at: ?string, regulator_reference: ?string, subjects_notified_at: ?string, subjects_exemption: ?string, closed_at: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT b.id, b.aware_at, b.summary, array_to_json(b.data_classes)::text AS data_classes, b.records_affected,
                    b.unintelligible, s.name AS recorded_by_name, b.recorded_at,
                    b.aware_at + make_interval(hours => ?) AS regulator_due_at,
                    coalesce(b.regulator_notified_at, clock_timestamp()) > b.aware_at + make_interval(hours => ?) AS regulator_late,
                    b.regulator_notified_at, b.regulator_reference, b.subjects_notified_at, b.subjects_exemption, b.closed_at
               FROM audit.breaches b
               JOIN access.staff_users s ON s.id = b.recorded_by
              ORDER BY b.closed_at IS NOT NULL, b.aware_at DESC, b.id DESC',
            [self::REGULATOR_HOURS, self::REGULATOR_HOURS],
        ));

        return array_map(function (object $r): array {
            /** @var list<string> $classes */
            $classes = json_decode($r->data_classes, true, flags: JSON_THROW_ON_ERROR);

            return [
                'id' => $r->id, 'aware_at' => $r->aware_at, 'summary' => $r->summary, 'data_classes' => $classes,
                'records_affected' => $r->records_affected, 'unintelligible' => $r->unintelligible,
                'recorded_by_name' => $r->recorded_by_name, 'recorded_at' => $r->recorded_at,
                'regulator_due_at' => $r->regulator_due_at, 'regulator_late' => $r->regulator_late,
                'regulator_notified_at' => $r->regulator_notified_at, 'regulator_reference' => $r->regulator_reference,
                'subjects_notified_at' => $r->subjects_notified_at, 'subjects_exemption' => $r->subjects_exemption,
                'closed_at' => $r->closed_at,
            ];
        }, $rows);
    }

    /**
     * Records a breach the controller became aware of at $awareAt. Returns its id.
     *
     * @param  list<string>  $dataClasses  some of DATA_CLASSES
     *
     * @throws BreachRefused|InvalidArgumentException
     */
    public function record(
        StaffUser $dpo, DateTimeInterface $awareAt, string $summary, array $dataClasses, ?int $recordsAffected,
        bool $unintelligible, ?string $sourceIp = null,
    ): string {
        if ($dataClasses === [] || array_diff($dataClasses, self::DATA_CLASSES) !== []) {
            throw new InvalidArgumentException('Name one or more of the known kinds of data.');
        }

        return (string) $this->call($dpo, fn (): mixed => DB::scalar(
            'SELECT audit.record_breach(?::timestamptz, ?, ?::text[], ?, ?, ?::inet)',
            [$awareAt->format(DATE_ATOM), $summary, '{'.implode(',', $dataClasses).'}', $recordsAffected, $unintelligible, $sourceIp],
        ));
    }

    /**
     * Records when the ECA was told, with its reference.
     *
     * @throws BreachRefused|BreachNotFound|InvalidArgumentException
     */
    public function regulatorNotified(StaffUser $dpo, string $breachId, DateTimeInterface $at, string $reference, ?string $sourceIp = null): void
    {
        $this->notice($dpo, $breachId, 'regulator', $at, $reference, $sourceIp);
    }

    /**
     * Records when the data subjects were told.
     *
     * @throws BreachRefused|BreachNotFound|InvalidArgumentException
     */
    public function subjectsNotified(StaffUser $dpo, string $breachId, DateTimeInterface $at, ?string $sourceIp = null): void
    {
        $this->notice($dpo, $breachId, 'subjects', $at, null, $sourceIp);
    }

    /**
     * Records the exemption relied on instead of telling the data subjects (⚠ LQ-07).
     *
     * @throws BreachRefused|BreachNotFound|InvalidArgumentException
     */
    public function subjectsExempt(StaffUser $dpo, string $breachId, string $exemption, ?string $sourceIp = null): void
    {
        $this->notice($dpo, $breachId, 'subjects_exempt', null, $exemption, $sourceIp);
    }

    /**
     * Closes a breach once the ECA and the data subjects are dealt with.
     *
     * @throws BreachRefused|BreachNotFound
     */
    public function close(StaffUser $dpo, string $breachId, ?string $sourceIp = null): void
    {
        $this->call($dpo, fn (): mixed => DB::select('SELECT audit.close_breach(?::uuid, ?::inet)', [$breachId, $sourceIp]));
    }

    private function notice(StaffUser $dpo, string $breachId, string $to, ?DateTimeInterface $at, ?string $detail, ?string $sourceIp): void
    {
        $this->call($dpo, fn (): mixed => DB::select(
            'SELECT audit.record_breach_notice(?::uuid, ?, ?::timestamptz, ?, ?::inet)',
            [$breachId, $to, $at?->format(DATE_ATOM), $detail, $sourceIp],
        ));
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function call(StaffUser $dpo, Closure $callback): mixed
    {
        try {
            return StaffContext::run($dpo->id, $callback);
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            throw match ($e->getCode()) {
                '42501' => new BreachRefused('Only the DPO keeps the breach register.', previous: $e),
                '55000' => new BreachRefused(match (true) {
                    str_contains($message, 'come first') => 'The regulator and the data subjects must be dealt with before the breach is closed.',
                    str_contains($message, 'regulator notice is already') => 'The regulator notice is already recorded.',
                    str_contains($message, 'already dealt with') => 'The data subjects are already dealt with.',
                    default => 'This breach is closed.',
                }, previous: $e),
                'P0002', '22P02' => new BreachNotFound('No breach has that id.', previous: $e),
                '22023' => new InvalidArgumentException('A breach or notice cannot be dated in the future.', previous: $e),
                '23514', '23502' => new InvalidArgumentException(
                    'The entry is incomplete or inconsistent: a summary or exemption of 10 to 2000 characters, a reference of 1 to 200, '
                    .'no notice before the breach was known, and case data is never unintelligible.', previous: $e),
                default => $e,
            };
        }
    }
}
