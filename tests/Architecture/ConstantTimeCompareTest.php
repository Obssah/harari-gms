<?php

/*
| Secrets are compared in constant time (ASVS V11.2.4; issue #777). In app/,
| no `==`, `===`, `!=` or `!==` has a secret-named operand (a token, PIN,
| one-time code, nonce, PKCE verifier, MAC, proof, password, key or
| signature) on one side and anything but a fixed value on the other:
| such comparisons go through hash_equals(). Comparing a secret with
| null, '' or a constant gives nothing away and is allowed. The scan reads
| PHP tokens, so comments and strings do not count. Comparisons in SQL
| (PostgreSQL has no constant-time compare) are outside this check.
*/

/** A name that holds a secret, in snake case. */
const CTC_SECRET = '/(^|_)(secret|token|pin|otp|nonce|verifier|hmac|mac|proof|password|passcode|api_key|signature|state)(_hash)?$/';

/**
 * Comparisons that look like secrets but are not, with the reason.
 *
 * @var array<string, string>
 */
const CTC_NOT_SECRET = [
    // Filament passes a table cell's shown text as $state.
    'app/Filament/Admin/Pages/CategoriesPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/GeographyPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/OrgDirectoryPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/ReferralDirectoryPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/RootCausesPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/StaffAccountsPage.php:$state' => 'a table cell',
    'app/Filament/Admin/Pages/WalkInLocationsPage.php:$state' => 'a table cell',
    // The C20 page notes which filters an export was made for.
    'app/Filament/Admin/Pages/AuditLogPage.php:$signature' => 'the filters of the last export',
];

function ctcSnake(string $name): string
{
    return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', ltrim($name, '$')));
}

/**
 * The name an operand ends or starts with, and whether it is a fixed value.
 *
 * @param  list<array{0: int, 1: string}|string>  $tokens  meaningful tokens of one side, nearest first
 * @return array{name: ?string, fixed: bool}
 */
function ctcOperand(array $tokens): array
{
    $first = $tokens[0] ?? '';
    $text = is_array($first) ? $first[1] : $first;
    $fixed = (is_array($first) && in_array($first[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER], true))
        || in_array(strtolower($text), ['null', 'true', 'false'], true)
        || (is_array($first) && $first[0] === T_STRING && ($tokens[1] ?? null) !== null && is_array($tokens[1]) && $tokens[1][0] === T_DOUBLE_COLON)
        || (is_array($first) && $first[0] === T_DOUBLE_COLON);

    // An array key ['name'] names the operand by its key.
    if ($text === ']' && is_array($tokens[1] ?? null) && $tokens[1][0] === T_CONSTANT_ENCAPSED_STRING) {
        return ['name' => trim($tokens[1][1], '\'"'), 'fixed' => false];
    }
    if ($text === '[' && is_array($tokens[1] ?? null) && $tokens[1][0] === T_CONSTANT_ENCAPSED_STRING) {
        return ['name' => null, 'fixed' => $fixed];
    }
    if (is_array($first) && in_array($first[0], [T_VARIABLE, T_STRING], true) && ! $fixed) {
        return ['name' => $first[1], 'fixed' => false];
    }

    return ['name' => null, 'fixed' => $fixed];
}

/**
 * Each plain comparison in a PHP source with a secret-named operand and a
 * non-fixed other side, as "name" => line.
 *
 * @return list<array{name: string, line: int}>
 */
function ctcFindings(string $source): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    $findings = [];
    foreach ($tokens as $i => $token) {
        if (! is_array($token) || ! in_array($token[0], [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL], true)) {
            continue;
        }
        $left = ctcOperand(array_reverse(array_slice($tokens, max(0, $i - 3), min(3, $i))));
        // The right side: read forward, skipping a leading `$this->` or `$x->`.
        $ahead = array_slice($tokens, $i + 1, 6);
        while (count($ahead) > 2 && is_array($ahead[0]) && $ahead[0][0] === T_VARIABLE && is_array($ahead[1]) && in_array($ahead[1][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            $ahead = array_slice($ahead, 2);
        }
        $right = ctcOperand($ahead);
        foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
            if ($one['name'] !== null && preg_match(CTC_SECRET, ctcSnake($one['name'])) === 1 && ! $other['fixed']) {
                $findings[] = ['name' => $one['name'], 'line' => $token[2]];
            }
        }
    }

    return $findings;
}

it('compares no secret with == or ===: hash_equals() is used instead', function () {
    $root = dirname(__DIR__, 2);
    $found = [];
    $files = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $files++;
        $relative = substr($file->getPathname(), strlen($root) + 1);
        foreach (ctcFindings((string) file_get_contents($file->getPathname())) as $finding) {
            if (! array_key_exists("{$relative}:{$finding['name']}", CTC_NOT_SECRET)) {
                $found[] = "{$relative}:{$finding['line']} {$finding['name']}";
            }
        }
    }

    expect($files)->toBeGreaterThan(200)
        ->and($found)->toBe([]);
});

it('finds a plain comparison of a secret, in each form, and allows a fixed value', function () {
    $code = <<<'PHP'
        <?php
        if ($pin === $given) {}
        if ($given !== $this->nonce) {}
        if ($answer['token'] == $expected) {}
        if ($codeVerifier != $flow->verifier) {}
        if ($apiKey === null || $secret === '' || $token === self::NONE) {}
        if (hash_equals($this->state, $state)) {}
        // if ($password === $typed) {}
        PHP;

    expect(array_column(ctcFindings($code), 'name'))->toBe(['$pin', 'nonce', 'token', '$codeVerifier', 'verifier']);
});

it('names a reason for each comparison it lets pass, and each is still there', function () {
    $root = dirname(__DIR__, 2);
    foreach (CTC_NOT_SECRET as $where => $reason) {
        [$file, $name] = explode(':', $where, 2);
        $names = array_column(ctcFindings((string) file_get_contents("{$root}/{$file}")), 'name');

        expect($reason)->not->toBe('')
            ->and($names)->toContain($name);
    }
});
