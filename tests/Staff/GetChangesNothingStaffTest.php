<?php

use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\DatabaseTestCase;

/*
| A GET on the staff site changes nothing it stores (ASVS V3.5; issue #763;
| Q214). Every GET route of the staff and admin panels is opened by one
| synthetic person who holds a case role and the admin roles, with a real
| case in each route parameter. Afterwards every row of every GMS table,
| read as the owner, is as before, but for the audit events that record a
| look: case.viewed, and auth.access_denied for a page their roles do not
| open. Filament's state changes are Livewire POSTs, outside this test.
*/

/** The audit actions a GET may write: records of a look, never a change. */
const GNS_LOOKS = ['auth.access_denied', 'case.viewed'];

/** The person, with $roles across the region. */
function gnsStaff(array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff everyone.gns', 'email' => 'everyone.gns@gms.invalid']);
    $user->password_hash = 'synthetic-password-gns';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

/**
 * A digest of each GMS table's rows but the audit events and the chain's
 * head, which moves with each event, read as the owner.
 *
 * @return array<string, string>
 */
function gnsDigest(): array
{
    $digests = [];
    $tables = DB::select(
        "SELECT schemaname, tablename FROM pg_tables WHERE schemaname = ANY(?::text[]) AND NOT (schemaname = 'audit' AND (tablename LIKE 'events%' OR tablename = 'chain_head')) ORDER BY 1, 2",
        ['{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).'}'],
    );
    foreach ($tables as $table) {
        $name = DB::getQueryGrammar()->wrapTable("{$table->schemaname}.{$table->tablename}");
        $digests["{$table->schemaname}.{$table->tablename}"] = (string) DB::scalar(
            "SELECT count(*) || ':' || coalesce(encode(sha256(convert_to(string_agg(t::text, '|' ORDER BY t::text), 'UTF8')), 'hex'), '-') FROM {$name} AS t",
        );
    }

    return $digests;
}

/** @return list<string> the actions of the audit events after $lastId, in order */
function gnsAuditActions(int $lastId): array
{
    return array_values(array_unique(array_map(
        fn (object $row): string => $row->action,
        DB::select('SELECT action FROM audit.events WHERE id > ? ORDER BY id', [$lastId]),
    )));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Gns');
    $this->approver = $this->staff('Approver Gns');
    $this->person = gnsStaff(['supervisor', 'intake_clerk', 'president_office_viewer', 'administrator', 'dpo']);
    $this->caseId = $this->case('GMS-GNS-0001', null);
    StaffSession::start(session()->driver());
});

it('changes no stored row on any GET page of either panel, and audits only looks', function () {
    $this->actingAs($this->person);

    $paths = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (in_array('GET', $route->methods(), true) && (str_starts_with($name, 'filament.staff.') || str_starts_with($name, 'filament.admin.'))) {
            $paths[] = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', $this->caseId, $route->uri()), '/');
        }
    }
    expect(count($paths))->toBeGreaterThan(30)
        ->and($paths)->toContain('/', '/admin', '/admin/audit-log');

    $before = gnsDigest();
    $lastId = (int) DB::scalar('SELECT coalesce(max(id), 0) FROM audit.events');
    $statuses = [];
    foreach ($paths as $path) {
        $statuses[$path] = $this->get($path)->getStatusCode();
    }
    DB::statement('RESET ROLE');
    $after = gnsDigest();

    $changed = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
    expect($changed)->toBe([])
        ->and(array_diff(gnsAuditActions($lastId), GNS_LOOKS))->toBe([])
        // The case page opened the real case, and its look was recorded.
        ->and($statuses['/cases/'.$this->caseId])->toBe(200)
        ->and(gnsAuditActions($lastId))->toContain('case.viewed')
        ->and(array_count_values($statuses)[200])->toBeGreaterThan(30);
});

it('sees a change when the person does change a row, so the digest is not blind', function () {
    $before = gnsDigest();

    DB::update('UPDATE access.staff_users SET name = ? WHERE id = ?', ['Staff renamed.gns', $this->person->id]);

    expect(array_keys(array_diff_assoc(gnsDigest(), $before)))->toBe(['access.staff_users']);
});
