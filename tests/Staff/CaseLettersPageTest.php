<?php

use App\Actions\Intake\RegisterCase;
use App\Actions\Letters\IssueLetters;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Letters\LetterComposer;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| C15 on the C05 case page (issue #552; #272, #274, #278; Q102): the
| case's letters, the PDF of an issued one, and a supervisor asking for a
| letter again with a reason and a step-up. Fixtures by the test
| superuser, letters issued by the worker's own action; the site as
| gms_staff. Synthetic staff and cases only.
*/

const CLE_REASON = 'Synthetic: the citizen lost the letter and asks for it again.';

/** A staff member who can sign in, with $roles across the region. */
function cleStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cle';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

function cleCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** A case from the citizen site, in English. */
function cleCase(): string
{
    return app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'en', description: 'Synthetic complaint about a water office.', descriptionLanguage: 'en'),
        '492107',
    )->caseId;
}

/** Runs $call as the test superuser, then goes back to gms_staff. */
function cleAsOwner(Closure $call): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $call();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** As the owner: closes $case for want of an answer (T20), which queues its letter. */
function cleCloseForNoResponse(string $case): void
{
    foreach (["state = 'awaiting_citizen'", "state = 'closed', closure_reason = 'no_response', closed_at = clock_timestamp()"] as $set) {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set}, state_changed_at = clock_timestamp() WHERE id = ?", [$case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    }
}

/** @return list<array<string, mixed>> the case's letters as stored, oldest first */
function cleStored(string $case): array
{
    return cleAsOwner(fn () => array_map(fn (object $row): array => (array) $row, DB::select(
        'SELECT status, reissue_of::text AS reissue_of, reissue_reason AS reason, requested_by::text AS by FROM cases.letters WHERE case_id = ? ORDER BY created_at, id',
        [$case],
    )));
}

beforeEach(function () {
    config(['gms.citizen_host' => 'gms.example.et']);
    $this->granter = $this->staff('Granter Cle');
    $this->approver = $this->staff('Approver Cle');
    $this->officer = cleStaff('officer.cle@gms.invalid', ['case_officer']);
    $this->supervisor = cleStaff('supervisor.cle@gms.invalid', ['supervisor']);
    $this->case = cleCase();
    $this->waiting = cleCase();
    $this->none = cleCase();
    cleCloseForNoResponse($this->case);
    app(IssueLetters::class)->handle();
    cleCloseForNoResponse($this->waiting);
    $this->letter = (object) DB::selectOne('SELECT id::text AS id, verify_code, content_sha256, issued_at FROM cases.letters WHERE case_id = ?', [$this->case]);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the case\'s letters with where each stands', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Letters', 'Closed for no response (T20)', 'Issued '.MyWorkPage::time($this->letter->issued_at).', in English', 'Current', "Code {$this->letter->verify_code} · SHA-256 {$this->letter->content_sha256}"])
        ->assertDontSee('Waiting to be written')
        ->assertDontSee('a copy asked for again');
    Livewire::test(CasePage::class, ['case' => $this->waiting])
        ->assertSeeInOrder(['Letters', 'Closed for no response (T20)', 'Waiting to be written'])
        ->assertDontSee('Current');
    cleAsOwner(fn () => DB::update("UPDATE cases.letters SET status = 'composing', claimed_at = clock_timestamp() WHERE case_id = ?", [$this->waiting]));
    Livewire::test(CasePage::class, ['case' => $this->waiting])
        ->assertSeeInOrder(['Closed for no response (T20)', 'Waiting to be written'])
        ->assertDontSee('Current')
        ->assertDontSee('Replaced by a newer copy');
    Livewire::test(CasePage::class, ['case' => $this->none])->assertSee('No letter yet.');

    expect(CasePage::letterKinds())->toBe([
        't4' => 'Referred or not accepted (T4)',
        't12' => 'Resolution (T12)',
        't17' => 'Appeal upheld (T17)',
        't18' => 'Appeal dismissed (T18)',
        't20' => 'Closed for no response (T20)',
    ]);
});

it('downloads an issued letter as the citizen gets it', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('download_letter')
        ->assertActionHidden('reissue_letter')
        ->assertActionExists('download_letter', fn (Action $a): bool => $a->getModalDescription() === 'The PDF of an issued letter, exactly as the citizen gets it.')
        ->callAction('download_letter', data: ['letter' => $this->letter->id])
        ->assertHasNoActionErrors()
        ->assertFileDownloaded("letter-{$this->letter->verify_code}.pdf");
    expect((fn (): array => $this->downloadableLetters())->call($page->instance()))
        ->toBe([$this->letter->id => "Closed for no response (T20), code {$this->letter->verify_code}"]);

    $pdf = base64_decode((string) data_get($page->effects, 'download.content'), true);
    expect($pdf)->toStartWith('%PDF-')->and($pdf)->toContain('+NotoSans-Regular');

    Livewire::test(CasePage::class, ['case' => $this->waiting])->assertActionHidden('download_letter')->assertActionHidden('reissue_letter');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('download_letter', data: ['letter' => ''])
        ->assertHasActionErrors(['letter' => 'required']);
});

it('lets a supervisor ask for a letter again, with a reason and a step-up, once', function () {
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('reissue_letter');
    expect((fn (): array => $this->reissuableLetters())->call($page->instance()))
        ->toBe([$this->letter->id => "Closed for no response (T20), code {$this->letter->verify_code}"]);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reissue_letter', data: ['letter' => $this->letter->id, 'reason' => 'Too short', 'step_up_code' => ''])
        ->assertHasActionErrors(['reason' => 'min', 'step_up_code' => 'required']);
    $code = cleCode($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reissue_letter', data: ['letter' => $this->letter->id, 'reason' => CLE_REASON, 'step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    expect(cleStored($this->case))->toHaveCount(1);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('reissue_letter', data: ['letter' => $this->letter->id, 'reason' => '  '.CLE_REASON.' ', 'step_up_code' => cleCode($this->supervisor)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertActionHidden('reissue_letter')
        ->assertSeeInOrder(['Closed for no response (T20)', 'Current', 'Closed for no response (T20), a copy asked for again', 'Waiting to be written',
            'Asked for again by Staff supervisor.cle@gms.invalid: '.CLE_REASON]);

    expect(cleStored($this->case))->toBe([
        ['status' => 'issued', 'reissue_of' => null, 'reason' => null, 'by' => null],
        ['status' => 'due', 'reissue_of' => $this->letter->id, 'reason' => CLE_REASON, 'by' => $this->supervisor->id],
    ]);

    cleAsOwner(fn () => app(IssueLetters::class)->handle());
    $copy = cleAsOwner(fn () => (string) DB::scalar('SELECT verify_code FROM cases.letters WHERE reissue_of = ?', [$this->letter->id]));
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Closed for no response (T20)', 'Replaced by a newer copy', 'a copy asked for again', 'Current', 'Asked for again by', "Code {$copy}"])
        ->assertActionVisible('reissue_letter')
        ->assertActionExists('reissue_letter', fn (Action $a): bool => $a->getModalDescription() === 'A new copy of the letter is written for the same decision, with the texts in force now. Once it is issued it replaces the old one, which stays on record. A letter is asked for again once, from its newest copy.');
});

it('downloads only a letter of the case open on the page', function () {
    $other = cleAsOwner(function (): string {
        $other = cleCase();
        cleCloseForNoResponse($other);
        app(IssueLetters::class)->handle();

        return $other;
    });

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $other])
        ->assertActionVisible('download_letter')
        ->callAction('download_letter', data: ['letter' => $this->letter->id])
        ->assertHasActionErrors(['letter' => 'in'])
        ->assertNoFileDownloaded();
});

it('shows each letter\'s language, templates and variables (screen C15)', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Letters', 'Closed for no response (T20)', 'Current',
            'Language', 'English', 'Templates (D08)', 'letter.opening · letter.t20 · letter.closing', 'Variables', ':date :reference']);
    Livewire::test(CasePage::class, ['case' => $this->waiting])
        ->assertSeeInOrder(['Closed for no response (T20)', 'Waiting to be written', 'Language', 'Will be written in English, the case\'s language']);

    // an Afaan Oromoo case: its fixed texts have no approved Oromo version yet, so they fall back to English
    $oromo = cleAsOwner(function (): string {
        $case = app(RegisterCase::class)->handle(
            new Submission(channel: 'web', locale: 'om', description: 'Synthetic complaint about a road office.', descriptionLanguage: 'om'),
            '492107',
        )->caseId;
        cleCloseForNoResponse($case);
        app(IssueLetters::class)->handle();

        return $case;
    });
    Livewire::test(CasePage::class, ['case' => $oromo])
        ->assertSeeInOrder(['Closed for no response (T20)', 'Language', 'Afaan Oromoo, with 3 paragraphs in English']);

    expect(LetterComposer::variables('t4'))->toBe(['date', 'reference', 'contact', 'referral', 'hours'])
        ->and(LetterComposer::variables('t20'))->toBe(['date', 'reference'])
        ->and(LetterComposer::variables('none'))->toBe([])
        ->and(array_keys(LetterComposer::TEMPLATES))->toBe(array_keys(CasePage::letterKinds()))
        ->and(array_values(array_unique(array_merge(...array_values(LetterComposer::TEMPLATES)))))->toEqualCanonicalizing(array_keys(LetterComposer::KEYS));
});
