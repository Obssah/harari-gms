<?php

use Illuminate\Testing\TestResponse;

/*
| Neither site shares its answers with another origin (ASVS V3.4.2; issue
| #775; Q219). The design says no CORS on either host: the citizen front
| end calls the API from its own origin and the mobile app is not a
| browser. Laravel's default allowed every origin on api/*; config/cors.php
| now lists no path, so no answer carries an Access-Control-* header.
*/

const NCR_ORIGIN = 'https://other-site.example';

/** The Access-Control-* headers of an answer. */
function ncrHeaders(TestResponse $response): array
{
    return array_values(array_filter(
        array_keys($response->headers->all()),
        fn (string $name): bool => str_starts_with($name, 'access-control-'),
    ));
}

it('answers a preflight from another origin with no CORS header', function (string $path, string $method) {
    $response = $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => NCR_ORIGIN,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type',
    ]);

    expect(ncrHeaders($response))->toBe([]);
})->with([
    'file a case' => ['/api/v1/cases', 'POST'],
    'open a case' => ['/api/v1/cases/00000000-0000-7000-8000-000000000000', 'GET'],
    'a page' => ['/en', 'GET'],
]);

it('answers a request from another origin with no CORS header', function (string $path) {
    $response = $this->get($path, ['Origin' => NCR_ORIGIN, 'Accept' => 'application/json']);

    expect($response->getStatusCode())->toBeLessThan(500)
        ->and(ncrHeaders($response))->toBe([]);
})->with(['/api/v1/i18n/en', '/api/v1/challenge', '/en']);

it('lists no path, origin or method for CORS, so a later route is covered too', function () {
    expect(config('cors.paths'))->toBe([])
        ->and(config('cors.allowed_origins'))->toBe([])
        ->and(config('cors.allowed_origins_patterns'))->toBe([])
        ->and(config('cors.allowed_methods'))->toBe([])
        ->and(config('cors.supports_credentials'))->toBeFalse();
});

it('would share the API with every origin under Laravel\'s default, so the check is not blind', function () {
    config(['cors.paths' => ['api/*'], 'cors.allowed_origins' => ['*'], 'cors.allowed_methods' => ['*'], 'cors.allowed_headers' => ['*']]);

    $response = $this->get('/api/v1/i18n/en', ['Origin' => NCR_ORIGIN]);

    expect(ncrHeaders($response))->toContain('access-control-allow-origin');
});
