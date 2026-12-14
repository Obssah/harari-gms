<?php

/*
| Pest loads every test file into one PHP process, so a helper function or
| constant declared at the top of two files stops the whole run ("Cannot
| redeclare function"), and Larastan with it. Each file's helpers carry
| their own prefix (issue #942): this check fails on a name declared at the
| top level of more than one file, naming both. The scan reads PHP tokens,
| so methods, closures and comments do not count.
*/

/**
 * The functions and constants declared outside any braces in $file.
 *
 * @return list<string>
 */
function uthTopLevelNames(string $file): array
{
    $tokens = PhpToken::tokenize((string) file_get_contents($file));
    $depth = 0;
    $names = [];
    foreach ($tokens as $i => $token) {
        if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->text === '}') {
            $depth--;
        } elseif ($depth === 0 && $token->is([T_FUNCTION, T_CONST])) {
            for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->isIgnorable(); $j++);
            if (isset($tokens[$j]) && $tokens[$j]->is(T_STRING)) {
                $names[] = ($token->is(T_FUNCTION) ? 'function ' : 'const ').strtolower($tokens[$j]->text);
            }
        }
    }

    return $names;
}

it('declares each top-level test helper function and constant in one file only', function () {
    $root = dirname(__DIR__, 2);
    $where = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $path = substr($file->getPathname(), strlen($root) + 1);
            foreach (array_unique(uthTopLevelNames($file->getPathname())) as $name) {
                $where[$name][] = $path;
            }
        }
    }

    $twice = array_filter($where, fn (array $paths): bool => count($paths) > 1);
    ksort($twice);

    expect(array_map(fn (array $paths): string => implode(', ', $paths), $twice))->toBe([])
        ->and(count($where))->toBeGreaterThan(100);
});
