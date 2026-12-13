<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/*
| A citizen-site rate limit that refuses a request leaves abuse.rate_limited
| in the audit chain (ASVS V16.3.3; Q233; issue #824): the first refusal of
| each limiter in a minute, with the limiter and the route, and nothing
| about the client. Answered as the citizen database role.
*/

/**
 * The abuse.rate_limited events, oldest first, read as the owner.
 *
 * @return list<array{kind: string, ref: ?string, ip: ?string, data: array<string, mixed>}>
 */
function rlaEvents(): array
{
    DB::statement('SET LOCAL ROLE NONE');
    $rows = DB::select("SELECT actor_kind, actor_ref, host(source_ip) AS ip, data::text AS data FROM audit.events WHERE action = 'abuse.rate_limited' ORDER BY id");
    DB::statement('SET LOCAL ROLE gms_citizen');

    return array_map(fn (object $row): array => [
        'kind' => $row->actor_kind,
        'ref' => $row->actor_ref,
        'ip' => $row->ip,
        'data' => json_decode($row->data, true, flags: JSON_THROW_ON_ERROR),
    ], $rows);
}

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('citizen-receipt');
    RateLimiter::clear('citizen-filing');
    config(['gms.rate_limits.receipt_per_minute' => 1, 'gms.rate_limits.filing_per_minute' => 1]);
});

it('writes the first refusal of a limiter in a minute, with the limiter and the route only', function () {
    $events = $this->asRole('gms_citizen', null, function (): array {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23', 'HTTP_USER_AGENT' => 'Synthetic Browser 1.0']);
        $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();
        $this->postJson('/api/v1/receipts/open', [])->assertStatus(429);

        return rlaEvents();
    });

    expect($events)->toHaveCount(1)
        ->and($events[0]['kind'])->toBe('citizen')
        ->and($events[0]['ref'])->toBeNull()
        ->and($events[0]['ip'])->toBeNull()
        ->and($events[0]['data'])->toEqual(['limiter' => 'citizen-receipt', 'route' => 'api.v1.receipts.open'])
        ->and(json_encode($events, JSON_THROW_ON_ERROR))->not->toContain('198.51.100.23')->not->toContain('Synthetic Browser');
});

it('writes nothing more for the rest of the flood in that minute, and again in the next', function () {
    $counts = $this->asRole('gms_citizen', null, function (): array {
        $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();
        foreach (range(1, 5) as $ignored) {
            $this->postJson('/api/v1/receipts/open', [])->assertStatus(429);
        }
        $flood = count(rlaEvents());

        // The window has passed: the limiter's own count and the audit mark are gone.
        Cache::flush();
        $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();
        $this->postJson('/api/v1/receipts/open', [])->assertStatus(429);

        return [$flood, count(rlaEvents())];
    });

    expect($counts)->toBe([1, 2]);
});

it('writes each limiter on its own', function () {
    $limiters = $this->asRole('gms_citizen', null, function (): array {
        $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();
        $this->postJson('/api/v1/receipts/open', [])->assertStatus(429);
        $this->postJson('/api/v1/cases', [])->assertUnprocessable();
        $this->postJson('/api/v1/cases', [])->assertStatus(429);
        $this->postJson('/api/v1/cases', [])->assertStatus(429);

        return array_map(fn (array $event): string => $event['data']['limiter'], rlaEvents());
    });

    expect($limiters)->toBe(['citizen-receipt', 'citizen-filing']);
});

it('writes nothing while the limits are not reached', function () {
    config(['gms.rate_limits.receipt_per_minute' => 5]);

    $events = $this->asRole('gms_citizen', null, function (): array {
        foreach (range(1, 5) as $ignored) {
            $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();
        }

        return rlaEvents();
    });

    expect($events)->toBe([]);
});
