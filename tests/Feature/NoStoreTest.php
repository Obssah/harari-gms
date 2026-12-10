<?php

use App\Http\Middleware\NoStore;
use Illuminate\Support\Facades\Route;

it('tells every cache not to keep the page', function () {
    Route::middleware(NoStore::class)->get('/test-receipt', fn () => 'synthetic receipt page');

    $this->get('/test-receipt')
        ->assertOk()
        ->assertHeader('Pragma', 'no-cache');

    expect($this->get('/test-receipt')->headers->get('Cache-Control'))
        ->toContain('no-store', 'private', 'max-age=0');
});

it('keeps every staff page out of caches, but not the citizen home page', function () {
    $this->bootAsSite('staff');
    expect($this->get('/login')->assertOk()->headers->get('Cache-Control'))->toContain('no-store');

    $this->bootAsSite('citizen');
    expect($this->get('/am')->assertOk()->headers->get('Cache-Control'))->not->toContain('no-store');
});
