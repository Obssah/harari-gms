<?php

/*
| Injection through the GMS's own SQL (threat model TM-1.3; ASVS V1.2.4;
| issue #731). Every query in app/ goes through the DB facade with bound
| values (LayersTest keeps it out of Http, Filament, Jobs and Console). A
| query whose text is anything but string literals and constants could
| carry a person's input into the SQL itself. Each such call is listed
| here by file, with what the variable part is and why it cannot hold
| input. A new one, in any file, fails the test until it is reviewed and
| added. Values still go as bindings; this list is only about the text.
*/

const SQB_METHODS = ['select', 'selectone', 'selectresultsets', 'cursor', 'scalar', 'statement', 'affectingstatement', 'insert', 'update', 'delete', 'unprepared', 'raw'];

/** The reviewed inventory: file => the DB calls whose SQL text is built, in order. */
const SQB_INVENTORY = [
    // The queue's filter comes from a match on the CaseQueue enum.
    'app/Actions/Cases/ListQueue.php' => ['select'],
    // $how is 'answer', 'decline' or 'withdraw', fixed by the three public methods.
    'app/Actions/Cases/OfficeHelp.php' => ['select'],
    // SET column names are checked against FIELDS first.
    'app/Actions/Config/RootCauseList.php' => ['update'],
    'app/Actions/Config/UpdateCategory.php' => ['update'],
    // translatedSql() from fixed table, alias and column names; SET column
    // names checked by DirectoryTable::changes against the fixed field list.
    'app/Actions/Directory/Geography.php' => ['select', 'select', 'update', 'update'],
    // The same, plus insert(): each caller passes one literal INSERT, and
    // update(): the table name is one of the fixed directory tables.
    'app/Actions/Directory/OrgDirectory.php' => ['select', 'select', 'select', 'scalar', 'update'],
    'app/Actions/Directory/ReferralDestinations.php' => ['select', 'update'],
    'app/Actions/Directory/WalkInPoints.php' => ['update'],
    // One of two fixed function names, chosen by a bool.
    'app/Actions/Evidence/UploadEvidence.php' => ['scalar'],
    // The role read back from current_user and checked against ROLE_PATTERN.
    'app/Audit/AuditWriter.php' => ['statement'],
    // Migrations' own statements, written in the migration files.
    'app/Database/OwnerMigration.php' => ['statement'],
];

/**
 * The DB facade calls in a file whose first argument is not made of string
 * literals and constants alone, in the order they appear.
 *
 * @return list<string>
 */
function sqbCalls(string $source): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($source),
        fn (PhpToken $t): bool => ! $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
    ));
    $found = [];
    $count = count($tokens);

    for ($i = 0; $i + 3 < $count; $i++) {
        if (! $tokens[$i]->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) || ! in_array(ltrim($tokens[$i]->text, '\\'), ['DB', 'Illuminate\Support\Facades\DB'], true)
            || ! $tokens[$i + 1]->is(T_DOUBLE_COLON) || $tokens[$i + 3]->text !== '(') {
            continue;
        }
        $method = strtolower($tokens[$i + 2]->text);
        if (! in_array($method, SQB_METHODS, true)) {
            continue;
        }

        $depth = 0;
        $built = false;
        for ($j = $i + 4; $j < $count; $j++) {
            $text = $tokens[$j]->text;
            if (in_array($text, ['(', '['], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                break;
            }
            $call = $tokens[$j]->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) && ($tokens[$j + 1]->text ?? '') === '(';
            // A variable inside a string or heredoc is its own token, so a nowdoc or plain string passes.
            $built = $built || $call || $tokens[$j]->is([T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]);
        }
        if ($built) {
            $found[] = $method;
        }
    }

    return $found;
}

/** @return array<string, list<string>> */
function sqbInventory(): array
{
    $root = dirname(__DIR__, 2);
    $inventory = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app", FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $calls = sqbCalls((string) file_get_contents($file->getPathname()));
        if ($calls !== []) {
            $inventory[substr($file->getPathname(), strlen($root) + 1)] = $calls;
        }
    }
    ksort($inventory);

    return $inventory;
}

it('builds SQL text from anything but literals only in the reviewed places (TM-1.3)', function () {
    $expected = SQB_INVENTORY;
    ksort($expected);

    expect(sqbInventory())->toBe($expected);
});

it('flags a variable, an interpolation, a call or a heredoc with a variable, and passes literals, constants and bindings', function () {
    $source = <<<'PHP'
        <?php
        use Illuminate\Support\Facades\DB;
        DB::select('SELECT 1 WHERE a = ?', [$value]);
        DB::select('SELECT 1 '.'AND b = ?', [$value]);
        DB::scalar(self::SQL, [$value]);
        DB::statement(<<<'SQL'
            SELECT 2
            SQL);
        DB::table('x');
        $other->select("SELECT {$x}");
        DB::select('SELECT * FROM t WHERE '.$where);
        DB::update("UPDATE t SET {$sets} WHERE id = ?", [$id]);
        \Illuminate\Support\Facades\DB::delete(self::filter($q));
        DB::unprepared(<<<SQL
            DROP TABLE {$name}
            SQL);
        DB::insert($sql, $bindings);
        PHP;

    expect(sqbCalls($source))->toBe(['select', 'update', 'delete', 'unprepared', 'insert']);
});

it('prints nothing unescaped in any Blade view of the GMS (TM-1.3)', function () {
    $root = dirname(__DIR__, 2);
    $unescaped = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/resources/views", FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (str_ends_with($file->getFilename(), '.blade.php') && preg_match('/\{!!/', (string) file_get_contents($file->getPathname())) === 1) {
            $unescaped[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    expect($unescaped)->toBe([]);
});
