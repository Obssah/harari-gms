<?php

/*
| Architecture.md §4.1 rule 1 and §11 test 1 (issue #635): controllers,
| middleware, jobs and commands call an action; they never write a model
| or SQL themselves. LayersTest keeps the DB facade and the query builder
| out of App\Http, App\Jobs and App\Console; FilamentWritesTest does the
| same for App\Filament, and finds every write call there. This file
| finds every write call in the other three, and keeps the Eloquent
| builder, the connection, the schema builder and PDO out of them.
|
| The only write-named calls are the reviewed ones in EPW_ALLOWED: the
| upload sweep deleting an old temporary file from its disk, the
| staff session's last-seen time, which is the session's own and not
| case data, and gms:pages:draft calling the CitizenPages action's own
| save (issue #1112), which checks the role and keeps the draft.
*/

/** The entry-point folders of architecture.md §4.1 rule 1 besides App\Filament. */
const EPW_FOLDERS = ['app/Http', 'app/Jobs', 'app/Console'];

/** Write methods an Eloquent model, query or relation offers (as FilamentWritesTest). */
const EPW_WRITES = [
    'save', 'saveQuietly', 'saveOrFail', 'update', 'updateQuietly', 'updateOrFail', 'updateOrCreate', 'updateOrInsert', 'upsert',
    'insert', 'insertGetId', 'insertOrIgnore', 'create', 'createQuietly', 'createMany', 'forceCreate', 'firstOrCreate',
    'delete', 'deleteQuietly', 'deleteOrFail', 'forceDelete', 'destroy', 'restore', 'truncate', 'push', 'touch',
    'increment', 'decrement', 'incrementEach', 'decrementEach', 'fill', 'forceFill', 'setAttribute',
    'attach', 'detach', 'sync', 'syncWithoutDetaching', 'toggle', 'associate', 'dissociate',
];

/** The reviewed write-named calls, as "file: line". */
const EPW_ALLOWED = [
    'app/Console/Commands/PagesDraft.php: $pages->save($staff, $page, \'en\', $text[\'title\'], $text[\'body\']);',
    'app/Console/Commands/UploadTempSweep.php: if ($disk->lastModified($path) < $cutoff && $disk->delete($path)) {',
    'app/Http/Middleware/AuthenticateStaff.php: StaffSession::touch($request->session());',
    'app/Http/Middleware/AuthenticateStaff.php: app(StaffSessionRegistry::class)->touch($user->id, $request->session()->getId());',
];

/** The repository's root; the architecture tests run without the application. */
function epwRoot(string $path = ''): string
{
    return dirname(__DIR__, 2).($path === '' ? '' : '/'.$path);
}

/**
 * Every PHP file under the entry-point folders, relative to the base path.
 *
 * @return list<string>
 */
function epwFiles(): array
{
    $files = [];
    foreach (EPW_FOLDERS as $folder) {
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(epwRoot($folder), FilesystemIterator::SKIP_DOTS));
        foreach ($all as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen(epwRoot()) + 1);
            }
        }
    }
    sort($files);

    return $files;
}

/**
 * Each call of a method in EPW_WRITES in $path, as "file: line".
 *
 * @return list<string>
 */
function epwWrites(string $path): array
{
    $source = (string) file_get_contents(epwRoot($path));
    $lines = explode("\n", $source);
    $tokens = array_values(array_filter(PhpToken::tokenize($source), fn (PhpToken $token): bool => ! $token->isIgnorable()));

    $calls = [];
    foreach ($tokens as $i => $token) {
        if (! $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
            continue;
        }
        $name = $tokens[$i + 1] ?? null;
        $open = $tokens[$i + 2] ?? null;
        if ($name !== null && $open !== null && $name->is(T_STRING) && $open->text === '(' && in_array($name->text, EPW_WRITES, true)) {
            $calls[] = $path.': '.trim($lines[$name->line - 1]);
        }
    }

    return $calls;
}

foreach (['App\Http', 'App\Jobs', 'App\Console'] as $entryPoints) {
    arch("rule 1: {$entryPoints} holds no Eloquent builder, connection, schema builder or PDO of its own")
        ->expect($entryPoints)
        ->not->toUse([
            'Illuminate\Database\ConnectionInterface', 'Illuminate\Database\Connection', 'Illuminate\Database\Eloquent\Builder',
            'Illuminate\Support\Facades\Schema', 'Illuminate\Database\Schema\Builder', 'PDO',
        ]);
}

it('rule 1: makes no write call in App\Http, App\Jobs or App\Console but the reviewed ones', function () {
    $files = epwFiles();
    $calls = [];
    foreach ($files as $path) {
        array_push($calls, ...epwWrites($path));
    }

    expect(count($files))->toBeGreaterThan(50)
        ->and($files)->toContain('app/Http/Middleware/AuthenticateStaff.php', 'app/Console/Commands/UploadTempSweep.php')
        ->and(array_filter($files, fn (string $path): bool => str_starts_with($path, 'app/Jobs/')))->not->toBe([])
        ->and($calls)->toBe(EPW_ALLOWED);
});

it('rule 1: finds a write call where one is made, so the scan can fail', function () {
    $probe = 'storage/framework/testing/epw-probe.php';
    $dir = dirname(epwRoot($probe));
    if (! is_dir($dir)) {
        mkdir($dir, 0o775, true);
    }
    file_put_contents(epwRoot($probe), "<?php\nStaffUser::query()->whereKey(\$id)->update(['name' => 'x']);\n\$user?->delete();\nStaffUser::create([]);\n\$user->name();\n");

    try {
        expect(epwWrites($probe))->toBe([
            $probe.": StaffUser::query()->whereKey(\$id)->update(['name' => 'x']);",
            $probe.': $user?->delete();',
            $probe.': StaffUser::create([]);',
        ]);
    } finally {
        unlink(epwRoot($probe));
    }
});
