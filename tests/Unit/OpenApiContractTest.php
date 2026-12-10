<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/*
| The /api/v1 contract (issue #106) stays sound: references resolve, every
| operation says what it calls and whether it is built, no field carries an
| address or a device identifier, and the routes match the spec once they
| exist.
*/

const OPENAPI_METHODS = ['get', 'put', 'post', 'delete', 'patch', 'head', 'options'];

/**
 * @return array<string, mixed>
 */
function openApiSpec(): array
{
    /** @var array<string, mixed> $spec */
    $spec = Yaml::parseFile(dirname(__DIR__, 2).'/docs/02-design/api/openapi.yaml');

    return $spec;
}

/**
 * @return list<array{method: string, path: string, operation: array<string, mixed>}>
 */
function openApiOperations(): array
{
    $operations = [];
    foreach (openApiSpec()['paths'] as $path => $item) {
        foreach ($item as $method => $operation) {
            if (in_array($method, OPENAPI_METHODS, true)) {
                $operations[] = ['method' => $method, 'path' => $path, 'operation' => $operation];
            }
        }
    }

    return $operations;
}

/**
 * Every value under a given key, anywhere in the document.
 *
 * @param  array<mixed>  $node
 * @return list<mixed>
 */
function openApiValues(array $node, string $key): array
{
    $found = [];
    foreach ($node as $k => $v) {
        if ($k === $key) {
            $found[] = $v;
        }
        if (is_array($v)) {
            array_push($found, ...openApiValues($v, $key));
        }
    }

    return $found;
}

/**
 * Every property name declared under a `properties` map.
 *
 * @param  array<mixed>  $node
 * @return list<string>
 */
function openApiPropertyNames(array $node): array
{
    $names = [];
    foreach ($node as $k => $v) {
        if ($k === 'properties' && is_array($v)) {
            array_push($names, ...array_map('strval', array_keys($v)));
        }
        if (is_array($v)) {
            array_push($names, ...openApiPropertyNames($v));
        }
    }

    return $names;
}

it('is OpenAPI 3.1 served under /api/v1', function () {
    $spec = openApiSpec();

    expect($spec['openapi'])->toStartWith('3.1.')
        ->and(array_column($spec['servers'], 'url'))->toBe(['/api/v1']);
});

it('resolves every reference', function () {
    $spec = openApiSpec();

    foreach (array_unique(openApiValues($spec, '$ref')) as $ref) {
        expect($ref)->toStartWith('#/');

        $node = $spec;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            expect(is_array($node) && array_key_exists($part, $node))->toBeTrue("{$ref} resolves");
            $node = $node[$part];
        }
    }
});

it('gives every operation a unique id, a declared tag, a status, an action and responses', function () {
    $tags = array_column(openApiSpec()['tags'], 'name');
    $ids = [];

    foreach (openApiOperations() as ['method' => $method, 'path' => $path, 'operation' => $op]) {
        $where = strtoupper($method).' '.$path;

        expect($op['operationId'] ?? null)->toBeString($where)
            ->and($op['tags'] ?? [])->not->toBeEmpty($where)
            ->and(array_diff($op['tags'], $tags))->toBe([], $where)
            ->and($op['x-status'] ?? null)->toBeIn(['planned', 'live'], $where)
            ->and($op['x-action'] ?? null)->toBeString($where)
            ->and($op['responses'] ?? [])->not->toBeEmpty($where);

        $ids[] = $op['operationId'];
    }

    expect($ids)->toBe(array_values(array_unique($ids)));
});

it('names actions that exist', function () {
    foreach (openApiOperations() as ['operation' => $op]) {
        $action = $op['x-action'];

        if (preg_match('/^[a-z_]+\.[a-z_]+$/', $action) === 1) {
            continue; // a citizen.* database function, tested in tests/Database
        }

        [$class, $method] = array_pad(explode('::', $action, 2), 2, 'handle');

        expect(class_exists($class))->toBeTrue("{$class} exists")
            ->and(method_exists($class, $method))->toBeTrue("{$action} exists");
    }
});

it('has no field for an address, a user agent, a device or a location', function () {
    $names = array_map('strtolower', openApiPropertyNames(openApiSpec()));

    expect(preg_grep('/(^|_)(ip|ips|ip_address|user_agent|useragent|device_id|imei|latitude|longitude|lat|lng|geo|location)($|_)/', $names))->toBe([]);
});

it('matches the routes: live operations exist, and every /api/v1 route is in the spec', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/v1/'))
        ->flatMap(fn (RoutingRoute $route): array => array_map(
            fn (string $method): string => strtolower($method).' /'.substr($route->uri(), strlen('api/v1/')),
            array_diff($route->methods(), ['HEAD']),
        ))
        ->values()->all();

    $spec = collect(openApiOperations())->mapWithKeys(fn (array $o): array => [$o['method'].' '.$o['path'] => $o['operation']['x-status']]);

    expect($spec)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($spec->get($route))->toBe('live', "{$route} is in the spec as live");
    }

    foreach ($spec->filter(fn (string $status): bool => $status === 'live') as $operation => $status) {
        expect($routes)->toContain($operation);
    }
});
