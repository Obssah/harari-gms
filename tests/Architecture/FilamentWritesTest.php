<?php

/*
| The staff site changes nothing by itself (staff-console-map.md §6, §8
| items 2 and 3; issue #601; architecture.md §4.1 rule 1).
|
| Item 2: no screen over case, messaging, evidence, SLA-clock or audit
| data offers Filament's own Edit, Delete, Replicate, bulk, import or
| export actions. The GMS has no Filament resources at all, its pages
| use only the plain Action, and no table can select rows for a bulk
| action. The C20 audit export is a plain action that calls
| ExportAuditLog with a step-up and is audited (#548).
|
| Item 3: every change goes through a domain action. App\Filament may not
| write SQL (LayersTest), case data has no Eloquent model, and the only
| model App\Filament sees is the staff member, whom it never writes. No
| call in App\Filament is a write method, except the reviewed ones in
| FNW_ALLOWED: a domain action's own save, and Livewire's temporary
| upload files.
*/

/** The repository's root; the architecture tests run without the application. */
function fnwRoot(string $path = ''): string
{
    return dirname(__DIR__, 2).($path === '' ? '' : '/'.$path);
}

/** Write methods an Eloquent model, query or relation offers. */
const FNW_WRITES = [
    'save', 'saveQuietly', 'saveOrFail', 'update', 'updateQuietly', 'updateOrFail', 'updateOrCreate', 'updateOrInsert', 'upsert',
    'insert', 'insertGetId', 'insertOrIgnore', 'create', 'createQuietly', 'createMany', 'forceCreate', 'firstOrCreate',
    'delete', 'deleteQuietly', 'deleteOrFail', 'forceDelete', 'destroy', 'restore', 'truncate', 'push', 'touch',
    'increment', 'decrement', 'incrementEach', 'decrementEach', 'fill', 'forceFill', 'setAttribute',
    'attach', 'detach', 'sync', 'syncWithoutDetaching', 'toggle', 'associate', 'dissociate',
];

/** The reviewed write-named calls in App\Filament, as "file: line". */
const FNW_ALLOWED = [
    'app/Filament/Admin/Pages/TemplatesPage.php: app(ManageMessageTemplates::class)->save(StepUpCode::user(), $record[\'template\'], $record[\'locale\'], $text, StaffAddress::current());',
    'app/Filament/Support/TemporaryUploads.php: $file->delete();',
    'app/Filament/Support/TemporaryUploads.php: FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().\'.json\', false));',
];

/** Filament's ready-made actions that edit, delete, copy, import, export or act on many rows. */
const FNW_READY_MADE = [
    'Filament\Actions\CreateAction', 'Filament\Actions\EditAction', 'Filament\Actions\DeleteAction', 'Filament\Actions\ForceDeleteAction',
    'Filament\Actions\RestoreAction', 'Filament\Actions\ReplicateAction', 'Filament\Actions\ImportAction', 'Filament\Actions\ExportAction',
    'Filament\Actions\AttachAction', 'Filament\Actions\DetachAction', 'Filament\Actions\AssociateAction', 'Filament\Actions\DissociateAction',
    'Filament\Actions\BulkAction', 'Filament\Actions\BulkActionGroup', 'Filament\Actions\DeleteBulkAction', 'Filament\Actions\ForceDeleteBulkAction',
    'Filament\Actions\RestoreBulkAction', 'Filament\Actions\ExportBulkAction', 'Filament\Actions\DetachBulkAction', 'Filament\Actions\DissociateBulkAction',
];

/**
 * Every PHP file under app/Filament, relative to the base path.
 *
 * @return list<string>
 */
function fnwFiles(): array
{
    $files = [];
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(fnwRoot('app/Filament'), FilesystemIterator::SKIP_DOTS));
    foreach ($all as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen(fnwRoot()) + 1);
        }
    }
    sort($files);

    return $files;
}

/**
 * Each call of a method in $names in $path, as "file: line".
 *
 * @param  list<string>  $names
 * @return list<string>
 */
function fnwCalls(string $path, array $names): array
{
    $source = (string) file_get_contents(fnwRoot($path));
    $lines = explode("\n", $source);
    $tokens = array_values(array_filter(PhpToken::tokenize($source), fn (PhpToken $token): bool => ! $token->isIgnorable()));

    $calls = [];
    foreach ($tokens as $i => $token) {
        if (! $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
            continue;
        }
        $name = $tokens[$i + 1] ?? null;
        $open = $tokens[$i + 2] ?? null;
        if ($name !== null && $open !== null && $name->is(T_STRING) && $open->text === '(' && in_array($name->text, $names, true)) {
            $calls[] = $path.': '.trim($lines[$name->line - 1]);
        }
    }

    return $calls;
}

arch('item 2: no Filament resource exists')
    ->expect('App')
    ->not->toExtend('Filament\Resources\Resource');

foreach (FNW_READY_MADE as $readyMade) {
    arch("item 2: App\\Filament does not use {$readyMade}")
        ->expect('App\Filament')
        ->not->toUse($readyMade);
}

arch('item 3: App\Filament holds no database connection, query or schema builder of its own')
    ->expect('App\Filament')
    ->not->toUse([
        'Illuminate\Database\ConnectionInterface', 'Illuminate\Database\Connection', 'Illuminate\Database\Eloquent\Builder',
        'Illuminate\Support\Facades\Schema', 'Illuminate\Database\Schema\Builder', 'PDO',
    ]);

it('item 2: lets no staff-site table select rows for a bulk action', function () {
    $bulk = [];
    foreach (fnwFiles() as $path) {
        array_push($bulk, ...fnwCalls($path, ['bulkActions', 'groupedBulkActions', 'toolbarActions', 'selectable', 'checkIfRecordIsSelectableUsing']));
    }

    expect(count(fnwFiles()))->toBeGreaterThan(40)
        ->and($bulk)->toBe([]);
});

it('item 3: keeps every Eloquent model to the staff member and their recovery codes', function () {
    $models = [];
    foreach (glob(fnwRoot('app/Models/*.php')) ?: [] as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        $models[$class] = (new $class)->getTable();
    }
    ksort($models);

    expect($models)->toBe([
        'App\Models\MfaRecoveryCode' => 'access.mfa_recovery_codes',
        'App\Models\StaffUser' => 'access.staff_users',
    ]);
});

it('item 3: makes no write call in App\Filament but the reviewed ones', function () {
    $calls = [];
    foreach (fnwFiles() as $path) {
        array_push($calls, ...fnwCalls($path, FNW_WRITES));
    }

    expect($calls)->toBe(FNW_ALLOWED);
});

it('item 3: finds a write call where one is made, so the scan can fail', function () {
    $probe = 'storage/framework/testing/fnw-probe.php';
    $dir = dirname(fnwRoot($probe));
    if (! is_dir($dir)) {
        mkdir($dir, 0o775, true);
    }
    file_put_contents(fnwRoot($probe), "<?php\n\$user->forceFill(['name' => 'x'])->save();\nStaffUser::query()->where('id', \$id)?->delete();\n");

    try {
        expect(fnwCalls($probe, FNW_WRITES))->toBe([
            $probe.": \$user->forceFill(['name' => 'x'])->save();",
            $probe.": \$user->forceFill(['name' => 'x'])->save();",
            $probe.": StaffUser::query()->where('id', \$id)?->delete();",
        ]);
    } finally {
        unlink(fnwRoot($probe));
    }
});
