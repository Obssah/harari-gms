<?php

use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| The citizen site's error pages (screen A31; issue #894; Q262): in the
| citizen's language and the site's frame, saying what to do next, with
| the status kept and nothing of the error's internals. Synthetic only.
*/

const CEP_HIDDEN = 'cep-hidden-detail';

beforeEach(function () {
    config(['app.debug' => false]);

    Route::middleware('web')->group(function () {
        Route::get('/{lang}/cep-forbidden', fn () => abort(403, CEP_HIDDEN));
        Route::get('/en/cep-large', fn () => throw new PostTooLargeException(CEP_HIDDEN));
        Route::get('/en/cep-expired', fn () => throw new TokenMismatchException(CEP_HIDDEN));
        Route::get('/en/cep-busy', fn () => abort(429, CEP_HIDDEN, ['Retry-After' => '60']));
        Route::get('/en/cep-boom', fn () => throw new RuntimeException(CEP_HIDDEN));
        Route::get('/en/cep-down', fn () => throw new HttpException(503, CEP_HIDDEN));
        Route::get('/en/cep-teapot', fn () => abort(418, CEP_HIDDEN));
        Route::post('/en/cep-post-only', fn () => 'posted');
    });
});

it('answers an address that is not there with the page in the language of its prefix', function (string $locale) {
    $response = $this->get("/{$locale}/no-such-page-here");

    expect($response->getStatusCode())->toBe(404)
        ->and($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $response->assertSee('<html lang="'.$locale.'">', escape: false)
        ->assertSee('<main id="main" data-site="citizen"', escape: false)
        ->assertSee('data-error="404"', escape: false)
        ->assertSee(__('site.error.404.title', [], $locale))
        ->assertSee(__('site.error.code', ['status' => 404], $locale))
        ->assertSee('href="'.url("/{$locale}").'"', escape: false)
        ->assertSee('href="'.url("/{$locale}/track").'"', escape: false);
})->with(['am', 'en', 'om', 'har']);

it('uses the browser\'s language with no prefix, and the default without one', function () {
    $this->get('/no-such-page', ['Accept-Language' => 'en-GB,en;q=0.9'])->assertNotFound()->assertSee('<html lang="en">', escape: false);
    $this->get('/no-such-page', ['Accept-Language' => 'fr'])->assertNotFound()->assertSee(__('site.error.404.title', [], 'am'));
});

it('gives each status its own text and keeps the status', function (string $path, int $status, string $key) {
    $response = $this->get($path);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getContent())->toContain(e(__($key, [], 'en')))
        ->and((string) $response->getContent())->not->toContain(CEP_HIDDEN);
})->with([
    'forbidden' => ['/en/cep-forbidden', 403, 'site.error.403.text'],
    'too large' => ['/en/cep-large', 413, 'site.error.413.text'],
    'expired form' => ['/en/cep-expired', 419, 'site.error.419.text'],
    'too many' => ['/en/cep-busy', 429, 'site.busy.text'],
    'server error' => ['/en/cep-boom', 500, 'site.error.500.text'],
    'being updated' => ['/en/cep-down', 503, 'site.error.503.text'],
    'any other' => ['/en/cep-teapot', 418, 'site.error.other.text'],
    'a method the page does not take' => ['/en/cep-post-only', 405, 'site.error.404.text'],
]);

it('keeps the headers the error came with', function () {
    expect($this->get('/en/cep-busy')->headers->get('Retry-After'))->toBe('60')
        ->and($this->get('/en/no-such-page')->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('leaves the API its JSON, and a server error its debug page while debug is on', function () {
    $this->getJson('/api/v1/no-such-endpoint')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/en/no-such-page', ['Accept' => 'application/json'])->assertNotFound()->assertJsonStructure(['message']);

    config(['app.debug' => true]);
    expect((string) $this->get('/en/cep-boom')->getContent())->toContain(CEP_HIDDEN)
        // A 404 is no developer's concern: the citizen page stays.
        ->and((string) $this->get('/en/no-such-page')->getContent())->toContain('data-error="404"');
});
