<?php

/*
 * Redirects stay on the site (ASVS V3.7; issue #757; Q211). The app's own
 * redirects build a path, never a host; the host comes from the request,
 * so only the site's own host is accepted outside local and tests: any
 * other gets a 400 (Symfony's untrusted-host refusal).
 */

use Illuminate\Http\Request;

afterEach(function () {
    // Request::setTrustedHosts is process-wide; leave none behind.
    Request::setTrustedHosts([]);
});

function rdtAsProduction(): void
{
    // TrustHosts runs only outside local and unit tests.
    app()['env'] = 'production';
    config(['app.url' => 'https://gms.example', 'app.debug' => false]);
}

it('answers a request for another host with 400, and no redirect to it', function () {
    rdtAsProduction();

    $response = $this->withHeader('Accept-Language', '')->get('https://evil.example/');

    $response->assertBadRequest();
    expect($response->headers->get('Location'))->toBeNull()
        ->and((string) $response->getContent())->not->toContain('evil.example');
});

it('serves the site\'s own host, and no subdomain of it', function () {
    rdtAsProduction();

    $this->withHeader('Accept-Language', '')->get('https://gms.example/')->assertRedirect('https://gms.example/am');
    $this->withHeader('Accept-Language', '')->get('https://staff.gms.example/')->assertBadRequest();
});

it('keeps an outside address in the query as a query, and stays on the site', function () {
    $response = $this->withHeader('Accept-Language', '')->get('/?next=https%3A%2F%2Fevil.example%2F');

    $response->assertRedirect('/am?next=https%3A%2F%2Fevil.example%2F');
    expect(parse_url((string) $response->headers->get('Location'), PHP_URL_HOST))->toBe('localhost');
});

it('answers a letter code that tries to carry a path or host with 404', function (string $path) {
    $this->get($path)->assertNotFound();
})->with([
    ['/letters/%2F%2Fevil.example'],
    ['/letters/..%2F..%2Fevil.example'],
    ['/letters/abc%40evil.example'],
]);

it('sends a letter code to the check page on the same site', function () {
    $response = $this->withHeader('Accept-Language', 'en')->get('/letters/ABC123');

    $response->assertRedirect('/en/letters/ABC123');
    expect(parse_url((string) $response->headers->get('Location'), PHP_URL_HOST))->toBe('localhost');
});
