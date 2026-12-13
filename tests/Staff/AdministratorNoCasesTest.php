<?php

use App\Actions\Intake\RegisterCase;
use App\Actions\Letters\IssueLetters;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\QueuesPage;
use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The administrator sees no case (staff-console-map.md §8 item 5; issue
| #584; data-model.md §5.2; ADR-0022). An administrator holds no case
| role, so every page of both panels shows them no case, the case page
| answers 403, and RLS gives them no row of the case in any table that
| holds one. A supervisor across the region is the control: the same
| checks find the case for them, so each one could fail. Synthetic staff
| and cases only.
*/

/** A member of staff who can sign in, with $role across the region and the case scope it gives. */
function ancStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-anc';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );
    // The case scope follows the roles in force, as a granted role's would (Q92).
    DB::select('SELECT access.refresh_staff_scopes(?)', [$user->id]);

    return $user->refresh();
}

/**
 * Every table that holds a case_id and that gms_staff may read, as
 * "schema.table", sorted.
 *
 * @return list<string>
 */
function ancCaseTables(): array
{
    return array_map(fn (object $row): string => $row->name, DB::select(
        "SELECT c.table_schema || '.' || c.table_name AS name
           FROM information_schema.columns c
           JOIN information_schema.tables t USING (table_schema, table_name)
          WHERE c.column_name = 'case_id' AND t.table_type = 'BASE TABLE'
            AND has_table_privilege('gms_staff', quote_ident(c.table_schema) || '.' || quote_ident(c.table_name), 'SELECT')
          ORDER BY 1",
    ));
}

/**
 * The rows of $case in each table, counted as gms_staff for $staffId, or as
 * the test superuser for null. Tables with none are left out.
 *
 * @param  list<string>  $tables
 * @return array<string, int>
 */
function ancCounts(array $tables, string $case, ?string $staffId): array
{
    $count = function () use ($tables, $case): array {
        $counts = [];
        foreach ($tables as $table) {
            $rows = (int) DB::scalar("SELECT count(*) FROM {$table} WHERE case_id = ?", [$case]);
            if ($rows > 0) {
                $counts[$table] = $rows;
            }
        }

        return $counts;
    };

    if ($staffId === null) {
        return $count();
    }
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);

        return $count();
    } finally {
        DB::rollBack();
    }
}

/**
 * Every GET route of the staff and admin panels, with the case's id for
 * {case} and a dummy value for any other parameter.
 *
 * @return list<string>
 */
function ancPanelPaths(string $case): array
{
    $paths = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! in_array('GET', $route->methods(), true) || ! (str_starts_with($name, 'filament.staff.') || str_starts_with($name, 'filament.admin.'))) {
            continue;
        }
        $uri = str_replace('{case}', $case, $route->uri());
        $paths[] = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', 'x', $uri), '/');
    }

    return $paths;
}

beforeEach(function () {
    config(['gms.citizen_host' => 'gms.example.et']);
    $this->granter = $this->staff('Granter Anc');
    $this->approver = $this->staff('Approver Anc');
    $this->admin = ancStaff('admin.anc@gms.invalid', 'administrator');
    $this->supervisor = ancStaff('supervisor.anc@gms.invalid', 'supervisor');
    $this->officer = ancStaff('officer.anc@gms.invalid', 'case_officer');

    // A case from the citizen site, held by the officer, with a note, an
    // escalation alert to the administrator and the supervisor, an AI suggestion and its letter.
    $this->case = app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'en', description: 'Synthetic complaint about a water office.', descriptionLanguage: 'en'),
        '492107',
    )->caseId;
    $this->reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$this->case]);
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ANC-A', 'Synthetic Office Anc') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);
    DB::insert("INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language) VALUES (?, ?, 'case_officer', 'Synthetic note Anc.', 'en')", [$this->case, $this->officer->id]);
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - interval '1 hour') RETURNING id",
        [$this->case],
    );
    foreach ([$this->admin, $this->supervisor] as $alerted) {
        DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $alerted->id]);
    }
    DB::insert(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output)
         VALUES (?, 'category', 'en', 'synthetic-e5', '2026.1', ?, '{\"category\": \"water\"}'::jsonb)",
        [$this->case, str_repeat('b2', 32)],
    );
    foreach (["state = 'awaiting_citizen'", "state = 'closed', closure_reason = 'no_response', closed_at = clock_timestamp()"] as $set) {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set}, state_changed_at = clock_timestamp() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    }
    app(IssueLetters::class)->handle();

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('gives the administrator no row of the case in any table, where the supervisor finds it', function () {
    $tables = ancCaseTables();
    expect($tables)->toContain('cases.internal_notes', 'ai.suggestions', 'audit.events', 'evidence.evidence_items', 'messaging.messages');

    $stored = ancCounts($tables, $this->case, null);
    $supervisor = ancCounts($tables, $this->case, $this->supervisor->id);

    // The fixture fills these tables, and the supervisor reads each of them.
    $filled = ['ai.suggestions', 'audit.events', 'cases.assignments', 'cases.internal_notes', 'cases.letters', 'sla.case_clocks', 'sla.escalation_events'];
    expect(array_keys($stored))->toBe($filled)
        ->and(array_keys($supervisor))->toBe($filled);

    // The role gives no case scope, so the administrator has none.
    expect(DB::scalar("SELECT gives_case_scope FROM access.role_catalogue WHERE role = 'administrator'"))->toBeFalse()
        ->and(DB::scalar('SELECT count(*) FROM access.staff_scopes WHERE staff_user_id = ?', [$this->admin->id]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM access.staff_scopes WHERE staff_user_id = ?', [$this->supervisor->id]))->toBe(1);

    expect(ancCounts($tables, $this->case, $this->admin->id))->toBe([])
        ->and($this->visibleTo($this->admin->id))->toBe([])
        ->and($this->visibleTo($this->supervisor->id))->toBe([$this->reference]);
});

it('keeps the case pages from the administrator, and shows them no case among their notifications', function () {
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->supervisor);
    expect(MyWorkPage::canAccess())->toBeTrue()
        ->and(Livewire::test(SearchPage::class)->searchTable($this->reference)->instance()->getTableRecords())->toHaveCount(1);
    Livewire::test(NotificationsPage::class)->assertSee($this->reference);

    $this->actingAs($this->admin);
    expect([MyWorkPage::canAccess(), QueuesPage::canAccess(), SearchPage::canAccess(), CasePage::canAccess()])->toBe([false, false, false, false]);
    // The ladder alerted them too, yet the centre leaves the case out.
    $centre = Livewire::test(NotificationsPage::class)
        ->assertDontSee($this->reference)
        ->assertSee('Nothing for you now.')
        ->instance()->centre();
    // Only the system alert administrators get is left.
    expect($centre['items'])->toBe([])
        ->and($centre['unread'])->toBe(count($centre['alerts']));
});

it('answers 403 to the administrator for the case page, and no page of either panel names the case', function () {
    $paths = ancPanelPaths($this->case);
    expect($paths)->toContain('/cases/'.$this->case, '/', '/notifications', '/admin');

    StaffSession::start(session()->driver());
    $this->actingAs($this->admin);

    $this->get('/cases/'.$this->case)->assertForbidden()->assertDontSee($this->reference);

    $named = [];
    foreach ($paths as $path) {
        $response = $this->get($path);
        if (str_contains((string) $response->getContent(), $this->reference) || str_contains((string) $response->getContent(), $this->case) && $path !== '/cases/'.$this->case) {
            $named[] = "{$path} {$response->getStatusCode()}";
        }
    }

    expect($named)->toBe([]);
});

it('lets the supervisor open the same case page, so the 403 is about the role', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->supervisor)->get('/cases/'.$this->case)->assertOk()->assertSee($this->reference);
});
