<?php

use App\Filament\Admin\Pages\RootCausesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The root-cause list page in the admin panel (issue #522; C16; Q114),
| over RootCauseList (#307). Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic root causes only.
*/

function arcStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-arc';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/** @return list<string> the titles of every notification sent so far */
function arcNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** @return ?array{kind: string, label: string, active: bool} the root cause with $code, as stored */
function arcRow(string $code): ?array
{
    DB::statement('RESET ROLE');
    try {
        $row = DB::selectOne('SELECT kind, label, active FROM config.root_causes WHERE code = ?', [$code]);

        return $row === null ? null : ['kind' => $row->kind, 'label' => $row->label, 'active' => $row->active];
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Arc');
    $this->approver = $this->staff('Approver Arc');
    $this->owner = arcStaff('owner.arc@gms.invalid', 'content_owner');
    $this->admin = arcStaff('admin.arc@gms.invalid', 'administrator');
    DB::insert("INSERT INTO config.root_causes (code, kind, label, active) VALUES
        ('arc_late', 'service', 'Synthetic: a late service arc', true),
        ('arc_old', 'law', 'Synthetic: a retired cause arc', false)");
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return RootCausesPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->owner)->get('/admin/root-causes')->assertOk()
        ->assertSee('Root causes')
        ->assertSee('arc_late')
        ->assertSee('Synthetic: a late service arc');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/root-causes')->assertForbidden();
});

it('lists active root causes first, with their kind', function () {
    $this->actingAs($this->owner);

    $page = Livewire::test(RootCausesPage::class)
        ->assertSeeInOrder(['arc_late', 'Service', 'Synthetic: a late service arc', 'Active'])
        ->assertSeeInOrder(['arc_old', 'Law', 'Synthetic: a retired cause arc', 'Retired'])
        ->instance();
    $codes = array_keys($page->rows());
    expect(array_search('arc_late', $codes, true))->toBeLessThan(array_search('arc_old', $codes, true))
        ->and($page->rows()['arc_old'])->toBe(['code' => 'arc_old', 'kind' => 'law', 'label' => 'Synthetic: a retired cause arc', 'active' => false]);
});

it('adds a root cause, and keeps what was typed when the code is taken', function () {
    $this->actingAs($this->owner);

    Livewire::test(RootCausesPage::class)
        ->assertActionExists('add', fn (Action $a): bool => $a->getModalDescription() === 'The code never changes once it is saved, and a root cause is never deleted: retire it instead.')
        ->callAction('add', data: ['code' => 'arc_fees', 'kind' => 'regulation', 'label' => '  Synthetic: unclear fees arc  '])
        ->assertHasNoActionErrors()
        ->assertSee('arc_fees');
    Livewire::test(RootCausesPage::class)
        ->callAction('add', data: ['code' => 'arc_late', 'kind' => 'other', 'label' => 'Synthetic: another arc'])
        ->assertActionDataSet(['code' => 'arc_late', 'label' => 'Synthetic: another arc']);

    expect(arcNotices())->toBe(['Saved', 'Not changed'])
        ->and(arcRow('arc_fees'))->toBe(['kind' => 'regulation', 'label' => 'Synthetic: unclear fees arc', 'active' => true])
        ->and(arcRow('arc_late')['kind'])->toBe('service');
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(RootCausesPage::class)
        ->callAction('add', data: ['code' => '9Bad-code', 'kind' => 'weather', 'label' => 'ab'])
        ->assertHasActionErrors(['code' => 'regex', 'kind' => 'in', 'label' => 'min']);
    Livewire::test(RootCausesPage::class)
        ->callAction('add', data: ['code' => 'a'.str_repeat('b', 64), 'kind' => '', 'label' => str_repeat('l', 201)])
        ->assertHasActionErrors(['code' => 'max', 'kind' => 'required', 'label' => 'max']);
    Livewire::test(RootCausesPage::class)
        ->callAction('add', data: ['code' => '', 'kind' => 'law', 'label' => ''])
        ->assertHasActionErrors(['code' => 'required', 'label' => 'required']);
    foreach (['9late', 'late-service', '_late'] as $code) {
        Livewire::test(RootCausesPage::class)
            ->callAction('add', data: ['code' => $code, 'kind' => 'law', 'label' => 'Synthetic: a cause arc'])
            ->assertHasActionErrors(['code' => 'regex']);
    }

    expect(arcNotices())->toBe([])
        ->and(arcRow('9Bad-code'))->toBeNull();
});

it('edits only what changed, retires and brings back, and says when nothing did', function () {
    $this->actingAs($this->owner);

    Livewire::test(RootCausesPage::class)
        ->assertTableActionExists('edit', fn (Action $a): bool => $a->getModalDescription() === 'A changed label shows on every case tagged with the root cause. A retired root cause is no longer offered, and cases keep it.', 'arc_late')
        ->mountTableAction('edit', 'arc_late')
        ->assertTableActionDataSet(['kind' => 'service', 'label' => 'Synthetic: a late service arc', 'active' => true])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    Livewire::test(RootCausesPage::class)
        ->callTableAction('edit', 'arc_late', ['label' => '  Synthetic: a late service arc  '])
        ->assertHasNoTableActionErrors();
    Livewire::test(RootCausesPage::class)
        ->callTableAction('edit', 'arc_late', ['kind' => 'conduct', 'active' => false])
        ->assertHasNoTableActionErrors()
        ->assertSeeInOrder(['arc_late', 'Staff conduct', 'Synthetic: a late service arc', 'Retired']);
    expect(arcRow('arc_late'))->toBe(['kind' => 'conduct', 'label' => 'Synthetic: a late service arc', 'active' => false]);

    Livewire::test(RootCausesPage::class)
        ->callTableAction('edit', 'arc_old', ['label' => ' Synthetic: a cause back again arc ', 'active' => true])
        ->assertHasNoTableActionErrors();
    Livewire::test(RootCausesPage::class)
        ->callTableAction('edit', 'arc_old', ['label' => 'ab', 'kind' => ''])
        ->assertHasTableActionErrors(['label' => 'min', 'kind' => 'required']);

    expect(arcNotices())->toBe(['Nothing changed', 'Nothing changed', 'Saved', 'Saved'])
        ->and(arcRow('arc_old'))->toBe(['kind' => 'law', 'label' => 'Synthetic: a cause back again arc', 'active' => true]);
});
