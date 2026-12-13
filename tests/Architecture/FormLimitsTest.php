<?php

/*
| Every free-text field of the staff console has a limit of its own
| (ASVS V2.2; issue #834): a length, or a rule that bounds it (a whole
| number, a pattern, or the same value as another field). The citizen
| API's writes are tested in tests/Database/ApiInvalidInputTest.php.
*/

it('gives every text field in app/Filament a limit', function () {
    $root = dirname(__DIR__, 2).'/app/Filament';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $fields = 0;
    $unbounded = [];

    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        preg_match_all('/\b(?:TextInput|Textarea)::make\(/', $source, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$match, $offset]) {
            $start = $offset + strlen($match);
            // The field's chain ends at the next component or statement.
            $end = preg_match('/\b\w+::make\(|;/', $source, $next, PREG_OFFSET_CAPTURE, $start) === 1 ? $next[0][1] : strlen($source);
            $fields++;
            if (preg_match('/->(?:maxLength|length|integer|numeric|regex|same)\(/', substr($source, $start, $end - $start)) !== 1) {
                $unbounded[] = substr($file->getPathname(), strlen($root) + 1).':'.(substr_count($source, "\n", 0, $offset) + 1);
            }
        }
    }

    expect($fields)->toBeGreaterThan(100)
        ->and($unbounded)->toBe([]);
});
