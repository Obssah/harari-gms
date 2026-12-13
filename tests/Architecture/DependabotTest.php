<?php

/*
| Every set of dependencies the repository locks is watched by Dependabot
| (ASVS V15.2; threat model TM-10.2; issue #815): the PHP packages of both
| sites, the GitHub Actions the workflows use, and the prototype's npm
| packages.
*/

use Symfony\Component\Yaml\Yaml;

/**
 * The ecosystem and directory of each Dependabot entry, as "ecosystem /directory".
 *
 * @return list<string>
 */
function dbtWatched(): array
{
    /** @var array{updates: list<array{package-ecosystem: string, directory: string}>} $config */
    $config = Yaml::parseFile(dirname(__DIR__, 2).'/.github/dependabot.yml');

    return array_map(
        fn (array $update): string => $update['package-ecosystem'].' /'.trim($update['directory'], '/'),
        $config['updates'],
    );
}

/**
 * Each lockfile in the repository, as the Dependabot entry that should watch it.
 *
 * @return list<string>
 */
function dbtLocked(): array
{
    $root = dirname(__DIR__, 2);
    $ecosystems = ['composer.lock' => 'composer', 'package-lock.json' => 'npm'];
    $found = [];

    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), ['vendor', 'node_modules', '.git', 'storage'], true),
    ));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && isset($ecosystems[$file->getFilename()])) {
            $directory = trim(substr($file->getPath(), strlen($root)), '/');
            $found[] = $ecosystems[$file->getFilename()].' /'.$directory;
        }
    }
    sort($found);

    return $found;
}

it('watches every lockfile in the repository', function () {
    expect(dbtLocked())->toBe(['composer /', 'npm /tests/prototype'])
        ->and(dbtWatched())->toContain(...dbtLocked());
});

it('watches the GitHub Actions the workflows use', function () {
    expect(glob(dirname(__DIR__, 2).'/.github/workflows/*.yml'))->not->toBeEmpty()
        ->and(dbtWatched())->toContain('github-actions /');
});

it('groups Filament and Livewire, which stay held by the upgrade review', function () {
    /** @var array{updates: list<array<string, mixed>>} $config */
    $config = Yaml::parseFile(dirname(__DIR__, 2).'/.github/dependabot.yml');
    $composer = array_values(array_filter($config['updates'], fn (array $update): bool => $update['package-ecosystem'] === 'composer'));

    expect($composer)->toHaveCount(1)
        ->and($composer[0]['groups']['filament-livewire']['patterns'] ?? null)->toBe(['filament/*', 'livewire/*'])
        ->and(file_exists(__DIR__.'/FilamentUpgradeReviewTest.php'))->toBeTrue();
});
