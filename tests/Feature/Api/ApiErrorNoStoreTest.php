<?php

use App\Events\RateLimitReached;
use Illuminate\Support\Facades\Event;

/*
| Issue #830 (ASVS V14.3): an answer the citizen API builds from an
| exception is never kept, like the API's own answers (NoStore::json).
*/

it('answers a refused body with no-store', function () {
    $this->postJson('/api/v1/receipts/open', ['receipt' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('receipt')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Pragma', 'no-cache');
});

it('answers a flood with no-store', function () {
    Event::fake([RateLimitReached::class]);
    config(['gms.rate_limits.receipt_per_minute' => 1]);

    $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();

    $this->postJson('/api/v1/receipts/open', [])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Pragma', 'no-cache');
});

it('answers an unknown path and a wrong method with no-store', function (string $method, string $uri, int $status) {
    $this->json($method, $uri)
        ->assertStatus($status)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Pragma', 'no-cache');
})->with([
    'unknown path' => ['GET', '/api/v1/nothing-here', 404],
    'wrong method' => ['GET', '/api/v1/receipts/open', 405],
]);

it('leaves error pages outside the API as they were', function () {
    $response = $this->get('/nothing-here-830')->assertNotFound();

    expect($response->headers->get('Pragma'))->not->toBe('no-cache');
});
