<?php

use App\Actions\Audit\AnchorAuditChain;
use App\Actions\Audit\CheckAnchorExport;
use App\Actions\Audit\VerifyAuditChain;
use App\Actions\Intake\RegisterCase;
use App\Audit\AnchorStatement;
use App\Audit\AuditChainBroken;
use App\Domain\Intake\Submission;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The daily audit anchor and the nightly check (issue #76; data-model.md
| §8). Synthetic events only.
*/

/** Some audited changes: three registrations, one event each. */
function aaEvents(int $count = 3): void
{
    for ($i = 0; $i < $count; $i++) {
        app(RegisterCase::class)->handle(new Submission(
            channel: 'web', locale: 'en', description: "Synthetic complaint {$i}.", descriptionLanguage: 'en',
        ), '492107');
    }
}

/** As the superuser, with triggers off: what an attacker with owner rights could do. */
function aaTamper(string $sql, array $bindings = []): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::statement($sql, $bindings);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** Rewrites event $id's data and recomputes every hash after it, and the head: a whole-chain rewrite. */
function aaRewriteFrom(int $id): void
{
    aaTamper(sprintf(<<<'SQL'
        DO $$
        DECLARE
          e record;
          prev bytea;
        BEGIN
          SELECT hash INTO prev FROM audit.events WHERE id = %1$s - 1;
          IF prev IS NULL THEN prev := audit.genesis_hash(); END IF;
          UPDATE audit.events SET data = data || '{"rewritten": true}' WHERE id = %1$s;
          FOR e IN SELECT * FROM audit.events WHERE id >= %1$s ORDER BY id LOOP
            UPDATE audit.events SET prev_hash = prev,
              hash = audit.digest(prev, e.id, e.occurred_at, e.actor_kind, e.actor_ref, e.actor_role, e.action, e.case_id, e.subject, e.data, e.source_ip)
            WHERE id = e.id RETURNING hash INTO prev;
          END LOOP;
          UPDATE audit.chain_head SET last_hash = prev;
        END
        $$
        SQL, $id));
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/gms-anchors-'.bin2hex(random_bytes(6));
    $this->anchor = new AnchorAuditChain(app(KeyManager::class), $this->dir);
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->dir));
});

it('anchors the latest hash, signed, in the database and in an export', function () {
    aaEvents();
    $head = DB::selectOne("SELECT last_id, encode(last_hash, 'hex') AS hash FROM audit.chain_head");

    $file = $this->anchor->handle();
    $export = json_decode((string) file_get_contents((string) $file), true);
    $row = DB::selectOne("SELECT up_to_event_id, encode(hash, 'hex') AS hash, statement, signature FROM audit.chain_anchors");
    $statement = AnchorStatement::parse($export['statement']);

    expect(basename((string) $file))->toBe(sprintf('anchor-%012d.json', $head->last_id))
        ->and($row)->up_to_event_id->toBe($head->last_id)->hash->toBe($head->hash)
        ->and($row->statement)->toBe($export['statement'])
        ->and($row->signature)->toBe($export['signature'])
        ->and($statement)->upToEventId->toBe($head->last_id)->hashHex->toBe($head->hash)->previousUpTo->toBeNull()
        ->and(app(KeyManager::class)->verify('audit-anchor', $export['statement'], $export['signature']))->toBeTrue()
        ->and(DB::scalar("SELECT data->>'up_to_event_id' FROM audit.events WHERE action = 'audit.anchored'"))->toBe((string) $head->last_id)
        ->and(app(CheckAnchorExport::class)->handle((string) file_get_contents((string) $file)))->toBe([]);
});

it('chains each anchor to the one before', function () {
    aaEvents(1);
    $this->anchor->handle();
    $first = (int) DB::scalar('SELECT max(up_to_event_id) FROM audit.chain_anchors');
    aaEvents(1);
    $this->anchor->handle();

    $second = AnchorStatement::parse((string) DB::scalar('SELECT statement FROM audit.chain_anchors ORDER BY id DESC LIMIT 1'));

    expect($second->previousUpTo)->toBe($first)
        ->and($second->upToEventId)->toBeGreaterThan($first)
        ->and(DB::scalar('SELECT count(*) FROM audit.chain_anchors'))->toBe(2);
});

it('finds the chain sound, then catches an altered event, and anchors nothing over it', function () {
    aaEvents();
    $this->anchor->handle();

    expect(app(VerifyAuditChain::class)->handle()->isSound())->toBeTrue();

    $id = (int) DB::scalar("SELECT min(id) FROM audit.events WHERE action = 'case.state_changed'");
    aaTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$id]);
    $status = app(VerifyAuditChain::class)->handle();

    expect($status)->problem->toBe('altered')->firstBadId->toBe($id)
        ->and($status->isSound())->toBeFalse();

    aaTamper("UPDATE audit.events SET data = data - 'x' WHERE id = ?", [$id]);
    aaEvents(1);
    $later = (int) DB::scalar('SELECT max(id) FROM audit.events');
    aaTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$later]);

    expect(fn () => $this->anchor->handle())->toThrow(AuditChainBroken::class)
        ->and(DB::scalar('SELECT count(*) FROM audit.chain_anchors'))->toBe(1);
});

it('catches a chain rewritten whole with recomputed hashes, through the anchors', function () {
    aaEvents();
    $file = (string) $this->anchor->handle();
    aaRewriteFrom((int) DB::scalar("SELECT min(id) FROM audit.events WHERE action = 'case.state_changed'"));

    $status = app(VerifyAuditChain::class)->handle();

    expect($status->problem)->toBeNull()
        ->and($status->anchorProblems)->toHaveCount(1)
        ->and($status->anchorProblems[0])->toContain('hash_mismatch')
        ->and(app(CheckAnchorExport::class)->handle((string) file_get_contents($file)))->toBe(['event_differs']);
});

it('catches anchors rewritten too, by someone without the signing key', function () {
    aaEvents();
    $file = (string) $this->anchor->handle();
    aaRewriteFrom((int) DB::scalar("SELECT min(id) FROM audit.events WHERE action = 'case.state_changed'"));

    $up = (int) DB::scalar('SELECT up_to_event_id FROM audit.chain_anchors');
    $newHash = (string) DB::scalar("SELECT encode(hash, 'hex') FROM audit.events WHERE id = ?", [$up]);
    $old = (string) DB::scalar('SELECT statement FROM audit.chain_anchors');
    $forged = (string) preg_replace('/"hash":"[0-9a-f]{64}"/', '"hash":"'.$newHash.'"', $old);
    aaTamper("UPDATE audit.chain_anchors SET hash = decode(?, 'hex'), statement = ?", [$newHash, $forged]);

    $anchorId = (int) DB::scalar('SELECT id FROM audit.chain_anchors');

    expect(app(VerifyAuditChain::class)->handle()->anchorProblems)->toBe(["anchor {$anchorId} (event {$up}): bad_signature"])
        ->and(app(CheckAnchorExport::class)->handle((string) file_get_contents($file)))->toBe(['anchor_differs']);
});

it('refuses an anchor that does not match its event, its statement, or comes twice', function () {
    aaEvents();
    $head = DB::selectOne("SELECT last_id, encode(last_hash, 'hex') AS hash FROM audit.chain_head");
    $statement = fn (string $hash, int $id = 0) => (new AnchorStatement($id ?: $head->last_id, $hash, null, new DateTimeImmutable, 'abcd'))->canonical();
    $record = fn (int $id, string $hash, string $text) => fn () => DB::transaction(fn () => DB::select(
        "SELECT audit.record_anchor(?, decode(?, 'hex'), ?, 'sig')", [$id, $hash, $text],
    ));

    expect($record($head->last_id, str_repeat('0', 64), $statement(str_repeat('0', 64))))->toThrow(QueryException::class, 'is not that of event')
        ->and($record($head->last_id, $head->hash, $statement(str_repeat('1', 64))))->toThrow(QueryException::class, 'does not name this event')
        ->and($record($head->last_id, $head->hash, $statement($head->hash, $head->last_id - 1)))->toThrow(QueryException::class, 'does not name this event')
        ->and($record($head->last_id + 99, $head->hash, $statement($head->hash)))->toThrow(QueryException::class, 'is not that of event');

    $record($head->last_id, $head->hash, $statement($head->hash))();

    expect($record($head->last_id, $head->hash, $statement($head->hash)))->toThrow(QueryException::class, 'nothing new')
        ->and(fn () => DB::transaction(fn () => DB::update('UPDATE audit.chain_anchors SET signature = ?', ['x'])))->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::transaction(fn () => DB::delete('DELETE FROM audit.chain_anchors')))->toThrow(QueryException::class, 'append-only');
});

it('checks the chain again itself before it records an anchor', function () {
    aaEvents();
    $head = DB::selectOne("SELECT last_id, encode(last_hash, 'hex') AS hash FROM audit.chain_head");
    aaTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$head->last_id - 1]);
    $text = (new AnchorStatement($head->last_id, $head->hash, null, new DateTimeImmutable, 'abcd'))->canonical();

    expect(fn () => DB::transaction(fn () => DB::select(
        "SELECT audit.record_anchor(?, decode(?, 'hex'), ?, 'sig')", [$head->last_id, $head->hash, $text],
    )))->toThrow(QueryException::class, 'the chain is broken at event '.($head->last_id - 1))
        ->and(DB::scalar('SELECT count(*) FROM audit.chain_anchors'))->toBe(0);
});

it('refuses an export with another key, a bad signature, or no anchor behind it', function () {
    aaEvents();
    $file = json_decode((string) file_get_contents((string) $this->anchor->handle()), true);
    $check = fn (array $f) => app(CheckAnchorExport::class)->handle((string) json_encode($f));

    $missing = (new AnchorStatement(999999, str_repeat('a', 64), null, new DateTimeImmutable, 'abcd'))->canonical();

    expect($check(['public_key' => base64_encode(random_bytes(32))] + $file))->toBe(['unknown_key'])
        ->and($check(['signature' => app(KeyManager::class)->sign('audit-anchor', 'other')] + $file))->toBe(['bad_signature'])
        ->and($check(['statement' => $missing, 'signature' => app(KeyManager::class)->sign('audit-anchor', $missing)] + $file))->toBe(['anchor_missing'])
        ->and($check(['statement' => str_replace('"key"', ' "key"', $file['statement'])] + $file))->toContain('bad_statement')
        ->and(app(CheckAnchorExport::class)->handle('not json'))->toBe(['not_an_export']);
});

it('lets the worker anchor, and only auditors and the DPO read anchors', function () {
    aaEvents();
    $this->anchor->handle();
    $granter = $this->staff('Granter Aa');
    $approver = $this->staff('Approver Aa');
    $auditor = $this->staff('Auditor Aa');
    $officer = $this->staff('Officer Aa');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'auditor', 'region', ?, ?)", [$auditor, $granter, $approver]);

    expect($this->asRole('gms_worker', null, fn () => DB::selectOne('SELECT up_to_event_id, problem FROM audit.anchor_candidate()')))->problem->toBeNull()
        ->and($this->asRole('gms_staff', $auditor, fn () => DB::scalar('SELECT count(*) FROM audit.chain_anchors')))->toBe(1)
        ->and($this->asRole('gms_staff', $officer, fn () => DB::scalar('SELECT count(*) FROM audit.chain_anchors')))->toBe(0)
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $auditor, fn () => DB::select("SELECT audit.record_anchor(1, decode(repeat('00', 32), 'hex'), 'x', 'y')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM audit.anchor_candidate()'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::insert("INSERT INTO audit.chain_anchors (up_to_event_id, hash, statement, signature) VALUES (1, decode(repeat('00', 32), 'hex'), 'x', 'y')"))))->toBeTrue();
});

it('runs as commands that fail loudly on a broken chain', function () {
    aaEvents();
    app()->instance(AnchorAuditChain::class, $this->anchor);

    expect(Artisan::call('gms:audit-anchor'))->toBe(0)
        ->and(Artisan::output())->toContain('Anchored and exported')
        ->and(Artisan::call('gms:audit-verify'))->toBe(0)
        ->and(Artisan::output())->toContain('Chain sound');

    $file = (string) glob($this->dir.'/anchor-*.json')[0];
    expect(Artisan::call('gms:audit-check-export', ['file' => $file]))->toBe(0);

    // The anchored event, after the last anchor: the daily run checks the
    // events since the last anchor, the nightly run all of them.
    aaTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = (SELECT max(id) FROM audit.events)");

    expect(Artisan::call('gms:audit-verify'))->toBe(1)
        ->and(Artisan::output())->toContain('Chain broken')
        ->and(Artisan::call('gms:audit-anchor'))->toBe(1)
        ->and(Artisan::call('gms:audit-check-export', ['file' => $this->dir.'/none.json']))->toBe(1);
});

it('reads back only canonical statements', function () {
    $fingerprint = str_repeat('c', 16);
    $statement = new AnchorStatement(12, str_repeat('ab', 32), 7, new DateTimeImmutable('2026-12-10T08:00:00+03:00'), $fingerprint);

    expect($statement->canonical())->toBe('{"system":"harari-gms","key":"audit-anchor","key_fingerprint":"'.$fingerprint.'","up_to_event_id":12,"hash":"'.str_repeat('ab', 32).'","previous_up_to":7,"issued_at":"2026-12-10T05:00:00Z"}')
        ->and(AnchorStatement::parse($statement->canonical())->canonical())->toBe($statement->canonical())
        ->and(fn () => AnchorStatement::parse(str_replace('"up_to_event_id":12', '"up_to_event_id":"12"', $statement->canonical())))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AnchorStatement::parse(str_replace(',"previous_up_to":7', '', $statement->canonical())))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnchorStatement(0, str_repeat('ab', 32), null, new DateTimeImmutable, 'x'))->toThrow(InvalidArgumentException::class);
});
