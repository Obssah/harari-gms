<?php

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The audit chain (data-model.md §8, §11 rule 7; architecture.md §4.1 rule 3).
| Synthetic data only. Every test runs in a transaction that is rolled back,
| so the chain starts empty in each.
*/

const AUDIT_OFFICE_A = '00000000-0000-7000-8000-0000000000a1';
const AUDIT_OFFICE_B = '00000000-0000-7000-8000-0000000000b1';
const AUDIT_SYSTEM_ACTOR = '00000000-0000-7000-8000-00000000c0de';

beforeEach(function () {
    $this->writer = new AuditWriter;
});

/**
 * The chain as stored, oldest first, with hashes in hex.
 *
 * @return list<object>
 */
function auditRows(): array
{
    return DB::select(<<<'SQL'
        SELECT id, occurred_at::text AS occurred_at, actor_kind, actor_ref, actor_role, action, case_id,
               subject, data::text AS data, host(source_ip) AS source_ip,
               encode(prev_hash, 'hex') AS prev_hash, encode(hash, 'hex') AS hash
        FROM audit.events ORDER BY id
        SQL);
}

/**
 * @return object{checked: int, first_bad_id: int|null, problem: string|null}
 */
function auditVerify(?int $from = 1, ?int $to = null): object
{
    return DB::selectOne('SELECT * FROM audit.verify(?, ?)', [$from, $to]);
}

/** As the superuser, with triggers off: what an attacker with owner rights could do. */
function auditTamper(string $sql): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::statement($sql);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/**
 * The canonical form, rebuilt in PHP from its description in the migration,
 * so the test does not trust the database's own formatting: jsonb text with
 * keys sorted by length then bytewise, ", " and ": " as separators.
 */
function auditCanonical(mixed $value): string
{
    if ($value instanceof stdClass) {
        $fields = get_object_vars($value);
        uksort($fields, fn (string $a, string $b): int => strlen($a) <=> strlen($b) ?: strcmp($a, $b));

        return '{'.implode(', ', array_map(
            fn (string $key): string => auditCanonical($key).': '.auditCanonical($fields[$key]),
            array_keys($fields),
        )).'}';
    }

    if (is_array($value)) {
        return '['.implode(', ', array_map(auditCanonical(...), $value)).']';
    }

    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function auditExpectedHash(object $row): string
{
    $fields = new stdClass;
    $fields->id = (int) $row->id;
    $fields->occurred_at = (new DateTimeImmutable($row->occurred_at))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    $fields->actor_kind = $row->actor_kind;
    $fields->actor_ref = $row->actor_ref;
    $fields->actor_role = $row->actor_role;
    $fields->action = $row->action;
    $fields->case_id = $row->case_id;
    $fields->subject = $row->subject;
    $fields->data = json_decode($row->data, false);
    $fields->source_ip = $row->source_ip;

    return hash('sha256', (string) hex2bin($row->prev_hash).auditCanonical($fields));
}

function auditAssign(string $staffId, string $role, string $granter, string $approver): void
{
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$staffId, $role, $granter, $approver],
    );
}

it('chains each event to the one before, from the genesis hash', function () {
    $staff = $this->staff('Writer One');

    $this->writer->record(AuditEvent::staff($staff, 'auth.login', role: 'case_officer', sourceIp: '10.20.0.7'));
    $this->writer->record(AuditEvent::system('sla.clock_ticked', AUDIT_SYSTEM_ACTOR, data: ['clocks' => 3]));
    $this->writer->record(AuditEvent::citizen('case.withdrawn', data: ['reason_code' => 'resolved_elsewhere']));

    $rows = auditRows();

    expect(array_column($rows, 'id'))->toBe([1, 2, 3])
        ->and($rows[0]->prev_hash)->toBe(str_repeat('00', 32))
        ->and($rows[1]->prev_hash)->toBe($rows[0]->hash)
        ->and($rows[2]->prev_hash)->toBe($rows[1]->hash)
        ->and($rows[0]->source_ip)->toBe('10.20.0.7')
        ->and($rows[2]->actor_ref)->toBeNull();

    foreach ($rows as $row) {
        expect($row->hash)->toBe(auditExpectedHash($row));
    }

    expect((array) auditVerify())->toBe(['checked' => 3, 'first_bad_id' => null, 'problem' => null]);
});

it('takes the event back when the change it records rolls back', function () {
    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    DB::beginTransaction();
    $this->writer->record(AuditEvent::system('sla.clock_ticked'));
    DB::rollBack();

    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    expect(array_column(auditRows(), 'id'))->toBe([1, 2])
        ->and(auditVerify()->problem)->toBeNull();
});

it('writes as gms_audit and gives the caller back its own role', function (string $role) {
    $staff = $this->staff('Writer Two');

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE '.$role);

    $this->writer->record($role === 'gms_staff'
        ? AuditEvent::staff($staff, 'auth.login', sourceIp: '10.20.0.8')
        : AuditEvent::system('sla.clock_ticked'));
    $after = DB::scalar('SELECT current_user');

    // Back to the test's superuser to count: these roles cannot read events.
    DB::statement('RESET ROLE');
    $count = DB::scalar('SELECT count(*) FROM audit.events');
    DB::rollBack();

    expect($after)->toBe($role)
        ->and($count)->toBe(1);
})->with(['gms_staff', 'gms_worker', 'gms_citizen']);

it('refuses an IP address on a citizen or system event, at the database too', function (string $kind) {
    $this->asRole('gms_audit', null, function () use ($kind) {
        expect(fn () => DB::statement(
            "SELECT audit.append(?, NULL, NULL, 'case.withdrawn', NULL, NULL, '{}', '10.0.0.9')",
            [$kind],
        ))->toThrow(QueryException::class, 'events_source_ip_staff_only');
    });
})->with(['citizen', 'system']);

it('refuses a reference to a citizen, and a staff event without one', function () {
    $this->asRole('gms_audit', null, function () {
        expect(fn () => DB::statement(
            "SELECT audit.append('citizen', ?, NULL, 'case.withdrawn', NULL, NULL, '{}', NULL)",
            [AUDIT_SYSTEM_ACTOR],
        ))->toThrow(QueryException::class, 'events_citizen_has_no_ref');
    });

    $this->asRole('gms_audit', null, function () {
        expect(fn () => DB::statement(
            "SELECT audit.append('staff', NULL, NULL, 'auth.login', NULL, NULL, '{}', NULL)"
        ))->toThrow(QueryException::class, 'events_staff_has_ref');
    });
});

it('lets the writer choose none of id, time or hashes', function (string $column, string $value) {
    expect($this->asRole('gms_audit', null, fn () => $this->isDenied(fn () => DB::insert(
        "INSERT INTO audit.events (actor_kind, action, {$column}) VALUES ('system', 'sla.clock_ticked', {$value})"
    ))))->toBeTrue();
})->with([
    'id' => ['id', '42'],
    'time' => ['occurred_at', "now() - interval '1 day'"],
    'previous hash' => ['prev_hash', "decode(repeat('ab', 32), 'hex')"],
    'hash' => ['hash', "decode(repeat('ab', 32), 'hex')"],
]);

it('sets id and hashes itself even for the owner, and refuses a back-dated event', function () {
    DB::insert(<<<'SQL'
        INSERT INTO audit.events (id, actor_kind, action, prev_hash, hash)
        VALUES (99, 'system', 'sla.clock_ticked', decode(repeat('ab', 32), 'hex'), decode(repeat('ab', 32), 'hex'))
        SQL);

    $row = auditRows()[0];

    expect($row->id)->toBe(1)
        ->and($row->prev_hash)->toBe(str_repeat('00', 32))
        ->and($row->hash)->toBe(auditExpectedHash($row))
        ->and(fn () => DB::insert(
            "INSERT INTO audit.events (actor_kind, action, occurred_at) VALUES ('system', 'sla.clock_ticked', now() - interval '1 day')"
        ))->toThrow(QueryException::class, 'take the time of their transaction');
});

it('denies every runtime role a direct insert, and the writer any read or change', function () {
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report'] as $role) {
        expect($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::insert(
            "INSERT INTO audit.events (actor_kind, action) VALUES ('system', 'sla.clock_ticked')"
        ))))->toBeTrue("{$role} inserted directly");
    }

    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    foreach ([
        'SELECT count(*) FROM audit.events',
        'SELECT count(*) FROM audit.chain_head',
        "UPDATE audit.events SET action = 'sla.forged'",
        'DELETE FROM audit.events',
        'UPDATE audit.chain_head SET last_id = 0',
    ] as $sql) {
        expect($this->asRole('gms_audit', null, fn () => $this->isDenied(fn () => DB::statement($sql))))
            ->toBeTrue("gms_audit ran: {$sql}");
    }
});

it('denies staff and workers any change to the chain, and the writer function itself', function (string $role) {
    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    foreach ([
        "UPDATE audit.events SET action = 'sla.forged'",
        'DELETE FROM audit.events',
        'TRUNCATE audit.events',
        'SELECT count(*) FROM audit.chain_head',
        "SELECT audit.append('system', NULL, NULL, 'sla.clock_ticked', NULL, NULL, '{}', NULL)",
    ] as $sql) {
        expect($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::statement($sql))))
            ->toBeTrue("{$role} ran: {$sql}");
    }
})->with(['gms_staff', 'gms_worker']);

it('keeps the citizen and report roles out of the audit schema', function (string $role) {
    expect($this->asRole($role, null, fn () => $this->isDenied(
        fn () => DB::select('SELECT count(*) FROM audit.events')
    )))->toBeTrue()
        ->and($this->asRole($role, null, fn () => $this->isDenied(
            fn () => DB::select('SELECT * FROM audit.verify()')
        )))->toBeTrue();
})->with(['gms_citizen', 'gms_report']);

it('refuses updates, deletes and truncation even to the owner', function (string $sql) {
    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    expect(fn () => DB::statement($sql))->toThrow(QueryException::class, 'append-only');
})->with([
    "UPDATE audit.events SET action = 'sla.forged'",
    'DELETE FROM audit.events',
    'TRUNCATE audit.events',
    'TRUNCATE audit.events_y2026',
    'DELETE FROM audit.chain_head',
]);

it('finds a changed row', function () {
    foreach (range(1, 4) as $i) {
        $this->writer->record(AuditEvent::system('sla.clock_ticked', data: ['tick' => $i]));
    }

    auditTamper(<<<'SQL'
        UPDATE audit.events SET data = '{"tick": 99}' WHERE id = 3
        SQL);

    expect((array) auditVerify())->toBe(['checked' => 2, 'first_bad_id' => 3, 'problem' => 'altered'])
        ->and(auditVerify(1, 2)->problem)->toBeNull();
});

it('finds a row whose hash was recomputed, at the link after it', function () {
    foreach (range(1, 4) as $i) {
        $this->writer->record(AuditEvent::system('sla.clock_ticked', data: ['tick' => $i]));
    }

    auditTamper(<<<'SQL'
        UPDATE audit.events e SET data = '{"tick": 99}',
          hash = audit.digest(e.prev_hash, e.id, e.occurred_at, e.actor_kind, e.actor_ref, e.actor_role,
                              e.action, e.case_id, e.subject, '{"tick": 99}', e.source_ip)
        WHERE id = 2
        SQL);

    expect((array) auditVerify())->toBe(['checked' => 2, 'first_bad_id' => 3, 'problem' => 'broken_link']);
});

it('finds a removed row, and rows removed from the end', function () {
    foreach (range(1, 5) as $i) {
        $this->writer->record(AuditEvent::system('sla.clock_ticked', data: ['tick' => $i]));
    }

    auditTamper('DELETE FROM audit.events WHERE id = 5');
    expect((array) auditVerify())->toBe(['checked' => 4, 'first_bad_id' => 5, 'problem' => 'missing']);

    auditTamper('DELETE FROM audit.events WHERE id = 2');
    expect((array) auditVerify())->toBe(['checked' => 1, 'first_bad_id' => 2, 'problem' => 'missing'])
        ->and(auditVerify(3, 4)->problem)->toBe('missing');
});

it('finds a chain head moved back to hide the last rows', function () {
    foreach (range(1, 3) as $i) {
        $this->writer->record(AuditEvent::system('sla.clock_ticked', data: ['tick' => $i]));
    }

    auditTamper("UPDATE audit.chain_head SET last_hash = decode(repeat('cd', 32), 'hex')");

    expect((array) auditVerify())->toBe(['checked' => 3, 'first_bad_id' => 3, 'problem' => 'head_mismatch']);
});

it('lets staff and workers run the verification', function (string $role) {
    $this->writer->record(AuditEvent::system('sla.clock_ticked'));

    expect($this->asRole($role, null, fn () => auditVerify()->checked))->toBe(1);
})->with(['gms_staff', 'gms_worker']);

it('shows staff the events of the cases they can see, and only those', function () {
    $officer = $this->staff('Officer A');
    $excluded = $this->staff('Excluded A');
    foreach ([$officer, $excluded] as $id) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, AUDIT_OFFICE_A]);
    }

    $caseA = $this->case('GMS-2019-000101', AUDIT_OFFICE_A);
    $caseB = $this->case('GMS-2019-000102', AUDIT_OFFICE_B);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official')", [$caseA, $excluded]);

    $this->writer->record(AuditEvent::system('case.state_changed', caseId: $caseA, data: ['from' => 'submitted', 'to' => 'triage']));
    $this->writer->record(AuditEvent::system('case.state_changed', caseId: $caseB, data: ['from' => 'submitted', 'to' => 'triage']));

    $seenBy = fn (?string $staffId): array => $this->asRole('gms_staff', $staffId, fn () => array_map(
        fn (object $row): string => $row->case_id,
        DB::select('SELECT case_id FROM audit.events ORDER BY id'),
    ));

    expect($seenBy($officer))->toBe([$caseA])
        ->and($seenBy($excluded))->toBe([])
        ->and($seenBy(null))->toBe([]);
});

it('shows events without a case to auditors and the DPO, and staff only their own', function () {
    $granter = $this->staff('Granter Audit');
    $approver = $this->staff('Approver Audit');
    $auditor = $this->staff('Auditor One');
    $dpo = $this->staff('Dpo One');
    $officer = $this->staff('Officer B');
    $other = $this->staff('Officer C');
    auditAssign($auditor, 'auditor', $granter, $approver);
    auditAssign($dpo, 'dpo', $granter, $approver);
    auditAssign($officer, 'case_officer', $granter, $approver);

    $this->writer->record(AuditEvent::staff($officer, 'auth.login', sourceIp: '10.20.0.9'));
    $this->writer->record(AuditEvent::staff($other, 'auth.login', sourceIp: '10.20.0.10'));
    $this->writer->record(AuditEvent::system('audit.verified'));

    $count = fn (?string $staffId): int => $this->asRole('gms_staff', $staffId,
        fn () => (int) DB::scalar('SELECT count(*) FROM audit.events'));

    expect($count($auditor))->toBe(3)
        ->and($count($dpo))->toBe(3)
        ->and($count($officer))->toBe(1)
        ->and($count($other))->toBe(1)
        ->and($count(null))->toBe(0);
});

it('hides a case from an auditor who is excluded from it', function () {
    $granter = $this->staff('Granter Excl');
    $approver = $this->staff('Approver Excl');
    $auditor = $this->staff('Auditor Two');
    auditAssign($auditor, 'auditor', $granter, $approver);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$auditor]);

    $case = $this->case('GMS-2019-000103', AUDIT_OFFICE_A);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$case, $auditor]);
    $this->writer->record(AuditEvent::system('case.state_changed', caseId: $case));

    expect($this->asRole('gms_staff', $auditor, fn () => (int) DB::scalar('SELECT count(*) FROM audit.events')))->toBe(0);
});

it('has a partition for this year and the next', function () {
    foreach (['now()', "now() + interval '1 year'"] as $when) {
        expect(DB::scalar(
            "SELECT to_regclass('audit.events_y' || extract(year FROM ({$when}) AT TIME ZONE 'UTC')::int)::text"
        ))->toBeString();
    }
});
