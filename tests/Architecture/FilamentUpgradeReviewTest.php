<?php

/*
| Each Filament or Livewire upgrade is reviewed for new ways to read
| cases (threat model §6.3, TM-5.2, §10 item 6; issue #715).
|
| A new release can add a path around the GMS's pages: a search, an
| export, a relation manager, state in the page payload. The packages
| below are the versions last reviewed. When composer.lock moves one of
| them, or adds a package that builds on Filament or Livewire (a plugin),
| this test fails until someone:
|
| 1. reads the release notes since the reviewed version for new features
|    that query models, export, search, notify or put data in Livewire
|    state;
| 2. runs tests/Staff/ExclusionLeakTest.php, tests/Staff/PanelFeaturesOffTest.php
|    and tests/Architecture/FilamentSearchTest.php and FilamentWritesTest.php;
| 3. updates the list here, and adds a Result under §6.3 of the threat
|    model saying what was checked.
*/

/** The versions last reviewed against §6.3 (2026-12-16, #1064; first review 2026-12-13, #715). */
const FUR_REVIEWED = [
    'filament/actions' => 'v5.12.6',
    'filament/filament' => 'v5.12.6',
    'filament/forms' => 'v5.12.6',
    'filament/infolists' => 'v5.12.6',
    'filament/notifications' => 'v5.12.6',
    'filament/query-builder' => 'v5.12.6',
    'filament/schemas' => 'v5.12.6',
    'filament/support' => 'v5.12.6',
    'filament/tables' => 'v5.12.6',
    'filament/widgets' => 'v5.12.6',
    'livewire/livewire' => 'v4.4.13',
];

/**
 * Filament, Livewire and every locked package that requires one of them, with its version.
 *
 * @param  array{packages: list<array<string, mixed>>, packages-dev: list<array<string, mixed>>}  $lock
 * @return array<string, string>
 */
function furPanelPackages(array $lock): array
{
    $panel = fn (string $name): bool => str_starts_with($name, 'filament/') || str_starts_with($name, 'livewire/');
    $found = [];

    foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
        $name = strtolower((string) $package['name']);
        $requires = array_keys((array) ($package['require'] ?? []));

        if ($panel($name) || array_filter($requires, fn (string $required): bool => $panel(strtolower($required))) !== []) {
            $found[$name] = (string) $package['version'];
        }
    }
    ksort($found);

    return $found;
}

it('runs the Filament and Livewire versions reviewed for new ways to read cases (§6.3, §10 item 6)', function () {
    $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

    expect(furPanelPackages($lock))->toBe(FUR_REVIEWED);
});

it('notices a new version, a new plugin and a package removed', function () {
    $package = fn (string $name, string $version, array $require = []): array => ['name' => $name, 'version' => $version, 'require' => $require];
    $reviewed = array_map(fn (string $name): array => $package($name, FUR_REVIEWED[$name]), array_keys(FUR_REVIEWED));

    $newer = $reviewed;
    $newer[1] = $package('filament/filament', 'v5.13.0');
    $plugin = [...$reviewed, $package('acme/filament-export', 'v1.0.0', ['php' => '^8.4', 'Filament/Tables' => '^5.0'])];
    $removed = array_slice($reviewed, 1);

    expect(furPanelPackages(['packages' => $reviewed, 'packages-dev' => []]))->toBe(FUR_REVIEWED)
        ->and(furPanelPackages(['packages' => $newer, 'packages-dev' => []]))->not->toBe(FUR_REVIEWED)
        ->and(furPanelPackages(['packages' => [], 'packages-dev' => $plugin]))->toHaveKey('acme/filament-export')
        ->and(furPanelPackages(['packages' => [], 'packages-dev' => $plugin]))->not->toBe(FUR_REVIEWED)
        ->and(furPanelPackages(['packages' => $removed, 'packages-dev' => []]))->not->toBe(FUR_REVIEWED)
        ->and(furPanelPackages(['packages' => [$package('laravel/framework', 'v13.0.0', ['php' => '^8.3'])], 'packages-dev' => []]))->toBe([]);
});
