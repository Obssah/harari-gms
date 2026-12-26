<?php

use App\Filament\Admin\Pages\HolidayCalendarPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D07 holiday calendar page (issue #414; staff-console-map.md §5, §7),
| over HolidayCalendar (#287). Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic people and holiday keys only.
*/

/** @param  list<string>  $roles */
function hdpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-hdp';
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

/**
 * The titles of every notification sent so far, in order.
 *
 * @return list<string>
 */
function hdpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

function hdpToday(): CarbonImmutable
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->startOfDay();
}

function hdpYear(CarbonImmutable $day): int
{
    return app(EthiopianCalendar::class)->toEthiopian($day)->year;
}

/** @return object{id: string, gregorian_date: ?string, confirmed_by: ?string, entered_by: string, removed_at: ?string} */
function hdpHoliday(string $nameKey): object
{
    DB::statement('RESET ROLE');

    try {
        /** @var object{id: string, gregorian_date: ?string, confirmed_by: ?string, entered_by: string, removed_at: ?string} */
        return DB::selectOne('SELECT id, gregorian_date::text, confirmed_by, entered_by, removed_at FROM sla.holidays WHERE name_key = ?', [$nameKey]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hdp');
    $this->approver = $this->staff('Approver Hdp');
    $this->owner = hdpStaff('owner.hdp@gms.invalid', ['content_owner']);
    $this->second = hdpStaff('second.hdp@gms.invalid', ['content_owner']);
    $this->admin = hdpStaff('admin.hdp@gms.invalid', ['administrator']);
    $this->auditor = hdpStaff('auditor.hdp@gms.invalid', ['auditor']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return HolidayCalendarPage::canAccess();
    })->call($this);

    expect($this->owner->canAccessPanel(Filament::getPanel('admin')))->toBeTrue()
        ->and([$who($this->owner), $who($this->admin), $who($this->auditor)])->toBe([true, false, false]);
});

it('serves the page over HTTP to a content owner, in this Ethiopian year', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->owner)->get('/admin/holidays')->assertOk()
        ->assertSee('Ethiopian year '.hdpYear(hdpToday()).'.')
        ->assertSee('No holidays in this year yet.');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/holidays')->assertForbidden();
});

it('adds a fixed holiday that a second content owner, and not the first, confirms', function () {
    $year = hdpYear(hdpToday());
    $this->actingAs($this->owner);
    Livewire::test(HolidayCalendarPage::class)
        ->callAction('addFixed', data: ['name' => 'meskel', 'month' => 1, 'day' => 17])
        ->assertHasNoActionErrors();
    $meskel = hdpHoliday('sla.holiday.meskel');
    $date = app(EthiopianCalendar::class)->toGregorian($year, 1, 17);

    Livewire::test(HolidayCalendarPage::class)
        ->assertSee('sla.holiday.meskel')
        ->assertSee($date->format('Y-m-d'))
        ->assertSee(app(EthiopianCalendar::class)->formatEthiopian($date))
        ->assertTableActionHidden('move', $meskel->id)
        ->callTableAction('confirm', $meskel->id);
    expect(hdpNotices())->toBe(['Saved', 'Not changed'])
        ->and([$meskel->entered_by, hdpHoliday('sla.holiday.meskel')->confirmed_by])->toBe([$this->owner->id, null]);

    $this->actingAs($this->second);
    Livewire::test(HolidayCalendarPage::class)->callTableAction('confirm', $meskel->id);
    expect(hdpNotices())->toBe(['Saved'])
        ->and(hdpHoliday('sla.holiday.meskel')->confirmed_by)->toBe($this->second->id);
    Livewire::test(HolidayCalendarPage::class)
        ->assertTableActionHidden('confirm', $meskel->id)
        ->assertTableActionVisible('remove', $meskel->id);
});

it('adds, moves and removes a movable holiday', function () {
    $day = hdpToday()->addDays(10);
    $moved = hdpToday()->addDays(12);
    $this->actingAs($this->owner);
    Livewire::test(HolidayCalendarPage::class)
        ->set('year', hdpYear($day))
        ->callAction('addMovable', data: ['name' => 'eid_al_fitr', 'date' => $day->toDateString()])
        ->assertHasNoActionErrors();
    $eid = hdpHoliday('sla.holiday.eid_al_fitr');

    $this->actingAs($this->second);
    Livewire::test(HolidayCalendarPage::class)
        ->set('year', hdpYear($day))
        ->assertTableActionVisible('move', $eid->id)
        ->callTableAction('confirm', $eid->id)
        ->callTableAction('move', $eid->id, ['date' => $moved->toDateString()]);
    expect(hdpNotices())->toBe(['Saved', 'Saved', 'Saved'])
        ->and([hdpHoliday('sla.holiday.eid_al_fitr')->gregorian_date, hdpHoliday('sla.holiday.eid_al_fitr')->confirmed_by])
        ->toBe([$moved->toDateString(), null]);

    Livewire::test(HolidayCalendarPage::class)->set('year', hdpYear($moved))->callTableAction('remove', $eid->id);
    expect(hdpNotices())->toBe(['Saved'])
        ->and(hdpHoliday('sla.holiday.eid_al_fitr')->removed_at)->not->toBeNull();
});

it('shows a holiday that has passed with no actions', function () {
    $past = hdpToday()->subDays(3);
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by) VALUES ('sla.holiday.eid_al_adha', ?, ?, ?)",
        [$past->toDateString(), hdpYear($past), $this->owner->id],
    );
    DB::statement('SET ROLE gms_staff');
    $id = hdpHoliday('sla.holiday.eid_al_adha')->id;
    $this->actingAs($this->second);

    Livewire::test(HolidayCalendarPage::class)
        ->set('year', hdpYear($past))
        ->assertSee('sla.holiday.eid_al_adha')
        ->assertTableActionHidden('confirm', $id)
        ->assertTableActionHidden('move', $id)
        ->assertTableActionHidden('remove', $id);
});

it('keeps the dialog open on a name that is not a key, and refuses a past date', function () {
    $this->actingAs($this->owner);

    Livewire::test(HolidayCalendarPage::class)
        ->callAction('addFixed', data: ['name' => 'Bad Name', 'month' => 1, 'day' => 17])
        ->assertHasActionErrors(['name' => 'regex']);
    Livewire::test(HolidayCalendarPage::class)
        ->callAction('addFixed', data: ['name' => 'x', 'month' => 1, 'day' => 31])
        ->assertHasActionErrors(['day' => 'max']);
    Livewire::test(HolidayCalendarPage::class)
        ->callAction('addMovable', data: ['name' => 'mawlid', 'date' => hdpToday()->subDay()->toDateString()])
        ->assertActionMounted('addMovable');

    expect(hdpNotices())->toBe(['Not changed'])
        ->and(DB::scalar('SELECT count(*) FROM sla.holidays'))->toBe(0);
});

it('steps from year to year, with fixed holidays every year and movable ones in theirs', function () {
    $year = hdpYear(hdpToday());
    $this->actingAs($this->owner);
    $page = Livewire::test(HolidayCalendarPage::class)
        ->callAction('addFixed', data: ['name' => 'genna', 'month' => 4, 'day' => 29])
        ->callAction('addMovable', data: ['name' => 'mawlid', 'date' => hdpToday()->toDateString()]);

    $page->callAction('nextYear')->assertSet('year', $year + 1)
        ->assertSee('Ethiopian year '.($year + 1).'.')
        ->assertSee('sla.holiday.genna')
        ->assertDontSee('sla.holiday.mawlid')
        ->callAction('previousYear')->callAction('previousYear')->assertSet('year', $year - 1);
    Livewire::test(HolidayCalendarPage::class)->set('year', 2000)->assertActionHidden('previousYear')->assertActionVisible('nextYear');
    Livewire::test(HolidayCalendarPage::class)->set('year', 2100)->assertActionHidden('nextYear');
});

it('names a holiday in English once the language file has its key, and keeps the key (D07, issue #1237)', function () {
    Lang::addLines(['sla.holiday.synthetic_feast' => 'Synthetic Feast'], 'en');
    $this->actingAs($this->owner);

    $page = Livewire::test(HolidayCalendarPage::class)
        ->callAction('addFixed', data: ['name' => 'synthetic_feast', 'month' => 1, 'day' => 17])
        ->callAction('addFixed', data: ['name' => 'synthetic_unnamed', 'month' => 1, 'day' => 18])
        ->assertHasNoActionErrors();

    $names = array_column($page->instance()->rows(), 'name', 'name_key');
    expect($names)->toBe(['sla.holiday.synthetic_feast' => 'Synthetic Feast', 'sla.holiday.synthetic_unnamed' => null]);
    $page->assertSeeInOrder(['Holiday', 'Name key', 'Synthetic Feast', 'sla.holiday.synthetic_feast', 'No English name in the language file yet', 'sla.holiday.synthetic_unnamed']);
});
