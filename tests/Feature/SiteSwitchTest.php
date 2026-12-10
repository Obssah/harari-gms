<?php

use Illuminate\Support\Facades\Route;

/*
| One codebase, two sites (ADR-0020; architecture.md §4.1, rule 7).
| Each deployment registers only its own routes; a missing or unknown
| GMS_SITE fails closed.
*/

it('serves the citizen site only on a citizen deployment', function () {
    $this->bootAsSite('citizen');

    $this->get('/')->assertOk()->assertSee('data-site="citizen"', false);
    expect(Route::has('citizen.home'))->toBeTrue()
        ->and(Route::has('staff.home'))->toBeFalse();
});

it('serves the staff site only on a staff deployment', function () {
    $this->bootAsSite('staff');

    $this->get('/')->assertOk()->assertSee('data-site="staff"', false);
    expect(Route::has('staff.home'))->toBeTrue()
        ->and(Route::has('citizen.home'))->toBeFalse();
});

it('serves no pages on worker, sender and scheduler deployments', function (string $site) {
    $this->bootAsSite($site);

    $this->get('/')->assertNotFound();
    expect(Route::has('citizen.home'))->toBeFalse()
        ->and(Route::has('staff.home'))->toBeFalse();
})->with(['worker', 'sender', 'scheduler']);

it('answers the health check on every deployment', function (string $site) {
    $this->bootAsSite($site);

    $this->get('/up')->assertOk();
})->with(['citizen', 'staff', 'worker', 'sender', 'scheduler']);

it('fails closed without GMS_SITE', function () {
    expect(fn () => $this->bootAsSite(null))
        ->toThrow(RuntimeException::class, 'GMS_SITE must be one of');
});

it('fails closed on an unknown GMS_SITE', function () {
    expect(fn () => $this->bootAsSite('admin'))
        ->toThrow(RuntimeException::class, 'GMS_SITE must be one of');
});
