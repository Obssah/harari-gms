<?php

use App\Actions\Audit\AnchorAuditChain;
use App\Actions\Audit\CheckAuditChainNow;
use App\Actions\Audit\ShowAuditIntegrity;
use App\Actions\Audit\VerifyAuditChain;
use App\Actions\Intake\RegisterCase;
use App\Domain\Audit\AuditLogRefused;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The audit integrity page (D17; issue #244; data-model.md §8; Q90).
| Synthetic events only.
*/

function ainStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function ainEvents(int $count = 2): void
{
    for ($i = 0; $i < $count; $i++) {
        app(RegisterCase::class)->handle(new Submission(
            channel: 'web', locale: 'en', description: "Synthetic complaint {$i}.", descriptionLanguage: 'en',
        ), '492107');
    }
}

/** As the superuser, with triggers off: what an attacker with owner rights could do. */
function ainTamper(string $sql, array $bindings = []): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::statement($sql, $bindings);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** The SQLSTATE of $sql as $role for $staff; '' when it passes. */
function ainState(string $role, ?StaffUser $staff, string $sql): string
{
    return test()->asRole($role, $staff?->id, function () use ($sql): string {
        try {
            DB::select($sql);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ain');
    $this->approver = $this->staff('Approver Ain');
    $this->auditor = ainStaff('Auditor Ain', 'auditor');
    $this->dpo = ainStaff('Dpo Ain', 'dpo');
    $this->officer = ainStaff('Officer Ain', 'case_officer');
    $this->dir = sys_get_temp_dir().'/gms-anchors-'.bin2hex(random_bytes(6));
    $this->anchor = new AnchorAuditChain(app(KeyManager::class), $this->dir);
    ainEvents();
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->dir));
});

it('keeps the nightly check, and puts it on the chain as the system', function () {
    $this->anchor->handle();
    $head = (int) DB::scalar('SELECT last_id FROM audit.chain_head');

    $status = app(VerifyAuditChain::class)->handle();
    $row = DB::selectOne('SELECT checked_by, up_to_event_id, events_checked, first_bad_id, problem, anchors, anchor_problems::text AS problems, sound FROM audit.chain_checks WHERE id = ?', [$status->checkId]);
    $event = DB::selectOne("SELECT actor_kind, actor_ref, subject, data FROM audit.events WHERE action = 'audit.chain_checked' ORDER BY id DESC LIMIT 1");

    expect($status->isSound())->toBeTrue()
        ->and($status->checked)->toBe($head)
        ->and($status->anchors)->toBe(1)
        ->and($row)->toEqual((object) ['checked_by' => null, 'up_to_event_id' => $head, 'events_checked' => $head, 'first_bad_id' => null,
            'problem' => null, 'anchors' => 1, 'problems' => '{}', 'sound' => true])
        ->and($event->actor_kind)->toBe('system')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->subject)->toBe('audit.chain_checks:'.$status->checkId)
        ->and(json_decode($event->data, true))->toEqual(['up_to_event_id' => $head, 'sound' => true]);
});

it('lets an auditor or the DPO check the chain now, under their name', function () {
    foreach ([$this->auditor, $this->dpo] as $reviewer) {
        [$status, $row, $event] = $this->asRole('gms_staff', $reviewer->id, function () use ($reviewer) {
            $status = app(CheckAuditChainNow::class)->handle($reviewer);

            return [
                $status,
                DB::selectOne('SELECT checked_by, sound FROM audit.chain_checks WHERE id = ?', [$status->checkId]),
                DB::selectOne("SELECT actor_kind, actor_ref, data FROM audit.events WHERE action = 'audit.chain_checked' ORDER BY id DESC LIMIT 1"),
            ];
        });

        expect($status->isSound())->toBeTrue()
            ->and($row)->toEqual((object) ['checked_by' => $reviewer->id, 'sound' => true])
            ->and($event->actor_kind)->toBe('staff')
            ->and($event->actor_ref)->toBe($reviewer->id)
            ->and(json_decode($event->data, true)['sound'])->toBeTrue();
    }
});

it('refuses a check now and the status to anyone else, and keeps nothing', function () {
    $supervisor = ainStaff('Supervisor Ain', 'supervisor');

    foreach ([$this->officer, $supervisor] as $user) {
        expect(fn () => $this->asRole('gms_staff', $user->id, fn () => app(CheckAuditChainNow::class)->handle($user)))->toThrow(AuditLogRefused::class)
            ->and(fn () => $this->asRole('gms_staff', $user->id, fn () => app(ShowAuditIntegrity::class)->handle($user)))->toThrow(AuditLogRefused::class);
    }
    expect(ainState('gms_staff', null, "SELECT * FROM audit.check_chain_now('{}')"))->toBe('42501')
        ->and(DB::scalar('SELECT count(*) FROM audit.chain_checks'))->toBe(0);
});

it('keeps what the database finds, whatever the caller says', function () {
    $id = (int) DB::scalar('SELECT max(id) FROM audit.events');
    ainTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$id]);

    $stored = $this->asRole('gms_staff', $this->auditor->id, function () {
        DB::select("SELECT * FROM audit.check_chain_now('{}')");

        return DB::selectOne('SELECT first_bad_id, problem, sound FROM audit.chain_checks ORDER BY id DESC LIMIT 1');
    });
    $status = app(VerifyAuditChain::class)->handle();

    expect($stored)->toEqual((object) ['first_bad_id' => $id, 'problem' => 'altered', 'sound' => false])
        ->and($status->problem)->toBe('altered')
        ->and($status->firstBadId)->toBe($id)
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'audit.chain_checked' ORDER BY id DESC LIMIT 1"), true)['sound'])->toBeFalse();
});

it('keeps the anchors that fail, from the database and from the signatures', function () {
    $this->anchor->handle();
    $anchor = DB::selectOne('SELECT id, up_to_event_id FROM audit.chain_anchors');
    ainTamper("UPDATE audit.chain_anchors SET signature = 'forged'");

    $forged = app(VerifyAuditChain::class)->handle();
    ainTamper("UPDATE audit.chain_anchors SET hash = decode(repeat('ab', 32), 'hex')");
    $both = app(VerifyAuditChain::class)->handle();

    expect($forged->anchorProblems)->toBe(["anchor {$anchor->id} (event {$anchor->up_to_event_id}): bad_signature"])
        ->and($both->anchorProblems)->toBe([
            "anchor {$anchor->id} (event {$anchor->up_to_event_id}): hash_mismatch",
            "anchor {$anchor->id} (event {$anchor->up_to_event_id}): bad_signature",
        ])
        ->and($both->problem)->toBeNull()
        ->and($both->isSound())->toBeFalse()
        ->and(DB::scalar('SELECT sound FROM audit.chain_checks WHERE id = ?', [$both->checkId]))->toBeFalse()
        ->and(DB::scalar('SELECT cardinality(anchor_problems) FROM audit.chain_checks WHERE id = ?', [$both->checkId]))->toBe(2);
});

it('refuses statement problems that are not a list of texts', function () {
    expect(ainState('gms_worker', null, 'SELECT * FROM audit.record_chain_check(NULL)'))->toBe('22023')
        ->and(ainState('gms_worker', null, "SELECT * FROM audit.record_chain_check(ARRAY['a', NULL])"))->toBe('22023')
        ->and(ainState('gms_worker', null, "SELECT * FROM audit.record_chain_check(ARRAY['anchor 9 (event 9): bad_signature'])"))->toBe('');
});

it('shows the chain head, the last check, the last anchor and the partitions', function () {
    $show = fn (): array => $this->asRole('gms_staff', $this->auditor->id, fn () => app(ShowAuditIntegrity::class)->handle($this->auditor));
    $before = $show();

    $this->anchor->handle();
    $anchor = DB::selectOne('SELECT id, up_to_event_id, anchored_at FROM audit.chain_anchors');
    ainEvents(1);
    $head = (int) DB::scalar('SELECT last_id FROM audit.chain_head');
    $after = $show();

    expect($before['last_check'])->toBeNull()
        ->and($before['last_anchor'])->toBeNull()
        ->and($before['events_since_anchor'])->toBe($before['last_event_id'])
        ->and($before['partitioned_through'])->toBeGreaterThan((int) date('Y'))
        ->and($after['last_event_id'])->toBe($head)
        ->and($after['last_anchor'])->toBe(['id' => $anchor->id, 'up_to_event_id' => $anchor->up_to_event_id, 'anchored_at' => $anchor->anchored_at])
        ->and($after['events_since_anchor'])->toBe($head - $anchor->up_to_event_id);
});

it('shows who ran the last check and what it found', function () {
    $id = (int) DB::scalar('SELECT max(id) FROM audit.events');
    ainTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$id]);

    $status = $this->asRole('gms_staff', $this->dpo->id, function () {
        app(CheckAuditChainNow::class)->handle($this->dpo);

        return app(ShowAuditIntegrity::class)->handle($this->dpo);
    });
    expect($status['last_check'])->toMatchArray([
        'checked_by' => $this->dpo->id, 'sound' => false, 'problem' => 'altered', 'first_bad_id' => $id, 'anchor_problems' => [],
    ])
        ->and($status['last_check']['up_to_event_id'])->toBe($status['last_event_id'] - 1)
        ->and($status['last_check']['checked_at'])->toBeString();
});

it('keeps checks append-only, for reviewers to read', function () {
    $check = app(VerifyAuditChain::class)->handle()->checkId;

    expect(ainState('gms_staff', $this->auditor, 'SELECT count(*) FROM audit.chain_checks'))->toBe('')
        ->and($this->asRole('gms_staff', $this->auditor->id, fn () => DB::scalar('SELECT count(*) FROM audit.chain_checks')))->toBe(1)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM audit.chain_checks')))->toBe(0)
        ->and(ainState('gms_owner', null, "UPDATE audit.chain_checks SET problem = 'altered', first_bad_id = 1 WHERE id = {$check}"))->toBe('42501')
        ->and(ainState('gms_owner', null, "DELETE FROM audit.chain_checks WHERE id = {$check}"))->toBe('42501')
        ->and(ainState('gms_owner', null, 'TRUNCATE audit.chain_checks'))->toBe('42501')
        ->and(ainState('gms_worker', null, 'INSERT INTO audit.chain_checks (up_to_event_id, events_checked, anchors) VALUES (0, 0, 0)'))->toBe('42501')
        ->and(ainState('gms_staff', $this->auditor, 'INSERT INTO audit.chain_checks (up_to_event_id, events_checked, anchors) VALUES (0, 0, 0)'))->toBe('42501');
});

it('lets each role run only its own entry point', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'audit.record_chain_check(text[])'))->toBe($role === 'gms_worker', $role)
            ->and($can($role, 'audit.check_chain_now(text[])'))->toBe($role === 'gms_staff', $role)
            ->and($can($role, 'audit.integrity_status()'))->toBe($role === 'gms_staff', $role)
            ->and($can($role, 'audit.store_chain_check(uuid, text[])'))->toBeFalse();
    }
});

it('lets the nightly job read the anchors it checks', function () {
    $this->anchor->handle();

    expect($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT count(*) FROM audit.chain_anchors')))->toBe(1)
        ->and($this->asRole('gms_worker', null, fn () => app(VerifyAuditChain::class)->handle()->isSound()))->toBeTrue()
        ->and(ainState('gms_worker', null, "UPDATE audit.chain_anchors SET signature = 'x'"))->toBe('42501')
        ->and(Artisan::call('gms:audit-verify'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM audit.chain_checks'))->toBe(1);
});

it('refuses a check row that could not come from a check', function () {
    $state = function (string $values): string {
        try {
            DB::transaction(fn () => DB::statement("INSERT INTO audit.chain_checks (up_to_event_id, events_checked, first_bad_id, problem, anchors, anchor_problems) VALUES {$values}"));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };

    expect($state("(0, 0, NULL, NULL, 0, '{}')"))->toBe('')
        ->and($state("(-1, 0, NULL, NULL, 0, '{}')"))->toBe('23514')
        ->and($state("(0, -1, NULL, NULL, 0, '{}')"))->toBe('23514')
        ->and($state("(0, 0, 1, 'lost', 0, '{}')"))->toBe('23514')
        ->and($state("(0, 0, NULL, NULL, -1, '{}')"))->toBe('23514')
        ->and($state("(0, 0, NULL, NULL, 0, ARRAY['a', NULL])"))->toBe('23514')
        ->and($state("(0, 0, 1, NULL, 0, '{}')"))->toBe('23514')
        ->and($state("(0, 0, NULL, 'altered', 0, '{}')"))->toBe('23514');
});

it('times each check when it runs and shows the latest check and anchor', function () {
    $first = app(VerifyAuditChain::class)->handle()->checkId;
    $this->anchor->handle();
    ainEvents(1);
    $this->anchor->handle();
    $second = app(VerifyAuditChain::class)->handle()->checkId;
    $anchor = DB::selectOne('SELECT id, up_to_event_id FROM audit.chain_anchors ORDER BY id DESC LIMIT 1');

    $status = $this->asRole('gms_staff', $this->auditor->id, fn () => app(ShowAuditIntegrity::class)->handle($this->auditor));

    expect(DB::scalar('SELECT count(*) FROM audit.chain_anchors'))->toBe(2)
        ->and(DB::scalar('SELECT (SELECT checked_at FROM audit.chain_checks WHERE id = ?) > (SELECT checked_at FROM audit.chain_checks WHERE id = ?)', [$second, $first]))->toBeTrue()
        ->and($status['last_check']['id'])->toBe($second)
        ->and($status['last_anchor']['id'])->toBe($anchor->id)
        ->and($status['events_since_anchor'])->toBe($status['last_event_id'] - $anchor->up_to_event_id);
});

it('lists every failing anchor in anchor order, and counts the events it checked', function () {
    $this->anchor->handle();
    ainEvents(1);
    $this->anchor->handle();
    $anchors = DB::select('SELECT id, up_to_event_id FROM audit.chain_anchors ORDER BY id');
    ainTamper("UPDATE audit.chain_anchors SET hash = decode(repeat('ab', 32), 'hex')");
    $first = (int) DB::scalar('SELECT min(id) FROM audit.events');
    ainTamper("UPDATE audit.events SET data = data || '{\"x\": 1}' WHERE id = ?", [$first]);

    $status = app(VerifyAuditChain::class)->handle();
    $row = DB::selectOne('SELECT up_to_event_id, events_checked FROM audit.chain_checks WHERE id = ?', [$status->checkId]);
    $verified = DB::selectOne('SELECT checked FROM audit.verify()');

    expect(array_slice($status->anchorProblems, 0, 2))->toBe([
        "anchor {$anchors[0]->id} (event {$anchors[0]->up_to_event_id}): hash_mismatch",
        "anchor {$anchors[1]->id} (event {$anchors[1]->up_to_event_id}): hash_mismatch",
    ])
        ->and($row->events_checked)->toBe($verified->checked)
        ->and($row->events_checked)->not->toBe($row->up_to_event_id);
});

it('keeps the nightly check as the system even when a staff id is set', function () {
    $row = $this->asRole('gms_worker', $this->auditor->id, function () {
        $id = app(VerifyAuditChain::class)->handle()->checkId;
        DB::statement('RESET ROLE');

        return DB::selectOne("SELECT c.checked_by, e.actor_kind FROM audit.chain_checks c JOIN audit.events e ON e.subject = 'audit.chain_checks:' || c.id WHERE c.id = ?", [$id]);
    });

    expect($row)->toEqual((object) ['checked_by' => null, 'actor_kind' => 'system']);
});
