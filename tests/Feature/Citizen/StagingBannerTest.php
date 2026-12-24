<?php

/*
| ADR-0040: staging is open to anyone with the address, so every citizen
| page says it is a test site. Production and the other environments do
| not show it.
*/

afterEach(function (): void {
    app()['env'] = 'testing';
});

it('says on every citizen page of staging that it is a test site', function (string $locale): void {
    app()['env'] = 'staging';

    $this->get("/{$locale}")
        ->assertOk()
        ->assertSee('<p class="test-banner" role="note">', escape: false)
        ->assertSee(__('site.test_banner', [], $locale));
})->with(['har', 'om', 'am', 'en']);

it('shows no test banner outside staging', function (string $env): void {
    app()['env'] = $env;

    $this->get('/en')->assertOk()->assertDontSee('test-banner', escape: false);
})->with(['production', 'testing']);

it('shows no test banner on staging when GMS_TEST_BANNER is false (ADR-0041)', function (): void {
    app()['env'] = 'staging';
    config(['gms.test_banner' => false]);

    $this->get('/en')->assertOk()->assertDontSee('test-banner', escape: false);
});

it('has the banner text in English and Amharic; Afaan Oromoo and Harari fall back until translated', function (): void {
    expect(__('site.test_banner', [], 'en'))->toStartWith('Test site.')
        ->and(__('site.test_banner', [], 'am'))->not->toBe('site.test_banner')
        ->and(__('site.test_banner', [], 'om'))->toBe(__('site.test_banner', [], 'en'));
});
