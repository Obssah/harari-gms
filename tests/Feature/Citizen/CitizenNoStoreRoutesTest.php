<?php

use App\Http\Middleware\NoStore;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/*
| TM-9.2 (threat model §9; issue #1038): the browser check in
| tests/prototype/citizen-storage-check.js finds no receipt or PIN in the
| browser's disk cache because the pages that show them are sent with
| NoStore. These tests hold the site to that: every citizen route behind
| the receipt, the PIN or a sign-in runs NoStore, and the browser check
| sends exactly the headers NoStore sets.
*/

/** The citizen routes that show or take a receipt, a PIN, a draft or an account. */
function cnsPrivateRoutes(): array
{
    $private = ['citizen.filing.', 'citizen.track', 'citizen.sign-in', 'citizen.sign-out', 'citizen.account', 'citizen.password.', 'citizen.fayda.'];

    return array_values(array_filter(
        iterator_to_array(Route::getRoutes()),
        fn (RoutingRoute $route): bool => array_any($private, fn (string $prefix): bool => str_starts_with((string) $route->getName(), $prefix)),
    ));
}

it('runs NoStore on every citizen route behind the receipt, the PIN or a sign-in', function () {
    $routes = cnsPrivateRoutes();
    $names = array_map(fn (RoutingRoute $route): string => (string) $route->getName(), $routes);

    expect($names)->toContain('citizen.filing.receipt', 'citizen.filing.sheet', 'citizen.track', 'citizen.track.open', 'citizen.track.case', 'citizen.account', 'citizen.account.email', 'citizen.password.forgot', 'citizen.password.code', 'citizen.fayda.return');

    $without = array_filter($routes, fn (RoutingRoute $route): bool => ! in_array(NoStore::class, $route->gatherMiddleware(), true));
    expect(array_map(fn (RoutingRoute $route): string => (string) $route->getName(), array_values($without)))->toBe([]);
});

it('has the browser check send the very headers NoStore sets', function () {
    $response = (new NoStore)->handle(Request::create('/en/track'), fn (): Response => new Response('ok'));
    $check = (string) file_get_contents(base_path('tests/prototype/citizen-storage-check.js'));

    expect($check)->toContain("const NO_STORE = { 'Cache-Control': '".$response->headers->get('Cache-Control')."', Pragma: '".$response->headers->get('Pragma')."' };");
});
