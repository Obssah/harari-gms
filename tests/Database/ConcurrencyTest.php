<?php

use PgSql\Connection;
use PgSql\Result;

/*
| Two requests at the same moment (ASVS V15.4; issue #826). Each test opens
| its own database connections next to the test's transaction, so that two
| transactions really run at once: the second is sent without waiting
| (pg_send_query_params), the test checks in pg_blocking_pids() that it
| waits for the first, then ends the first and reads what the second got.
|
| The fixtures the second connection must see are committed, so each test
| deletes them again in its finally block. Nothing here stays in the audit
| chain: the audit writer test rolls back, and the case test (issue #832)
| removes its one T15 event and puts the chain head back as it was.
*/

/** A new connection of its own, as the test's database user. */
function ccyConnect(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $db */
    $db = config('database.connections.pgsql');
    $quote = fn (string $value): string => "'".addcslashes($value, "'\\")."'";
    $connection = pg_connect(sprintf(
        'host=%s port=%s dbname=%s user=%s password=%s',
        $quote($db['host']),
        $quote((string) $db['port']),
        $quote($db['database']),
        $quote($db['username']),
        $quote($db['password']),
    ), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('Could not open a second database connection.');
    }

    return $connection;
}

/**
 * Runs $sql on $connection and gives the first column of the first row, if any.
 *
 * @param  list<string|null>  $params
 */
function ccyValue(Connection $connection, string $sql, array $params = []): ?string
{
    $result = pg_query_params($connection, $sql, $params);
    if ($result === false) {
        throw new RuntimeException(pg_last_error($connection));
    }
    if (pg_num_rows($result) === 0) {
        return null;
    }
    $value = pg_fetch_result($result, 0, 0);

    return $value === false ? null : $value;
}

/** Opens a transaction on $connection as $role, for $staffId when given. */
function ccyBegin(Connection $connection, string $role, ?string $staffId = null): void
{
    ccyValue($connection, 'BEGIN');
    ccyValue($connection, 'SET LOCAL ROLE '.$role);
    ccyValue($connection, "SELECT set_config('app.staff_id', $1, true)", [$staffId ?? '']);
}

/** True once $waiting's statement waits for a lock $holder holds; false after 5 seconds. */
function ccyWaitsFor(Connection $waiting, Connection $holder): bool
{
    $observer = ccyConnect();
    try {
        for ($try = 0; $try < 250; $try++) {
            if (ccyValue($observer, 'SELECT $2::int = ANY (pg_blocking_pids($1::int))', [(string) pg_get_pid($waiting), (string) pg_get_pid($holder)]) === 't') {
                return true;
            }
            usleep(20_000);
        }

        return false;
    } finally {
        pg_close($observer);
    }
}

/**
 * The value, or the SQLSTATE of the error, that $connection's statement
 * sent with pg_send_query_params() ends with.
 *
 * @return array{value: ?string, sqlstate: ?string}
 */
function ccyOutcome(Connection $connection): array
{
    $result = pg_get_result($connection);
    if (! $result instanceof Result) {
        throw new RuntimeException('The statement sent has no result.');
    }
    $sqlstate = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
    $value = $sqlstate === null ? pg_fetch_result($result, 0, 0) : false;

    return ['value' => $value === false ? null : $value, 'sqlstate' => $sqlstate];
}

/** A committed staff member, deleted again by ccyForget(). */
function ccyStaff(Connection $connection, int $failedSignIns = 0): string
{
    return (string) ccyValue(
        $connection,
        'INSERT INTO access.staff_users (name, email, failed_sign_ins) VALUES ($1, $2, $3) RETURNING id',
        ['Staff Ccy', 'ccy.'.bin2hex(random_bytes(6)).'@staff.gms.invalid', (string) $failedSignIns],
    );
}

function ccyForget(Connection $connection, string $staffId): void
{
    ccyValue($connection, 'DELETE FROM access.step_up_grants WHERE staff_user_id = $1', [$staffId]);
    ccyValue($connection, 'DELETE FROM access.staff_users WHERE id = $1', [$staffId]);
}

/**
 * A committed case in $state (a test fixture: the state is set directly,
 * as the state machine's own tests do), removed again by ccyForgetCase().
 */
function ccyCase(Connection $connection, string $state): string
{
    ccyValue($connection, 'BEGIN');
    $case = (string) ccyValue($connection, 'INSERT INTO cases.cases (reference) VALUES ($1) RETURNING id', ['GMS-CCY-'.strtoupper(bin2hex(random_bytes(4)))]);
    ccyValue($connection, "SELECT set_config('app.in_transition', 'on', true)");
    ccyValue($connection, 'UPDATE cases.cases SET state = $1 WHERE id = $2', [$state, $case]);
    ccyValue($connection, 'COMMIT');

    return $case;
}

/**
 * The audit chain head as it is now: [last id, last hash in hex].
 *
 * @return array{0: string, 1: string}
 */
function ccyChainHead(Connection $connection): array
{
    return [
        (string) ccyValue($connection, 'SELECT last_id FROM audit.chain_head'),
        (string) ccyValue($connection, "SELECT encode(last_hash, 'hex') FROM audit.chain_head"),
    ];
}

/**
 * Removes a fixture case, every row that points at it, and the audit events
 * written for it since $head, and puts the chain head back to $head. Clocks,
 * case rows and audit events are never deleted in the running system, so the
 * test's own superuser connection turns triggers off for this one
 * transaction only. Refuses, changing nothing, if any other event was
 * appended since $head.
 *
 * @param  array{0: string, 1: string}  $head  from ccyChainHead()
 */
function ccyForgetCase(Connection $connection, string $caseId, array $head): void
{
    ccyValue($connection, 'BEGIN');
    ccyValue($connection, 'SET LOCAL session_replication_role = replica');
    ccyValue($connection, 'DELETE FROM audit.events WHERE id > $1 AND case_id = $2', [$head[0], $caseId]);
    if (ccyValue($connection, 'SELECT count(*) FROM audit.events WHERE id > $1', [$head[0]]) !== '0') {
        ccyValue($connection, 'ROLLBACK');

        throw new RuntimeException('Another audit event was appended during the test; the chain is left as it is.');
    }
    ccyValue($connection, "UPDATE audit.chain_head SET last_id = $1, last_hash = decode($2, 'hex')", $head);
    $references = pg_query($connection, <<<'SQL'
        SELECT c.conrelid::regclass::text AS tbl, a.attname AS col
        FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
        WHERE c.confrelid = 'cases.cases'::regclass AND c.contype = 'f' AND cardinality(c.conkey) = 1
        SQL);
    if ($references === false) {
        throw new RuntimeException(pg_last_error($connection));
    }
    /** @var list<array{tbl: string, col: string}> $rows */
    $rows = pg_fetch_all($references);
    foreach ($rows as $row) {
        ccyValue($connection, sprintf('DELETE FROM %s WHERE %s = $1', $row['tbl'], pg_escape_identifier($connection, $row['col'])), [$caseId]);
    }
    ccyValue($connection, 'DELETE FROM cases.cases WHERE id = $1', [$caseId]);
    ccyValue($connection, 'COMMIT');
}

it('spends a step-up grant once when two requests spend it at the same moment', function () {
    [$setup, $first, $second] = [ccyConnect(), ccyConnect(), ccyConnect()];
    $staff = ccyStaff($setup);
    try {
        $grant = ccyValue(
            $setup,
            "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES ($1, 'cases.unseal_request', now(), now() + interval '5 minutes') RETURNING id",
            [$staff],
        );

        ccyBegin($first, 'gms_staff', $staff);
        ccyBegin($second, 'gms_staff', $staff);
        $spent = ccyValue($first, "SELECT access.use_step_up('cases.unseal_request', NULL)");
        pg_send_query_params($second, "SELECT access.use_step_up('cases.unseal_request', NULL)", []);

        $waited = ccyWaitsFor($second, $first);
        ccyValue($first, 'COMMIT');
        $outcome = ccyOutcome($second);
        ccyValue($second, 'ROLLBACK');

        expect($spent)->toBe($grant)
            ->and($waited)->toBeTrue()
            ->and($outcome)->toBe(['value' => null, 'sqlstate' => '42501'])
            ->and(ccyValue($setup, 'SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = $1 AND used_at IS NOT NULL', [$staff]))->toBe('1');
    } finally {
        pg_close($first);
        pg_close($second);
        ccyForget($setup, $staff);
        pg_close($setup);
    }
});

it('counts both of two wrong tries at the same moment, and locks the account once', function () {
    [$setup, $first, $second] = [ccyConnect(), ccyConnect(), ccyConnect()];
    $limit = (int) ccyValue($setup, 'SELECT access.sign_in_failure_limit()');
    $staff = ccyStaff($setup, $limit - 1);
    try {
        ccyBegin($first, 'gms_staff');
        ccyBegin($second, 'gms_staff');
        $lockedByFirst = ccyValue($first, 'SELECT access.sign_in_failed($1)', [$staff]);
        pg_send_query_params($second, 'SELECT access.sign_in_failed($1)', [$staff]);

        $waited = ccyWaitsFor($second, $first);
        ccyValue($first, 'COMMIT');
        $outcome = ccyOutcome($second);
        ccyValue($second, 'COMMIT');

        expect($lockedByFirst)->toBe('t')
            ->and($waited)->toBeTrue()
            ->and($outcome)->toBe(['value' => 'f', 'sqlstate' => null])
            ->and(ccyValue($setup, 'SELECT failed_sign_ins FROM access.staff_users WHERE id = $1', [$staff]))->toBe((string) ($limit + 1))
            ->and(ccyValue($setup, 'SELECT locked_at IS NOT NULL AND sessions_valid_after >= locked_at FROM access.staff_users WHERE id = $1', [$staff]))->toBe('t');
    } finally {
        pg_close($first);
        pg_close($second);
        ccyForget($setup, $staff);
        pg_close($setup);
    }
});

it('makes a second audit writer wait for the first, so the chain has one order', function () {
    [$first, $second] = [ccyConnect(), ccyConnect()];
    $append = "SELECT audit.append('system', NULL, NULL, 'test.concurrency', NULL, NULL, '{}'::jsonb, NULL)";
    try {
        ccyBegin($first, 'gms_audit');
        ccyBegin($second, 'gms_audit');
        ccyValue($first, $append);
        pg_send_query_params($second, $append, []);

        $waited = ccyWaitsFor($second, $first);
        // Neither event is kept: the chain is append-only.
        ccyValue($first, 'ROLLBACK');
        $outcome = ccyOutcome($second);
        ccyValue($second, 'ROLLBACK');

        expect($waited)->toBeTrue()
            ->and($outcome['sqlstate'])->toBeNull();
    } finally {
        pg_close($first);
        pg_close($second);
    }
});

it('closes a case once when two transitions close it at the same moment', function () {
    [$setup, $first, $second] = [ccyConnect(), ccyConnect(), ccyConnect()];
    $case = ccyCase($setup, 'resolved');
    $head = ccyChainHead($setup);
    $close = "SELECT cases.system_transition($1::uuid, 'close_after_rating')";
    try {
        ccyBegin($first, 'gms_worker');
        ccyBegin($second, 'gms_worker');
        $closed = ccyValue($first, $close, [$case]);
        pg_send_query_params($second, $close, [$case]);

        $waited = ccyWaitsFor($second, $first);
        ccyValue($first, 'COMMIT');
        $outcome = ccyOutcome($second);
        ccyValue($second, 'ROLLBACK');

        // 55000: close_after_rating is not allowed from closed.
        expect($closed)->toBe('T15')
            ->and($waited)->toBeTrue()
            ->and($outcome)->toBe(['value' => null, 'sqlstate' => '55000'])
            ->and(ccyValue($setup, 'SELECT state FROM cases.cases WHERE id = $1', [$case]))->toBe('closed')
            ->and(ccyValue($setup, 'SELECT count(*) FROM audit.events WHERE case_id = $1', [$case]))->toBe('1');
    } finally {
        pg_close($first);
        pg_close($second);
        ccyForgetCase($setup, $case, $head);
        $after = ccyChainHead($setup);
        pg_close($setup);
    }

    expect($after)->toBe($head);
});
