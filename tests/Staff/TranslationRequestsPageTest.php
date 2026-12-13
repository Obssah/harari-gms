<?php

use App\Actions\Cases\RequestTranslation;
use App\Actions\Cases\SubmitTranslation;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\TranslationRequestsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The translation requests page (screen C03, the Translation requests
| tab; issue #542; A19; Q66). A translator reads the open requests in the
| languages they translate, oldest first, with the citizen's text alone,
| and writes each translation themselves. Fixtures by the test superuser;
| the site itself as gms_staff, so RLS and the cases.* rules apply.
| Synthetic staff, offices, cases and texts only.
*/

const TRQ_HARARI = 'Synthetic Harari: the water point in kebele 04 has been dry for a month.';
const TRQ_TRANSLATION = 'Synthetic Amharic: the water point has been dry for a month.';

/** A staff member who can sign in, with no role yet. */
function trqStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-trq';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** A translator of $locale. */
function trqTranslator(string $email, string $locale): StaffUser
{
    $user = trqStaff($email);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', ?, ?, ?)",
        [$user->id, $locale, test()->granter, test()->approver],
    );

    return $user;
}

/** A citizen message on $case, appended by the test superuser. */
function trqMessage(string $case, string $body, string $language): string
{
    return (string) DB::scalar(
        "SELECT messaging.append(c, 'citizen', NULL, NULL, ?, ?, NULL) FROM cases.cases c WHERE c.id = ?",
        [$body, $language, $case],
    );
}

/** @return list<array<string, mixed>> the translations as stored, oldest first */
function trqStored(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT r.id::text AS request, t.text AS body, t.translated_by::text AS translated_by FROM cases.case_text_translations t JOIN cases.translation_requests r ON r.id = t.request_id ORDER BY t.created_at, t.id',
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** When the request was made, as the page shows it. */
function trqAsked(string $request): string
{
    DB::statement('RESET ROLE');
    try {
        return MyWorkPage::time((string) DB::scalar('SELECT requested_at FROM cases.translation_requests WHERE id = ?', [$request]));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Trq');
    $this->approver = $this->staff('Approver Trq');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-TRQ-A', 'Synthetic Office Trq') RETURNING id");
    $this->officer = trqStaff('officer.trq@gms.invalid');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$this->officer->id, $this->office, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$this->officer->id, $this->office]);
    $this->harari = trqTranslator('harari.trq@gms.invalid', 'har');
    $this->harari2 = trqTranslator('harari2.trq@gms.invalid', 'har');
    $this->oromo = trqTranslator('oromo.trq@gms.invalid', 'om');

    $this->case = $this->case('GMS-2019-542001', $this->office);
    $this->other = $this->case('GMS-2019-542002', $this->office);
    DB::update('UPDATE cases.cases SET description = ?, description_language = ? WHERE id = ?', [TRQ_HARARI, 'har', $this->case]);
    $message = trqMessage($this->other, 'Synthetic Harari: the clinic is closed on market days.', 'har');
    $oromo = trqMessage($this->case, 'Synthetic Oromo: the pump is still broken.', 'om');

    $this->first = app(RequestTranslation::class)->handle($this->officer, $this->case, 'case_description', $this->case, 'am');
    $this->second = app(RequestTranslation::class)->handle($this->officer, $this->other, 'message', $message, 'en');
    $this->om = app(RequestTranslation::class)->handle($this->officer, $this->case, 'message', $oromo, 'en');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for translators only', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return TranslationRequestsPage::canAccess();
    })->call($this);

    expect(TranslationRequestsPage::canAccess())->toBeFalse()
        ->and([$who($this->harari), $who($this->oromo), $who($this->officer)])->toBe([true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->harari)->get('/translation-requests')->assertOk()->assertSee('Translation requests')->assertSee(TRQ_HARARI);
});

it('refuses the page over HTTP to a case officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/translation-requests')->assertForbidden();
});

it('lists the open requests in the person\'s languages, oldest first, with the text alone', function () {
    $this->actingAs($this->harari);
    Livewire::test(TranslationRequestsPage::class)
        ->assertSeeInOrder([
            'Citizen text waiting for a translation in the languages you translate, oldest first.',
            TRQ_HARARI, 'Harari', 'Amharic', trqAsked($this->first),
            'Synthetic Harari: the clinic is closed on market days.', 'Harari', 'English', trqAsked($this->second),
        ])
        ->assertDontSee(['Synthetic Oromo: the pump is still broken.', 'GMS-2019-542001', 'GMS-2019-542002', 'Synthetic Office Trq'])
        ->assertTableActionVisible('translate', $this->first)
        ->assertTableActionExists('translate', fn (Action $a): bool => $a->getModalDescription() === 'Translate the text into Amharic yourself. It shows beside the original, which never changes; you cannot change it once sent.', $this->first);

    $this->actingAs($this->oromo);
    Livewire::test(TranslationRequestsPage::class)
        ->assertSee('Synthetic Oromo: the pump is still broken.')
        ->assertDontSee([TRQ_HARARI, 'Synthetic Harari: the clinic is closed on market days.']);

    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->harari2->id]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->harari2);
    Livewire::test(TranslationRequestsPage::class)
        ->assertSee('Synthetic Harari: the clinic is closed on market days.')
        ->assertDontSee(TRQ_HARARI);
});

it('takes the translator\'s own translation, and then drops the request from the list', function () {
    $this->actingAs($this->harari);
    Livewire::test(TranslationRequestsPage::class)
        ->mountTableAction('translate', $this->first)
        ->assertSeeInOrder(['The text to translate', TRQ_HARARI, 'Translation']);
    $try = fn (array $data) => Livewire::test(TranslationRequestsPage::class)->callTableAction('translate', $this->first, $data);
    $try(['text' => ''])->assertHasTableActionErrors(['text' => 'required']);
    $try(['text' => str_repeat('x', 20001)])->assertHasTableActionErrors(['text' => 'max']);
    expect(trqStored())->toBe([]);

    $try(['text' => TRQ_TRANSLATION])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertDontSee(TRQ_HARARI)
        ->assertSee('Synthetic Harari: the clinic is closed on market days.');

    expect(trqStored())->toBe([['request' => $this->first, 'body' => TRQ_TRANSLATION, 'translated_by' => $this->harari->id]]);

    $this->actingAs($this->oromo);
    Livewire::test(TranslationRequestsPage::class)
        ->callTableAction('translate', $this->om, ['text' => 'Synthetic English: the pump is still broken.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSee('No text waits for a translation in your languages');
});

it('reads the requests afresh, so one translated meanwhile is no longer offered', function () {
    $this->actingAs($this->harari);
    $page = Livewire::test(TranslationRequestsPage::class)->assertSee(TRQ_HARARI);

    app(SubmitTranslation::class)->handle($this->harari2, $this->first, TRQ_TRANSLATION);

    $page->call('$refresh')->assertDontSee(TRQ_HARARI);
    expect(trqStored())->toBe([['request' => $this->first, 'body' => TRQ_TRANSLATION, 'translated_by' => $this->harari2->id]]);
});
