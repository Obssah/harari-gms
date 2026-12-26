<?php

use App\Filament\Admin\Pages\GeographyPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D02 geography page (issue #426), over Geography (#291). Fixtures by
| the test superuser; the site itself as gms_staff. Synthetic places only
| (A08).
*/

/** @param  list<string>  $roles */
function gypStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-gyp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** @return list<string> the titles of every notification sent so far */
function gypNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** @return ?array<string, mixed> the woreda ($woredaId null) or that woreda's kebele with $code, as stored */
function gypRow(string $code, ?string $woredaId = null): ?array
{
    DB::statement('RESET ROLE');
    try {
        $row = $woredaId === null
            ? DB::selectOne('SELECT code, name, kind, active FROM directory.woredas WHERE code = ?', [$code])
            : DB::selectOne('SELECT code, name, active FROM directory.kebeles WHERE woreda_id = ? AND code = ?', [$woredaId, $code]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return $row === null ? null : (array) $row;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Gyp');
    $this->approver = $this->staff('Approver Gyp');
    $this->owner = gypStaff('owner.gyp@gms.invalid', ['content_owner']);
    $this->admin = gypStaff('admin.gyp@gms.invalid', ['administrator']);
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-GYP', 'Synthetic woreda Gyp', 'urban') RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-GYP-01', 'Synthetic kebele one') RETURNING id", [$this->woreda]);
    DB::insert("INSERT INTO directory.kebeles (woreda_id, code, name, active) VALUES (?, 'K-GYP-02', 'Synthetic kebele two', false)", [$this->woreda]);
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.woredas', ?, 'name', 'om', 'Synthetic om name', 'Synthetic woreda Gyp', 'approved', ?, ?, now())",
        [$this->woreda, $this->granter, $this->approver],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return GeographyPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('serves the woredas with their active kebeles and translations', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->owner)->get('/admin/geography')->assertOk()
        ->assertSee('W-GYP')
        ->assertSee('Synthetic woreda Gyp')
        ->assertSee('Urban')
        ->assertSee('1 of 2 active')
        ->assertSee('om: name')
        ->assertSee('am: none')
        ->assertDontSee('K-GYP-01');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/geography')->assertForbidden();
});

it('adds a woreda, and keeps what was typed when the code is taken', function () {
    $this->actingAs($this->owner);

    Livewire::test(GeographyPage::class)
        ->callAction('addWoreda', data: ['code' => 'W-GYP-B', 'name' => '  Synthetic rural woreda  ', 'kind' => 'rural'])
        ->assertHasNoActionErrors();
    Livewire::test(GeographyPage::class)
        ->callAction('addWoreda', data: ['code' => 'W-GYP', 'name' => 'Synthetic other', 'kind' => 'urban'])
        ->assertActionDataSet(['code' => 'W-GYP', 'name' => 'Synthetic other']);

    expect(gypNotices())->toBe(['Saved', 'Not changed'])
        ->and(gypRow('W-GYP-B'))->toBe(['code' => 'W-GYP-B', 'name' => 'Synthetic rural woreda', 'kind' => 'rural', 'active' => true])
        ->and(gypRow('W-GYP')['name'])->toBe('Synthetic woreda Gyp');
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(GeographyPage::class)
        ->callAction('addWoreda', data: ['code' => '9-GYP', 'name' => 'X', 'kind' => 'suburban'])
        ->assertHasActionErrors(['code' => 'regex', 'name' => 'min', 'kind' => 'in']);

    expect(gypNotices())->toBe([])
        ->and(gypRow('9-GYP'))->toBeNull();
});

it('edits a woreda, sending only what changed', function () {
    $this->actingAs($this->owner);

    Livewire::test(GeographyPage::class)
        ->mountTableAction('edit', $this->woreda)
        ->assertTableActionDataSet(['name' => 'Synthetic woreda Gyp', 'kind' => 'urban', 'active' => true])
        ->callMountedTableAction();
    Livewire::test(GeographyPage::class)
        ->callTableAction('edit', $this->woreda, ['kind' => 'rural', 'active' => false])
        ->assertHasNoTableActionErrors();

    expect(gypNotices())->toBe(['Nothing changed', 'Saved'])
        ->and(gypRow('W-GYP'))->toBe(['code' => 'W-GYP', 'name' => 'Synthetic woreda Gyp', 'kind' => 'rural', 'active' => false]);
    Livewire::test(GeographyPage::class)->assertSee('Not active')->assertSee('Rural')->assertSee('om: name')->assertActionHidden('back');
});

it('opens a woreda\'s kebeles, adds and edits one there, and goes back', function () {
    $this->actingAs($this->owner);

    $page = Livewire::test(GeographyPage::class)
        ->callTableAction('kebeles', $this->woreda)
        ->assertSet('woreda', $this->woreda)
        ->assertSee('Kebeles of W-GYP · Synthetic woreda Gyp')
        ->assertSee('K-GYP-01')
        ->assertSee('K-GYP-02')
        ->assertActionHidden('addWoreda')
        ->assertActionVisible('back')
        ->assertTableActionHidden('kebeles', $this->kebele);
    $page->callAction('addKebele', data: ['code' => 'K-GYP-03', 'name' => 'Synthetic kebele three'])
        ->assertHasNoActionErrors();
    $page->mountTableAction('edit', $this->kebele)
        ->assertTableActionDataSet(['name' => 'Synthetic kebele one', 'active' => true])
        ->setTableActionData(['name' => 'Synthetic kebele first', 'active' => false])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    $page->callAction('back')
        ->assertSet('woreda', null)
        ->assertSee('W-GYP')
        ->assertActionVisible('addWoreda');

    expect(gypNotices())->toBe(['Saved', 'Saved'])
        ->and(gypRow('K-GYP-03', $this->woreda))->toBe(['code' => 'K-GYP-03', 'name' => 'Synthetic kebele three', 'active' => true])
        ->and(gypRow('K-GYP-01', $this->woreda))->toBe(['code' => 'K-GYP-01', 'name' => 'Synthetic kebele first', 'active' => false])
        ->and(gypRow('W-GYP')['kind'])->toBe('urban');
});

it('never lets the browser choose the woreda, and ignores one that does not exist', function () {
    $this->actingAs($this->owner);

    expect(fn () => Livewire::test(GeographyPage::class)->set('woreda', $this->woreda))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    Livewire::test(GeographyPage::class)
        ->call('openWoreda', '00000000-0000-7000-8000-000000000000')
        ->assertSet('woreda', null)
        ->assertSee('W-GYP');
});

it('shows each place\'s approved name in each language, and none of an older English (D02, issue #1237)', function () {
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.woredas', ?, 'name', 'am', 'Synthetic am name', 'An older name', 'approved', ?, ?, now()),
                ('directory.kebeles', ?, 'name', 'har', 'Synthetic har name', 'Synthetic kebele one', 'approved', ?, ?, now())",
        [$this->woreda, $this->granter, $this->approver, $this->kebele, $this->granter, $this->approver],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->owner);

    $page = Livewire::test(GeographyPage::class)
        ->assertSeeInOrder(['ሐረሪ', 'Afaan Oromoo', 'አማርኛ', 'W-GYP', 'Not translated yet', 'Synthetic om name', 'Not translated yet']);
    expect($page->instance()->rows()[$this->woreda])->toMatchArray(['name_har' => null, 'name_om' => 'Synthetic om name', 'name_am' => null]);

    $page->call('openWoreda', $this->woreda);
    expect($page->instance()->rows()[$this->kebele])->toMatchArray(['name_har' => 'Synthetic har name', 'name_om' => null, 'name_am' => null]);
});
