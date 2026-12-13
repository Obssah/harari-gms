<?php

use App\Domain\Intake\ReceiptCode;
use App\Events\RateLimitReached;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Event;

/*
| The citizen API's own checks that need no database (issue #110): a
| mistyped receipt, and the rate limits.
*/

it('refuses a mistyped receipt before any lookup', function () {
    $receipt = ReceiptCode::generate()->display();
    $typo = substr($receipt, 0, -1).($receipt[-1] === 'Z' ? 'Y' : 'Z');

    $this->postJson('/api/v1/receipts/open?lang=en', ['receipt' => $typo, 'pin' => '492107'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.receipt.0', __('api.receipt.mistyped', [], 'en'));
});

it('stops a flood with 429, in the language asked for', function (string $uri, string $setting) {
    // The audit write needs the database (tests/Database/RateLimitAuditTest.php).
    Event::fake([RateLimitReached::class]);
    config(["gms.rate_limits.{$setting}" => 2]);

    $this->postJson($uri, [])->assertUnprocessable();
    $this->postJson($uri, [])->assertUnprocessable();

    $this->postJson("{$uri}?lang=en", [])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('message', __('api.error.too_many', [], 'en'));
    Event::assertDispatchedTimes(RateLimitReached::class, 1);
    Event::assertDispatched(RateLimitReached::class, fn (RateLimitReached $event): bool => $event->staffId === null && $event->sourceIp === null);
})->with([
    'filing' => ['/api/v1/cases', 'filing_per_minute'],
    'receipts' => ['/api/v1/receipts/open', 'receipt_per_minute'],
    'sign-in' => ['/api/v1/sign-in/phone', 'sign_in_per_minute'],
]);

it('counts per route, with nothing about the client in the key', function () {
    config(['gms.rate_limits.receipt_per_minute' => 1]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('/api/v1/receipts/open', []);

    $store = app('cache')->store()->getStore();
    $keys = $store instanceof ArrayStore ? array_keys((fn () => $this->storage)->call($store)) : [];

    expect($keys)->not->toBeEmpty()
        ->and(implode(' ', $keys))->not->toContain('198.51.100.7');

    // Filing has its own count.
    $this->postJson('/api/v1/cases', [])->assertUnprocessable();
});
