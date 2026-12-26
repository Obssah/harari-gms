<?php

/*
| i18n.md §4.1 rule 1; port list part 3: no machine translation of UI
| text in any language, and never for Harari. The portals' translation
| providers were never ported, and this test keeps it so. It reads the
| source of every file in app/, config/ and database/, so a provider
| cannot come back under a namespace that an arch() rule does not cover.
*/

/**
 * The repository's root. Architecture tests boot no application, so
 * base_path() works only after another test has booted one (#1243).
 */
function mtRoot(string $path = ''): string
{
    return dirname(__DIR__, 2).($path === '' ? '' : '/'.$path);
}

/** @return list<string> */
function mtSources(): array
{
    $files = [];
    foreach (['app', 'config', 'database', 'routes'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(mtRoot($dir), FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);

    return $files;
}

it('finds the source files it checks', function () {
    expect(mtSources())->toContain(mtRoot('app/Actions/Translation/EditUiTranslation.php'));
});

it('refers to no machine-translation provider anywhere in the app', function (string $pattern) {
    $hits = [];
    foreach (mtSources() as $file) {
        if (preg_match($pattern, (string) file_get_contents($file)) === 1) {
            $hits[] = str_replace(mtRoot().'/', '', $file);
        }
    }

    expect($hits)->toBe([]);
})->with([
    'machine translation' => ['/machine[\s_-]*translat/i'],
    'MachineTranslator class' => ['/MachineTranslat/'],
    'Google Translate' => ['/google[\s_-]*translat|translate\.googleapis/i'],
    'DeepL' => ['/deepl/i'],
    'LLM translation provider' => ['/llm[\s_-]*translat/i'],
    'Azure Translator' => ['/cognitive\s*services|api\.cognitive\.microsofttranslator/i'],
    'Amazon Translate' => ['/aws[\s_-]*translate/i'],
    'TranslateMissingStrings job' => ['/TranslateMissingStrings/'],
]);
