<?php

use Filament\FilamentServiceProvider;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Livewire\LivewireServiceProvider;

/*
| architecture.md §11 test 2: each site returns 404 for the other site's
| routes, and Filament is not booted on the citizen site (ADR-0020,
| ADR-0022; architecture.md §4.1, rule 7). The route lists are read from
| each deployment as it boots, so a route added later is covered too.
*/

/**
 * Every route the site registers, as [method, path], with sample values
 * for its parameters. The root and the health check are on every site.
 *
 * @return list<array{string, string}>
 */
function sspRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $path = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', 'x1', $route->uri()), '/');
        if ($path === '/' || $path === '/up') {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = [$method, $path];
        }
    }

    return $routes;
}

/** @param list<array{string, string}> $routes  @return list<string> the routes that did not answer 404 */
function sspNotRefused(array $routes): array
{
    $answered = [];
    foreach ($routes as [$method, $path]) {
        $status = test()->call($method, $path)->getStatusCode();
        if ($status !== 404) {
            $answered[] = "{$method} {$path}: {$status}";
        }
    }

    return $answered;
}

it('returns 404 on the citizen site for every route of the staff site', function () {
    $this->bootAsSite('staff');
    $staff = sspRoutes();

    $this->bootAsSite('citizen');
    $citizen = sspRoutes();

    expect(count($staff))->toBeGreaterThan(50)
        ->and(collect($staff)->contains(fn (array $route): bool => str_starts_with($route[1], '/livewire')))->toBeTrue()
        ->and(collect($staff)->contains(fn (array $route): bool => $route[1] === '/admin/login'))->toBeTrue()
        ->and(array_values(array_intersect(array_map(fn (array $r): string => implode(' ', $r), $staff), array_map(fn (array $r): string => implode(' ', $r), $citizen))))->toBe([])
        ->and(sspNotRefused($staff))->toBe([]);
});

it('returns 404 on the staff site for every route of the citizen site', function () {
    $this->bootAsSite('citizen');
    $citizen = sspRoutes();

    $this->bootAsSite('staff');

    expect(count($citizen))->toBeGreaterThan(30)
        ->and(collect($citizen)->contains(fn (array $route): bool => str_starts_with($route[1], '/api/v1/')))->toBeTrue()
        ->and(sspNotRefused($citizen))->toBe([]);
});

it('serves no disk by signed URL on any site', function (string $site) {
    $this->bootAsSite($site);

    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse()
        ->and(collect(sspRoutes())->contains(fn (array $route): bool => str_starts_with($route[1], '/storage/')))->toBeFalse();
})->with(['citizen', 'staff']);

it('does not boot Filament or Livewire on the citizen site', function () {
    $this->bootAsSite('citizen');

    expect(app()->providerIsLoaded(FilamentServiceProvider::class))->toBeFalse()
        ->and(app()->providerIsLoaded(LivewireServiceProvider::class))->toBeFalse()
        ->and(app()->bound('filament'))->toBeFalse()
        ->and(app()->bound('livewire'))->toBeFalse();

    $this->bootAsSite('staff');

    expect(app()->providerIsLoaded(FilamentServiceProvider::class))->toBeTrue()
        ->and(app()->providerIsLoaded(LivewireServiceProvider::class))->toBeTrue()
        ->and(app()->bound('filament'))->toBeTrue();
});
