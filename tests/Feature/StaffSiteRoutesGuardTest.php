<?php

use Illuminate\Routing\Route;

/*
| Every route of the staff site is behind the network guard
| (staff-console-map.md §8 item 8; architecture.md §6; issue #582; Q179),
| the routes packages add included. Addresses are from the documentation
| ranges (RFC 5737) and the VPN subnet of the examples; nothing real.
*/

const GSR_STAFF_VPN = '10.8.0.0/24';
const GSR_INSIDE = '10.8.0.5';
const GSR_OUTSIDE = '203.0.113.9';

/**
 * Every route the site registers, as [method, path], with each parameter
 * filled with a dummy value.
 *
 * @return list<array{string, string}>
 */
function gsrRoutes(): array
{
    $requests = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $path = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', 'x', $route->uri()), '/');
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $requests[] = [$method, $path];
        }
    }

    return $requests;
}

beforeEach(function () {
    $this->bootAsSite('staff');
    config(['gms.staff_networks' => [GSR_STAFF_VPN]]);
});

it('refuses a client outside the ranges on every route of the staff site', function () {
    $routes = gsrRoutes();
    $paths = array_column($routes, 1);
    // The routes packages add outside the site's own groups are among them.
    expect($paths)->toContain('/up', '/storage/x')
        ->and(array_filter($paths, fn (string $path): bool => str_ends_with($path, '/upload-file')))->not->toBe([])
        ->and(array_filter($paths, fn (string $path): bool => str_contains($path, '/preview-file/')))->not->toBe([])
        ->and(array_filter($paths, fn (string $path): bool => str_starts_with($path, '/filament/exports/')))->not->toBe([]);

    $let = [];
    foreach ($routes as [$method, $path]) {
        $status = $this->withServerVariables(['REMOTE_ADDR' => GSR_OUTSIDE])->call($method, $path)->getStatusCode();
        if ($status !== 403) {
            $let[] = "{$method} {$path} {$status}";
        }
    }

    expect($let)->toBe([]);
});

it('still lets a client inside the ranges reach the health check and the sign-in page', function () {
    $this->withServerVariables(['REMOTE_ADDR' => GSR_INSIDE])->get('/up')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => GSR_INSIDE])->get('/login')->assertOk();
});

it('refuses even the health check when no range is configured (fail closed)', function () {
    config(['gms.staff_networks' => []]);

    $this->withServerVariables(['REMOTE_ADDR' => GSR_INSIDE])->get('/up')->assertForbidden();
});

it('leaves the citizen site open, its health check included', function () {
    $this->bootAsSite('citizen');
    config(['gms.staff_networks' => []]);

    $this->withServerVariables(['REMOTE_ADDR' => GSR_OUTSIDE])->get('/up')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => GSR_OUTSIDE])->get('/am')->assertOk();
});
