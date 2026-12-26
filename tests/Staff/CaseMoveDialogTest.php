<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The transfer and escalate dialog as one (screen C07; issue #1186): the
| switch between the two, the escalation ladder with the case's level
| marked, and what happens to the deadline and the citizen. Fixtures by the
| test superuser; the site as gms_staff, so RLS and the rules apply.
| Synthetic staff, offices and cases only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function mvdStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-mvd';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case under investigation in $office, accepted by $officer, at $level. */
function mvdCase(string $reference, string $office, StaffUser $officer, int $level = 0): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );
    if ($level > 0) {
        DB::update('UPDATE cases.cases SET escalation_level = ? WHERE id = ?', [$level, $id]);
    }

    return $id;
}

/**
 * What the $name dialog adds around its form, as the person opens it: the
 * part above the form and the part below it, without Livewire's morph
 * markers.
 *
 * @return array{0: string, 1: string}
 */
function mvdParts(Testable $page, string $name): array
{
    $action = $page->instance()->getAction($name, isMounting: false);
    expect($action)->toBeInstanceOf(Action::class);
    $render = fn (mixed $view): string => str_replace(
        ['<!--[if BLOCK]><![endif]-->', '<!--[if ENDBLOCK]><![endif]-->'],
        '',
        html_entity_decode($view instanceof View ? $view->render() : '', ENT_QUOTES),
    );

    return [$render($action?->getModalContent()), $render($action?->getModalContentFooter())];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Mvd');
    $this->approver = $this->staff('Approver Mvd');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-MVD-A', 'Synthetic Office Mvd A') RETURNING id");
    DB::insert("INSERT INTO directory.offices (code, name) VALUES ('OFF-MVD-B', 'Synthetic Office Mvd B')");
    $this->officer = mvdStaff('officer.mvd@gms.invalid', 'case_officer', $this->office);

    $this->case = mvdCase('GMS-2019-118601', $this->office, $this->officer);
    $this->raised = mvdCase('GMS-2019-118602', $this->office, $this->officer, 2);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the switch, the ladder at the case\'s level and what a transfer does', function () {
    $this->actingAs($this->officer);
    $move = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->move('transfer_case');

    expect($move['choices'])->toBe([
        ['name' => 'transfer_case', 'label' => 'Transfer to another office', 'current' => true],
        ['name' => 'escalate', 'label' => 'Escalate', 'current' => false],
    ])
        ->and(array_column($move['ladder'], 'label'))->toBe(['Officer', 'Supervisor', 'Office head', 'President\'s Office'])
        ->and(array_column($move['ladder'], 'now'))->toBe([true, false, false, false])
        ->and($move['note'])->toContain('The deadline keeps running')->toContain('"Being looked into"');
});

it('shows the switch above the form and the ladder below it in the transfer dialog', function () {
    $this->actingAs($this->officer);
    [$above, $below] = mvdParts(Livewire::test(CasePage::class, ['case' => $this->case])->mountAction('transfer_case'), 'transfer_case');

    expect($above)->toContain('role="group" aria-label="Transfer or escalate"')
        ->toContain('aria-pressed="true">Transfer to another office</button>')
        ->toContain("aria-pressed=\"false\" wire:click=\"replaceMountedAction('escalate')\">Escalate</button>")
        ->not->toContain('Escalation ladder');
    expect($below)->toContain('The deadline keeps running: the receiving office sees the time already used.')
        ->toContain('Escalation ladder')
        ->toContain('aria-current="step"><span class="console-case-ladder-name"><span class="console-case-ladder-level">L0</span> Officer<span class="console-case-ladder-mark">now</span></span></li>')
        ->toContain('aria-current="false"><span class="console-case-ladder-name"><span class="console-case-ladder-level">L1</span> Supervisor</span></li>')
        ->not->toContain('console-case-move-switch');
});

it('swaps one dialog for the other with the switch', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('transfer_case')
        ->call('replaceMountedAction', 'escalate')
        ->assertActionMounted('escalate');

    expect(mvdParts($page, 'escalate')[0])->toContain('aria-pressed="true">Escalate</button>');
    expect(mvdParts($page, 'escalate')[1])->toContain('The citizen is not told.');
    $page->call('replaceMountedAction', 'transfer_case')->assertActionMounted('transfer_case');
});

it('marks the level the case has reached', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->raised]);

    expect(array_column($page->instance()->move('escalate')['ladder'], 'now'))->toBe([false, false, true, false])
        ->and($page->instance()->move('escalate')['note'])->toContain('The citizen is not told.');
    expect(mvdParts($page->mountAction('escalate'), 'escalate')[1])->toContain('aria-current="step"><span class="console-case-ladder-name"><span class="console-case-ladder-level">L2</span> Office head');
});

it('has no switch when the person may only escalate', function () {
    $this->actingAs($this->officer);
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'awaiting_citizen' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET ROLE gms_staff');
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    expect(array_column($page->instance()->move('escalate')['choices'], 'name'))->toBe(['escalate']);
    [$above, $below] = mvdParts($page->mountAction('escalate'), 'escalate');
    expect(trim($above))->toBe('')
        ->and($below)->toContain('Escalation ladder');
});
