<?php

/*
| GET /api/v1/i18n/{locale} (operation getAppStrings; issue #108), with the
| repository's own lang files.
*/

it('serves the strings of the language in the path', function () {
    $response = $this->getJson('/api/v1/i18n/am?lang=en', ['Accept-Language' => 'om'])
        ->assertOk()
        ->assertHeader('Content-Language', 'am')
        ->assertJsonPath('meta.locale', 'am');

    expect($response->json('strings')['common.month.ec.1'])->toBe('መስከረም')
        ->and($response->json('strings')['api.error.language'])->toBe(__('api.error.language', ['languages' => '{{languages}}'], 'am'))
        ->and($response->getContent())->toContain('መስከረም')
        ->and(array_keys($response->json('strings')))->each->toMatch('/^(app|common|push|api)\./');
});

it('falls back for Harari strings not yet translated', function () {
    $strings = $this->getJson('/api/v1/i18n/har')->assertOk()->json('strings');

    expect($strings['common.month.ec.1'])->toBe('መስከረም');
});

it('sends an ETag, and 304 when the app already has the strings', function () {
    $etag = $this->getJson('/api/v1/i18n/om')->assertOk()->headers->get('ETag');

    expect($etag)->toBe('"'.$this->getJson('/api/v1/i18n/om')->json('meta.hash').'"');

    $this->get('/api/v1/i18n/om', ['If-None-Match' => $etag])
        ->assertStatus(304)
        ->assertContent('');

    $this->getJson('/api/v1/i18n/om', ['If-None-Match' => '"stale"'])->assertOk();
});

it('answers 404 for a language the GMS does not have', function () {
    $this->getJson('/api/v1/i18n/so')->assertNotFound()->assertJsonStructure(['message']);
});

it('keeps no session and sets no cookie', function () {
    $response = $this->getJson('/api/v1/i18n/en')->assertOk();

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Set-Cookie'))->toBeNull();
});
