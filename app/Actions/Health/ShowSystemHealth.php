<?php

namespace App\Actions\Health;

use App\Domain\Health\SystemHealthRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use App\Support\Health\HealthChecks;
use App\Support\Health\OutboundDestinations;
use Illuminate\Support\Facades\DB;
use Spatie\Health\ResultStores\ResultStore;

/**
 * The system health page (D18; staff-console-map.md §5; Q106), for an
 * administrator in force: the latest stored result of each health check,
 * in the page's order, and every network destination the configuration
 * points to. It runs no check itself: the scheduler runs them every five
 * minutes. A check with no stored result reads `not_run`.
 */
final class ShowSystemHealth
{
    public function __construct(private readonly ResultStore $results) {}

    /**
     * @return array{checked_at: ?string, checks: list<array{name: string, status: string, summary: string}>, outbound: list<array{purpose: string, host: string, port: ?int, route: string, listed: ?bool}>}
     *
     * @throws SystemHealthRefused
     */
    public function handle(StaffUser $user): array
    {
        if (! StaffContext::run($user->id, fn (): bool => (bool) DB::scalar('SELECT access.staff_administers()'))) {
            throw new SystemHealthRefused('Only an administrator in force reads the system health page.');
        }

        $latest = $this->results->latestResults();
        $stored = [];
        foreach ($latest === null ? [] : $latest->storedCheckResults as $result) {
            $stored[$result->name] = $result;
        }

        return [
            'checked_at' => $latest?->finishedAt->format(DATE_ATOM),
            'checks' => array_map(fn (string $name): array => isset($stored[$name])
                ? ['name' => $name, 'status' => $stored[$name]->status, 'summary' => $stored[$name]->shortSummary]
                : ['name' => $name, 'status' => 'not_run', 'summary' => ''], HealthChecks::NAMES),
            'outbound' => OutboundDestinations::list(),
        ];
    }
}
