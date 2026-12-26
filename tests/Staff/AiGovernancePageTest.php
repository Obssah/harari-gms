<?php

use App\Filament\Admin\Pages\AiGovernancePage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D15 AI governance page (issue #442; Q111), over AiGovernance::rates
| (#301). Synthetic cases and suggestions by the test superuser; no model
| runs. The site itself as gms_staff.
*/

const AIG_HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function aigStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-aig';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/** A suggestion $ago old in $locale, decided as $decision (null for still open). */
function aigSuggestion(string $capability, string $locale, ?string $decision, string $ago = '1 hour'): void
{
    DB::insert(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output, created_at, decision, decided_by, decided_at)
         VALUES (?, ?, ?, 'synthetic-e5', 'v1', ?, '{}', now() - ?::interval, ?, ?, CASE WHEN ?::text IS NULL THEN NULL ELSE now() END)",
        [test()->case, $capability, $locale, AIG_HASH, $ago, $decision, in_array($decision, ['accepted', 'rejected'], true) ? test()->granter : null, $decision],
    );
}

/** @return list<string> the titles and bodies of every notification sent so far */
function aigNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

function aigDay(int $daysAgo): string
{
    return CarbonImmutable::now(AiGovernancePage::TIMEZONE)->subDays($daysAgo)->format('Y-m-d');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Aig');
    $this->approver = $this->staff('Approver Aig');
    $this->admin = aigStaff('admin.aig@gms.invalid', 'administrator');
    $this->dpo = aigStaff('dpo.aig@gms.invalid', 'dpo');
    $this->auditor = aigStaff('auditor.aig@gms.invalid', 'auditor');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AIG', 'Synthetic office AIG') RETURNING id");
    $this->case = $this->case('HR-2026-AIG01', $office);
    foreach (['accepted', 'accepted', 'accepted', 'rejected', null] as $decision) {
        aigSuggestion('category', 'am', $decision);
    }
    aigSuggestion('category', 'om', null);
    aigSuggestion('duplicate', 'am', 'ignored', '100 days');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets an administrator or the DPO open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return AiGovernancePage::canAccess();
    })->call($this);

    expect([$who($this->admin), $who($this->dpo), $who($this->auditor)])->toBe([true, true, false]);
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/admin/ai-governance')->assertForbidden();
});

it('shows the last 90 days per capability and language, with the acceptance rate', function () {
    $this->actingAs($this->dpo);

    $page = Livewire::test(AiGovernancePage::class)
        ->assertSet('from', aigDay(89))
        ->assertSet('to', aigDay(0))
        ->assertSee('Suggestions made from '.aigDay(89).' to '.aigDay(0).', both days included.')
        ->assertSeeInOrder(['category', 'om', '1', '0', '0', '0', '1', '—', 'category', 'am', '5', '3', '1', '0', '1', '75.0%']);
    $rows = $page->instance()->rows();

    expect(array_slice(array_keys($rows), 0, 5))->toBe(['category:har', 'category:om', 'category:am', 'category:en', 'office:har'])
        ->and($rows)->toHaveCount(30)
        ->and($rows['category:am'])->toBe([
            'capability' => 'category', 'locale' => 'am', 'suggestions' => 5, 'accepted' => 3, 'rejected' => 1, 'ignored' => 0, 'open' => 1, 'acceptance_rate' => 0.75, 'rate_text' => '75.0%',
        ])
        ->and($rows['category:om']['rate_text'])->toBeNull()
        ->and($rows['duplicate:am']['suggestions'])->toBe(0);
});

it('rounds the rate to one decimal place', function () {
    DB::statement('RESET ROLE');
    aigSuggestion('office', 'en', 'accepted');
    aigSuggestion('office', 'en', 'accepted');
    aigSuggestion('office', 'en', 'rejected');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->admin);

    expect(Livewire::test(AiGovernancePage::class)->instance()->rows()['office:en']['rate_text'])->toBe('66.7%');
});

it('changes the period, and counts what was made in it', function () {
    $this->actingAs($this->admin);

    $page = Livewire::test(AiGovernancePage::class)
        ->mountAction('period')
        ->assertActionDataSet(['from' => aigDay(89), 'to' => aigDay(0)])
        ->setActionData(['from' => aigDay(120), 'to' => aigDay(95)])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSet('from', aigDay(120))
        ->assertSet('to', aigDay(95))
        ->assertDontSee('75.0%');
    $rows = $page->instance()->rows();

    expect($rows['duplicate:am'])->toMatchArray(['suggestions' => 1, 'ignored' => 1])
        ->and($rows['category:am']['suggestions'])->toBe(0)
        ->and(aigNotices())->toBe([]);
});

it('takes a period of at most a year, and keeps the period it had', function () {
    $this->actingAs($this->admin);

    Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => aigDay(365), 'to' => aigDay(0)])
        ->assertHasNoActionErrors()
        ->assertSet('from', aigDay(365));
    Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => aigDay(366), 'to' => aigDay(0)])
        ->assertActionHalted('period')
        ->assertSet('from', aigDay(89))
        ->assertSet('to', aigDay(0));
    Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => aigDay(1), 'to' => aigDay(2)])
        ->assertHasActionErrors(['to' => 'after_or_equal'])
        ->assertSet('from', aigDay(89));
    Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => null, 'to' => aigDay(0)])
        ->assertHasActionErrors(['from' => 'required']);
    Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => aigDay(0), 'to' => null])
        ->assertHasActionErrors(['to' => 'required']);

    expect(aigNotices())->toBe(['Not changed The period is a start before an end, at most a year apart.']);
});

it('takes one day as a period', function () {
    $this->actingAs($this->admin);

    // The day of the suggestions, made an hour ago: in the first hour after midnight in Addis Ababa, yesterday.
    $day = CarbonImmutable::now(AiGovernancePage::TIMEZONE)->subHour()->format('Y-m-d');
    $page = Livewire::test(AiGovernancePage::class)
        ->callAction('period', ['from' => $day, 'to' => $day])
        ->assertSet('from', $day);

    expect($page->instance()->rows()['category:am']['suggestions'])->toBe(5);
});

it('reads a period as whole days in Addis Ababa', function () {
    [$start, $end] = AiGovernancePage::bounds('2026-01-01', '2026-01-31');

    expect($start->toIso8601ZuluString())->toBe('2025-12-31T21:00:00Z')
        ->and($end->toIso8601ZuluString())->toBe('2026-01-31T21:00:00Z')
        ->and(fn () => AiGovernancePage::bounds('2026-02-30', '2026-03-01'))->toThrow(InvalidArgumentException::class, 'A period is two dates.')
        ->and(fn () => AiGovernancePage::bounds('2026-01-01', '2026-1-31'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiGovernancePage::bounds('', '2026-01-31'))->toThrow(InvalidArgumentException::class);
});

it('shows a tile per capability and the acceptance by language, as the prototype\'s D15 (issue #1227)', function () {
    $this->actingAs($this->dpo);

    $page = Livewire::test(AiGovernancePage::class);
    $overview = AiGovernancePage::overview($page->instance()->rows());
    $capabilities = array_column($overview['capabilities'], null, 'capability');
    $languages = array_column($overview['languages'], null, 'locale');

    expect($capabilities['category'])->toBe(['capability' => 'category', 'suggestions' => 6, 'decided' => 4, 'percent' => 75])
        ->and($capabilities['duplicate'])->toBe(['capability' => 'duplicate', 'suggestions' => 0, 'decided' => 0, 'percent' => null])
        ->and(array_keys($languages))->toBe(['har', 'om', 'am', 'en'])
        ->and($languages['am'])->toBe(['locale' => 'am', 'language' => 'አማርኛ', 'decided' => 4, 'percent' => 75, 'low' => false])
        ->and($languages['om'])->toBe(['locale' => 'om', 'language' => 'Afaan Oromoo', 'decided' => 0, 'percent' => null, 'low' => false]);

    $page->assertSeeInOrder(['category', '75%', '4 decided of 6 suggestions', 'Acceptance by language', 'Afaan Oromoo', 'Nothing decided yet', 'አማርኛ', '75%'])
        ->assertDontSee('· low');

    $row = fn (string $locale, int $accepted, int $rejected): array => ['capability' => 'category', 'locale' => $locale, 'suggestions' => $accepted + $rejected, 'accepted' => $accepted, 'rejected' => $rejected, 'ignored' => 0, 'open' => 0, 'acceptance_rate' => null];
    expect(AiGovernancePage::overview([$row('har', 2, 3), $row('en', 7, 3)])['languages'])->toBe([
        ['locale' => 'har', 'language' => 'ሐረሪ', 'decided' => 5, 'percent' => 40, 'low' => true],
        ['locale' => 'en', 'language' => 'English', 'decided' => 10, 'percent' => 70, 'low' => false],
    ])->and(AiGovernancePage::overview([]))->toBe(['capabilities' => [], 'languages' => []]);
});
