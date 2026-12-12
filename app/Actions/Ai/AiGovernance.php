<?php

namespace App\Actions\Ai;

use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Screen D15 (issue #301; ADR-0012 rule 7; DPIA R12; Q111): for an
 * administrator or the DPO, the suggestions made in a period per
 * capability and language and what became of them. The acceptance rate is
 * accepted over decided (accepted or rejected); it is null while nothing
 * was decided. No case appears here.
 */
final class AiGovernance
{
    /**
     * @return list<array{capability: string, locale: string, suggestions: int, accepted: int, rejected: int, ignored: int, open: int, acceptance_rate: ?float}>
     *
     * @throws TransitionRefused|InvalidArgumentException
     */
    public function rates(StaffUser $user, DateTimeInterface $from, DateTimeInterface $to): array
    {
        try {
            /** @var list<object{capability: string, locale: string, suggestions: int, accepted: int, rejected: int, ignored: int, open: int}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT * FROM ai.acceptance_rates(?::timestamptz, ?::timestamptz)',
                [$from->format(DATE_ATOM), $to->format(DATE_ATOM)],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new TransitionRefused('Only an administrator or the DPO sees the AI acceptance rates.', previous: $e),
                '22023' => new InvalidArgumentException('The period is a start before an end, at most a year apart.', previous: $e),
                default => $e,
            };
        }

        return array_map(fn (object $r): array => [
            'capability' => $r->capability,
            'locale' => $r->locale,
            'suggestions' => $r->suggestions,
            'accepted' => $r->accepted,
            'rejected' => $r->rejected,
            'ignored' => $r->ignored,
            'open' => $r->open,
            'acceptance_rate' => $r->accepted + $r->rejected === 0 ? null : round($r->accepted / ($r->accepted + $r->rejected), 4),
        ], $rows);
    }
}
