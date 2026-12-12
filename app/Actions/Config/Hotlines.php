<?php

namespace App\Actions\Config;

use App\Domain\Config\HotlineChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The hotline and emergency numbers the citizen sites show (screens A01,
 * A02b, B04; issue #402; Q09, Q160). Any staff member reads them; an
 * administrator sets a number, whether the client has confirmed it and
 * whether it is shown, with a reason and a fresh step-up.
 */
final class Hotlines
{
    public const STEP_UP = 'config.hotline';

    public const KINDS = ['police', 'ambulance', 'fire', 'gms'];

    /**
     * @return list<array{kind: string, number: string, emergency: bool, confirmed: bool, shown: bool, changed_by_name: ?string, changed_at: ?string}>
     */
    public function list(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{kind: string, number: string, emergency: bool, confirmed: bool, shown: bool, changed_by_name: ?string, changed_at: ?string}> $rows */
            $rows = DB::select(
                "SELECT h.kind, h.number, h.emergency, h.confirmed, h.shown, s.name AS changed_by_name, h.changed_at
                 FROM config.hotlines h LEFT JOIN access.staff_users s ON s.id = h.changed_by
                 ORDER BY array_position(ARRAY['police', 'ambulance', 'fire', 'gms'], h.kind)",
            );

            return array_map(fn (object $r): array => [
                'kind' => $r->kind, 'number' => $r->number, 'emergency' => (bool) $r->emergency, 'confirmed' => (bool) $r->confirmed,
                'shown' => (bool) $r->shown, 'changed_by_name' => $r->changed_by_name, 'changed_at' => $r->changed_at,
            ], $rows);
        });
    }

    /**
     * Sets a kind's number (spaces and hyphens are dropped), adding the
     * kind if it has no row yet.
     *
     * @return bool false when nothing changed
     *
     * @throws HotlineChangeRefused|StepUpRequired|InvalidArgumentException
     */
    public function set(StaffUser $administrator, string $kind, string $number, bool $confirmed, bool $shown, string $reason, ?string $sourceIp = null): bool
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('A hotline is police, ambulance, fire or gms.');
        }

        try {
            return StaffContext::run($administrator->id, fn (): bool => (bool) DB::scalar(
                'SELECT config.set_hotline(?, ?, ?, ?, ?, ?::inet)',
                [$kind, $number, $confirmed, $shown, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw $this->error($e);
        }
    }

    private function error(QueryException $e): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired(self::STEP_UP, null)
                : new HotlineChangeRefused('Only an administrator sets a hotline number.', previous: $e),
            '22023', '23514', '23502' => new InvalidArgumentException(
                'A number has 3 to 10 digits, and a change needs a reason of 10 to 2000 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
