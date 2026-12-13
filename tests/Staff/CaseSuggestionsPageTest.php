<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part ee: AI suggestions, accept or reject (issue #576;
| ADR-0012 rule 7; Q111; Q177), over ListCaseSuggestions and
| DecideSuggestion (#301). No model runs: the test superuser writes the
| suggestions; the site itself runs as gms_staff. Synthetic staff, cases
| and outputs only.
*/

const CSG_HASH = 'a3f1c2d4e5b6a7980f1e2d3c4b5a69788796a5b4c3d2e1f0a9b8c7d6e5f4a3b2';

/** A region-wide staff member who can sign in, with one role in force. */
function csgStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-csg';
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

/**
 * A suggestion on the case, made $minutes ago, as the worker would record it.
 *
 * @param  array<string, mixed>  $output
 */
function csgSuggest(string $capability, array $output, int $minutes, string $locale = 'am'): string
{
    return (string) DB::scalar(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output, created_at)
         VALUES (?, ?, ?, 'synthetic-e5', '2026.1', ?, ?::jsonb, clock_timestamp() - make_interval(mins => ?)) RETURNING id",
        [test()->case, $capability, $locale, CSG_HASH, json_encode((object) $output, JSON_THROW_ON_ERROR), $minutes],
    );
}

/** @return list<string> the notifications sent so far, "title body" */
function csgNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @return ?object the suggestion's decision, as the superuser reads it */
function csgDecision(string $id): ?object
{
    DB::statement('RESET ROLE');
    try {
        return DB::selectOne('SELECT decision, decided_by::text AS decided_by FROM ai.suggestions WHERE id = ?', [$id]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->case = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'am', description: 'Synthetic test complaint about a water point closed for a month.', descriptionLanguage: 'am',
    ), '492307')->caseId;

    $this->granter = $this->staff('Granter Csg');
    $this->approver = $this->staff('Approver Csg');
    $this->officer = csgStaff('officer.csg@gms.invalid', 'case_officer');
    $this->supervisor = csgStaff('supervisor.csg@gms.invalid', 'supervisor');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CSG-A', 'Synthetic Office Csg') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the suggestions newest first as plain text, and never what a duplicate hint names', function () {
    $category = csgSuggest('category', ['top' => ['land-permits', 'water-supply'], 'score' => 0.82, 'is_urgent' => false, 'note' => null], 30);
    $spam = csgSuggest('spam', ['spam' => true, 'reason' => '<b>bold</b> '.str_repeat('x', 400)], 20);
    csgSuggest('duplicate', ['of' => 'HR-2026-CSG99'], 10, 'om');
    $translation = csgSuggest('translation', ['text' => 'Synthetic staff translation of the complaint.'], 5);
    DB::statement('SET session_replication_role = replica');
    DB::update("UPDATE ai.suggestions SET decision = 'accepted', decided_by = ?, decided_at = clock_timestamp() WHERE id = ?", [$this->supervisor->id, $category]);
    DB::update("UPDATE ai.suggestions SET decision = 'rejected', decided_by = ?, decided_at = clock_timestamp() WHERE id = ?", [$this->officer->id, $spam]);
    DB::update("UPDATE ai.suggestions SET decision = 'ignored', decided_at = clock_timestamp() WHERE id = ?", [$translation]);
    DB::statement('SET session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('AI suggestions')
        ->assertSeeInOrder([
            'Translation for staff, in Amharic', 'text: Synthetic staff translation of the complaint.', 'Nobody decided in time; counted as ignored',
            'Possible duplicate, in Afaan Oromoo', 'Another case may be the same.', 'Waiting for a decision',
            'Possible spam, in Amharic', 'spam: Yes', 'Rejected by Staff officer.csg@gms.invalid',
            'Category, in Amharic', // jsonb keeps the keys shortest first
            'top: ["land-permits","water-supply"]', 'note: —', 'score: 0.82', 'is urgent: No', 'Accepted by Staff supervisor.csg@gms.invalid',
        ])
        ->assertSee('Machine suggestion by synthetic-e5, version 2026.1')
        ->assertDontSee('HR-2026-CSG99')
        ->assertDontSeeHtml('<b>bold</b>')
        ->assertSee('reason: <b>bold</b> '.str_repeat('x', 287).'…')
        ->assertDontSee(str_repeat('x', 288));

    expect((fn (): array => $this->waitingSuggestions())->call($page->instance()))->toHaveCount(1);
});

it('says when there is none, and offers no decision then', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No AI suggestion on this case.')
        ->assertActionHidden('decide_suggestion');
});

it('records an acceptance or a rejection once, by whoever has a case role', function () {
    $first = csgSuggest('category', ['top' => ['water-supply']], 20);
    $second = csgSuggest('office', ['office' => 'OFF-CSG-A'], 10);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    csgNotices();

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('decide_suggestion')
        ->mountAction('decide_suggestion')
        ->assertFormFieldExists('suggestion', fn (Select $field): bool => array_keys($field->getOptions()) === [$second, $first] && $field->isRequired())
        ->assertFormFieldExists('decision', fn (Radio $field): bool => array_keys($field->getOptions()) === ['accepted', 'rejected'] && $field->isRequired());
    $page->fillForm(['suggestion' => $first, 'decision' => 'accepted'])->callMountedAction()->assertHasNoActionErrors()
        ->assertSee('Accepted by Staff officer.csg@gms.invalid');

    expect(csgNotices())->toBe(['Saved'])
        ->and(csgDecision($first))->toEqual((object) ['decision' => 'accepted', 'decided_by' => $this->officer->id])
        ->and(csgDecision($second))->toEqual((object) ['decision' => null, 'decided_by' => null]);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decide_suggestion', data: ['suggestion' => $first, 'decision' => 'rejected'])
        ->assertHasActionErrors(['suggestion' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('decide_suggestion', data: ['suggestion' => $second, 'decision' => 'rejected'])->assertHasNoActionErrors()
        ->assertActionHidden('decide_suggestion');
    expect(csgDecision($second))->toEqual((object) ['decision' => 'rejected', 'decided_by' => $this->supervisor->id]);

    DB::statement('RESET ROLE');
    expect(DB::select("SELECT host(source_ip) AS ip FROM audit.events WHERE action = 'suggestion.decided' AND case_id = ?", [$this->case]))
        ->toEqual([(object) ['ip' => '127.0.0.1'], (object) ['ip' => '127.0.0.1']]);
});

it('says why the database refused a decision', function () {
    $id = csgSuggest('category', ['top' => ['water-supply']], 20);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    $page = new CasePage;
    $page->case = $this->case;
    $decide = fn (string $suggestion) => (fn () => $this->decideSuggestion(Action::make('decide_suggestion'), ['suggestion' => $suggestion, 'decision' => 'accepted']))->call($page);
    csgNotices();

    $decide($id);
    expect(fn () => $decide($id))->toThrow(Halt::class)
        ->and(fn () => $decide('00000000-0000-7000-8000-000000000999'))->toThrow(Halt::class)
        ->and(fn () => $decide('not-a-suggestion'))->toThrow(Halt::class)
        ->and(csgNotices())->toBe(['Saved', 'Not changed This suggestion was already decided.', 'Not changed No such suggestion.', 'Not changed No such suggestion.']);

    // a member of staff with no case role is refused by the database
    DB::statement('RESET ROLE');
    $other = csgSuggest('office', ['office' => 'OFF-CSG-A'], 5);
    $dpo = csgStaff('dpo.csg@gms.invalid', 'dpo');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($dpo);
    expect(fn () => $decide($other))->toThrow(Halt::class)
        ->and(csgNotices())->toBe(['Not changed Only staff with a case role decide on a suggestion.'])
        ->and(csgDecision($other))->toEqual((object) ['decision' => null, 'decided_by' => null]);
});
