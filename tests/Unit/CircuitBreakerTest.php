<?php

use App\Support\Resilience\CircuitBreaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/*
| The circuit breaker for services outside the GMS (ASVS V16.5.2; issue
| #840; Q236), on the array cache with the clock moved by hand.
*/

function cbkBreaker(string $name = 'sample', int $failures = 3, int $seconds = 60): CircuitBreaker
{
    return new CircuitBreaker($name, $failures, $seconds);
}

/** Fails the breaker $times times. */
function cbkFail(CircuitBreaker $breaker, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        $breaker->failed();
    }
}

beforeEach(function () {
    Cache::flush();
});

it('lets every call through until the failures in a row reach the limit', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 2);
    expect($breaker->allows())->toBeTrue();

    $breaker->failed();
    expect($breaker->allows())->toBeFalse()
        ->and(cbkBreaker()->allows())->toBeFalse();
});

it('counts failures in a row only: a success between them starts the count again', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 2);
    $breaker->succeeded();
    cbkFail($breaker, 2);

    expect($breaker->allows())->toBeTrue();
});

it('stays open for its seconds, then lets one call, and only one, try again', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 3);

    $this->travel(59)->seconds();
    expect($breaker->allows())->toBeFalse();

    $this->travel(1)->seconds();
    expect($breaker->allows())->toBeTrue()
        ->and($breaker->allows())->toBeFalse()
        ->and(cbkBreaker()->allows())->toBeFalse();
});

it('closes when the try succeeds', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 3);
    $this->travel(60)->seconds();
    expect($breaker->allows())->toBeTrue();

    $breaker->succeeded();
    expect($breaker->allows())->toBeTrue()
        ->and($breaker->allows())->toBeTrue();

    cbkFail($breaker, 2);
    expect($breaker->allows())->toBeTrue();
});

it('opens again for its full seconds when the try fails', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 3);
    $this->travel(60)->seconds();
    expect($breaker->allows())->toBeTrue();

    $breaker->failed();
    $this->travel(59)->seconds();
    expect($breaker->allows())->toBeFalse();

    $this->travel(1)->seconds();
    expect($breaker->allows())->toBeTrue();
});

it('keeps each service apart', function () {
    cbkFail(cbkBreaker('fayda'), 3);

    expect(cbkBreaker('fayda')->allows())->toBeFalse()
        ->and(cbkBreaker('other')->allows())->toBeTrue();
});

it('logs when it opens and when it closes, and not on every call', function () {
    Log::spy();
    $breaker = cbkBreaker('fayda');
    cbkFail($breaker, 2);
    $breaker->succeeded();
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');

    cbkFail($breaker, 3);
    $breaker->succeeded();

    Log::shouldHaveReceived('warning')->once()->with('circuit.opened', ['breaker' => 'fayda', 'failures' => 3, 'seconds' => 60]);
    Log::shouldHaveReceived('info')->once()->with('circuit.closed', ['breaker' => 'fayda']);
});

it('starts closed when the cache has lost its state', function () {
    $breaker = cbkBreaker();
    cbkFail($breaker, 3);
    Cache::flush();

    expect($breaker->allows())->toBeTrue();
});
