<?php

use App\Actions\Cases\RequestTranslation;
use App\Actions\Cases\ShowCaseDescription;
use App\Actions\Cases\SubmitTranslation;
use App\Domain\Cases\CaseNotFound;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part t: what the citizen wrote and its translations
| (issue #496; Q157), over ShowCaseDescription, ListCaseTranslations and
| RequestTranslation (#196, Q66). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and cases.request_translation apply.
| Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function ctnStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ctn';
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

/** A message on the case, appended by the test superuser. */
function ctnMessage(string $body, string $language, string $kind = 'citizen'): string
{
    return (string) DB::scalar(
        'SELECT messaging.append(c, ?, ?, ?, ?, ?, NULL) FROM cases.cases c WHERE c.id = ?',
        [$kind, $kind === 'staff' ? test()->officer->id : null, $kind === 'staff' ? 'case_officer' : null, $body, $language, test()->case],
    );
}

/** @return list<array{source_id: string, target_locale: string, requested_by: string}> the requests on the case as stored, oldest first */
function ctnRequests(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT source_id::text AS source_id, target_locale, requested_by::text AS requested_by FROM cases.translation_requests WHERE case_id = ? ORDER BY requested_at, id',
            [test()->case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ctn');
    $this->approver = $this->staff('Approver Ctn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTN-A', 'Synthetic Office Ctn') RETURNING id");
    $this->officer = ctnStaff('officer.ctn@gms.invalid', 'case_officer', $this->office);

    $this->case = $this->case('GMS-2019-496001', $this->office);
    DB::update("UPDATE cases.cases SET description = 'Synthetic: the water point in kebele 04 has been dry for a month.', description_language = 'har' WHERE id = ?", [$this->case]);
    $this->bare = $this->case('GMS-2019-496002', $this->office);

    $this->oromo = ctnMessage('Synthetic: the pump is still broken.', 'om');
    ctnMessage('Synthetic: a message in another language.', 'und');
    ctnMessage('Synthetic: we will visit on Monday.', 'en', 'staff');

    $translator = $this->staff('Translator Ctn');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', 'har', ?, ?)",
        [$translator, $this->granter, $this->approver],
    );
    $done = app(RequestTranslation::class)->handle($this->officer, $this->case, 'case_description', $this->case, 'am');
    app(SubmitTranslation::class)->handle(StaffUser::query()->findOrFail($translator), $done, 'Synthetic Amharic: the water point has been dry for a month.');
    app(RequestTranslation::class)->handle($this->officer, $this->case, 'case_description', $this->case, 'en');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows what the citizen wrote, in its language, with each translation beside its original', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'What the citizen wrote', 'In Harari', 'Synthetic: the water point in kebele 04 has been dry for a month.',
            'Into Amharic', 'Translated by a person', 'Synthetic Amharic: the water point has been dry for a month.',
            'Into English', 'waiting for a translator',
            'Public messages', 'Synthetic: the pump is still broken.', 'Synthetic: a message in another language.', 'Synthetic: we will visit on Monday.',
        ])
        ->assertActionVisible('request_translation')
        ->assertActionExists('request_translation', fn (Action $action): bool => $action->getModalDescription()
            === "A person who translates the text's language makes it; it shows beside the original, which never changes. The translator sees the text alone, without the case.");

    // Each translation shows once, beside its own text only.
    $html = Livewire::test(CasePage::class, ['case' => $this->case])->html();
    expect(substr_count($html, 'Into Amharic'))->toBe(1)
        ->and(substr_count($html, 'Into English'))->toBe(1);

    Livewire::test(CasePage::class, ['case' => $this->bare])
        ->assertSeeInOrder(['What the citizen wrote', "No description: the case has none, or it was removed with the case's texts.", 'Public messages'])
        ->assertDontSee('Into ')
        ->assertActionHidden('request_translation');
});

it('asks for a translation of a citizen text, into a language not yet asked for', function () {
    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('request_translation', data: [...['text' => $this->oromo, 'target' => 'har'], ...$data]);

    $try(['text' => ''])->assertHasActionErrors(['text' => 'required']);
    $try(['target' => ''])->assertHasActionErrors(['target' => 'required']);
    foreach (['om', 'und', 'fr'] as $target) {
        $try(['target' => $target])->assertHasActionErrors(['target' => 'in']);
    }
    foreach (['am', 'en', 'har'] as $target) {
        $try(['text' => $this->case, 'target' => $target])->assertHasActionErrors(['target' => 'in']);
    }
    $staffMessage = (string) DB::scalar("SELECT id FROM messaging.messages WHERE author_kind = 'staff'");
    $otherMessage = (string) DB::scalar("SELECT id FROM messaging.messages WHERE language = 'und'");
    foreach ([$staffMessage, $otherMessage] as $text) {
        $try(['text' => $text, 'target' => 'am'])->assertHasActionErrors(['text' => 'in']);
    }
    expect(ctnRequests())->toHaveCount(2);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Synthetic: the pump is still broken.', 'Into Harari', 'waiting for a translator', 'Synthetic: a message in another language.']);
    $try(['text' => $this->case, 'target' => 'om'])->assertNotified('Saved');
    expect(array_slice(ctnRequests(), 2))->toBe([
        ['source_id' => $this->oromo, 'target_locale' => 'har', 'requested_by' => $this->officer->id],
        ['source_id' => $this->case, 'target_locale' => 'om', 'requested_by' => $this->officer->id],
    ]);

    // Every language of the description is now asked for; the message keeps two.
    $try(['text' => $this->case, 'target' => 'om'])->assertHasActionErrors(['text' => 'in']);
    $try(['target' => 'am'])->assertNotified('Saved');
    $try(['target' => 'en'])->assertNotified('Saved');
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('request_translation');
});

it('finds no description of a case out of sight', function () {
    DB::statement('RESET ROLE');
    $elsewhere = ctnStaff('elsewhere.ctn@gms.invalid', 'case_officer', (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTN-B', 'Synthetic Office Ctn B') RETURNING id"));
    DB::statement('SET ROLE gms_staff');

    expect(fn () => app(ShowCaseDescription::class)->handle($elsewhere, $this->case))->toThrow(CaseNotFound::class)
        ->and(app(ShowCaseDescription::class)->handle($this->officer, $this->bare))->toBeNull();
});
