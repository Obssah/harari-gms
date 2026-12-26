<?php

use App\Actions\Messaging\ShowStaffAlerts;
use App\Domain\Messaging\StaffNoticeKind;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\TranslationRequestsPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The staff notification centre page (notifications.md §6; issue #578;
| Q178), over ListStaffNotices, ListSystemAlerts, MarkStaffNoticesSeen,
| ShowStaffAlerts and SetStaffAlerts. The test superuser writes the
| fixtures; the site itself runs as gms_staff. Synthetic staff and cases
| only.
*/

/** A region-wide staff member who can sign in, with one role in force. */
function ntcStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ntc';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user;
}

/** A case in the office that $officer accepted. */
/**
 * Whether the page shows no "New" badge. A plain "don't see New" also
 * matched a random Livewire element id once ("…jNewNJ…"), so this looks
 * for "New" as the whole text of an element.
 */
function ntcNoNewBadge(Testable $page): bool
{
    return preg_match('/>\s*New\s*</', $page->html()) === 0;
}

function ntcCase(string $reference, StaffUser $officer): string
{
    $case = test()->case($reference, test()->office);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$case, test()->office, $officer->id]);

    return $case;
}

/** An escalation step $hoursAgo hours ago that alerted $to at $level. */
function ntcEscalation(string $case, StaffUser $to, int $level, int $hoursAgo): void
{
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, ?, 'threshold', ?, now() - make_interval(hours => ?)) RETURNING id",
        [$case, min($level, 1), $level === 0 ? 'half_time' : 'at_risk', $hoursAgo],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, ?)', [$event, $to->id, $level]);
}

/** @return list<string> the notifications sent so far, "title body" */
function ntcNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @return list<string> the "seen until" mark and alert choice audit events of $user, as the superuser reads them */
function ntcAudit(StaffUser $user): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(
            fn (object $row): string => $row->action.' '.$row->payload.' '.$row->ip,
            DB::select("SELECT action, data::text AS payload, host(source_ip) AS ip FROM audit.events WHERE action = 'staff.alerts_changed' AND actor_ref = ? ORDER BY occurred_at, id", [$user->id]),
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ntc');
    $this->approver = $this->staff('Approver Ntc');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-NTC-A', 'Synthetic Office Ntc') RETURNING id");
    $this->officer = ntcStaff('officer.ntc@gms.invalid', 'case_officer');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists my items newest first, links each case, and marks all as seen', function () {
    $older = ntcCase('HR-2026-NTC01', $this->officer);
    $newer = ntcCase('HR-2026-NTC02', $this->officer);
    ntcEscalation($older, $this->officer, 0, 5);
    ntcEscalation($newer, $this->officer, 1, 1);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(NotificationsPage::class)
        ->assertOk()
        ->assertSeeInOrder(['Escalated, level L1', 'HR-2026-NTC02', 'New', 'Escalated, level L0', 'HR-2026-NTC01', 'New'])
        ->assertSeeHtml('href="'.CasePage::urlFor($newer).'"')
        ->assertSeeHtml('href="'.CasePage::urlFor($older).'"')
        ->assertDontSee('System alerts')
        ->assertSee('Off: nothing is sent outside the staff site.')
        ->assertActionVisible('mark_seen');
    expect($page->instance()->centre()['unread'])->toBe(2)
        ->and(ntcNoNewBadge($page))->toBeFalse()
        ->and($page->instance()->centre()['items'][0]['at'])->toMatch('/^20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}$/');

    $page->callAction('mark_seen')->assertHasNoActionErrors();
    expect(ntcNoNewBadge($page))->toBeTrue()
        ->and(ntcNotices())->toBe(['Marked as seen']);

    $again = Livewire::test(NotificationsPage::class)
        ->assertSee('HR-2026-NTC02')
        ->assertActionHidden('mark_seen');
    expect(ntcNoNewBadge($again))->toBeTrue();
});

it('is in the staff site\'s menu at /notifications, and shows a case without a link to whoever may not open it', function () {
    $case = ntcCase('HR-2026-NTC04', $this->officer);
    $dpo = ntcStaff('dpo.ntc@gms.invalid', 'dpo');
    DB::insert(
        "INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
         VALUES (?, ?, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order 1/2019')",
        [$case, $this->officer->id],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($dpo);

    expect(NotificationsPage::getUrl())->toEndWith('/notifications')
        ->and(CasePage::canAccess())->toBeFalse();
    Livewire::test(NotificationsPage::class)
        ->assertSeeInOrder(['Waits for your approval', 'HR-2026-NTC04', 'New'])
        ->assertDontSeeHtml('href="'.CasePage::urlFor($case).'"');
});

it('says when there is nothing, and never shows a case I am excluded from', function () {
    $case = ntcCase('HR-2026-NTC03', $this->officer);
    ntcEscalation($case, $this->officer, 1, 2);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$case, $this->officer->id]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(NotificationsPage::class)
        ->assertSee('Nothing for you now.')
        ->assertDontSee('HR-2026-NTC03')
        ->assertActionHidden('mark_seen');
});

it('shows administrators the system alerts of their roles, with no case', function () {
    $admin = ntcStaff('admin.ntc@gms.invalid', 'administrator');
    DB::delete('DELETE FROM sla.holidays');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($admin);

    $page = Livewire::test(NotificationsPage::class)
        ->assertSee('System alerts')
        ->assertSee('Nothing for you now.')
        ->assertActionVisible('mark_seen');
    $alerts = $page->instance()->centre()['alerts'];
    expect($alerts)->not->toBe([])
        ->and($alerts[0]['label'])->toMatch('/^No movable holiday is confirmed for the Ethiopian year 20[0-9]{2}\.$/')
        ->and($alerts[0]['unread'])->toBeTrue();
    $page->assertSee($alerts[0]['label']);

    $this->actingAs($this->officer);
    Livewire::test(NotificationsPage::class)->assertDontSee('System alerts');
});

it('sets, shows and turns off the alerts outside the staff site', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(NotificationsPage::class)
        ->callAction('alerts', ['channel' => 'sms', 'cadence' => 'daily', 'locale' => 'am', 'phone' => '0911 234 567'])
        ->assertHasNoActionErrors();
    expect(ntcNotices())->toBe(['Saved'])
        ->and(app(ShowStaffAlerts::class)->handle($this->officer))->toMatchArray(['channel' => 'sms', 'cadence' => 'daily', 'locale' => 'am', 'phone_ending' => '67']);

    Livewire::test(NotificationsPage::class)
        ->assertSee('By text message to the number ending 67, a daily count, in Amharic.')
        ->callAction('alerts', ['channel' => 'sms', 'cadence' => 'immediate', 'locale' => 'en', 'phone' => '0811 234 567'])
        ->assertActionHalted('alerts');
    expect(ntcNotices())->toBe(['Not changed Not an Ethiopian mobile number.'])
        ->and(app(ShowStaffAlerts::class)->handle($this->officer)['cadence'] ?? null)->toBe('daily');

    Livewire::test(NotificationsPage::class)
        ->callAction('alerts', ['channel' => 'email', 'cadence' => 'immediate', 'locale' => 'en', 'phone' => 'not a number'])
        ->assertHasNoActionErrors();
    expect(app(ShowStaffAlerts::class)->handle($this->officer))->toMatchArray(['channel' => 'email', 'cadence' => 'immediate', 'locale' => 'en', 'phone_ending' => null]);
    Livewire::test(NotificationsPage::class)
        ->assertSee('By email to your account address, at once, at most hourly, in English.');

    Livewire::test(NotificationsPage::class)
        ->callAction('alerts', ['channel' => 'off'])
        ->assertHasNoActionErrors();
    expect(app(ShowStaffAlerts::class)->handle($this->officer))->toBeNull()
        ->and(ntcAudit($this->officer))->toBe([
            'staff.alerts_changed {"locale": "am", "cadence": "daily", "channel": "sms"} 127.0.0.1',
            'staff.alerts_changed {"locale": "en", "cadence": "immediate", "channel": "email"} 127.0.0.1',
            'staff.alerts_changed {"channel": null} 127.0.0.1',
        ]);
});

it('asks for a cadence, a language and, for text messages, a number', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(NotificationsPage::class)
        ->callAction('alerts', ['channel' => 'sms', 'cadence' => null, 'locale' => null, 'phone' => null])
        ->assertHasActionErrors(['cadence' => 'required', 'locale' => 'required', 'phone' => 'required']);
    expect(app(ShowStaffAlerts::class)->handle($this->officer))->toBeNull();
});

it('says what each item is, and leads an item with no case to its page', function () {
    $translator = ntcStaff('translator.ntc@gms.invalid', 'translator');
    DB::statement('SET ROLE gms_staff');

    $labels = array_map(fn (StaffNoticeKind $kind): string => NotificationsPage::noticeLabel($kind, 2), StaffNoticeKind::cases());
    expect(array_unique($labels))->toHaveCount(count(StaffNoticeKind::cases()))
        ->and(NotificationsPage::noticeLabel(StaffNoticeKind::Escalation, 2))->toBe('Escalated, level L2')
        ->and(NotificationsPage::noticeLabel(StaffNoticeKind::Escalation, null))->toBe('Escalated, level L0');

    $this->actingAs($translator);
    $page = new NotificationsPage;
    $url = fn (StaffNoticeKind $kind, ?string $case, bool $cases): ?string => (fn () => $this->noticeUrl($kind, $case, $cases))->call($page);
    expect($url(StaffNoticeKind::TranslationWaiting, null, false))->toBe(TranslationRequestsPage::getUrl())
        ->and($url(StaffNoticeKind::HelpWaiting, null, false))->toBeNull()
        ->and($url(StaffNoticeKind::Escalation, 'a3f1c2d4-0000-4000-8000-000000000001', false))->toBeNull()
        ->and($url(StaffNoticeKind::Escalation, 'a3f1c2d4-0000-4000-8000-000000000001', true))->toBe(CasePage::urlFor('a3f1c2d4-0000-4000-8000-000000000001'));
});
