<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part b: internal notes and related cases (issue
| #460), over AddInternalNote, ListInternalNotes (#190) and
| ListLinkedCases (#220). Fixtures by the test superuser; the site itself
| as gms_staff, so RLS and the exclusion set apply. Synthetic staff,
| offices, cases and notes only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cnpStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cnp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A note on $case by $author, written $minutesAgo minutes ago. */
function cnpNote(string $case, StaffUser $author, string $role, string $body, string $language, int $minutesAgo): void
{
    DB::insert(
        'INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language, created_at)
         VALUES (?, ?, ?, ?, ?, now() - make_interval(mins => ?))',
        [$case, $author->id, $role, $body, $language, $minutesAgo],
    );
}

/** A time as the page shows it, in Addis Ababa. */
function cnpTime(string $sql, array $bindings): string
{
    return (string) DB::scalar("SELECT to_char(($sql) AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')", $bindings);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cnp');
    $this->approver = $this->staff('Approver Cnp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CNP-A', 'Synthetic Office Cnp') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CNP-B', 'Synthetic Office Cnp B') RETURNING id");
    $this->officer = cnpStaff('officer.cnp@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cnpStaff('supervisor.cnp@gms.invalid', 'supervisor', $this->office);

    $this->case = $this->case('GMS-2019-460001', $this->office);
    $this->sibling = $this->case('GMS-2019-460002', $this->office);
    $this->hidden = $this->case('GMS-2019-460009', $this->otherOffice);
    cnpNote($this->case, $this->supervisor, 'supervisor', 'Synthetic: called the woreda office, no answer.', 'en', 90);
    cnpNote($this->case, $this->officer, 'case_officer', "[am] synthetic note\nsecond line", 'am', 30);
    $this->noteTimes = DB::select(
        "SELECT to_char(created_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS at FROM cases.internal_notes WHERE case_id = ? ORDER BY created_at",
        [$this->case],
    );
    DB::insert(
        'INSERT INTO cases.case_links (case_id, linked_case_id, reason, created_by) VALUES (?, ?, ?, ?), (?, ?, ?, ?)',
        [$this->case, $this->sibling, 'Synthetic: same water point, same week.', $this->supervisor->id,
            $this->case, $this->hidden, 'Synthetic: same contractor.', $this->supervisor->id],
    );
    $this->linkedAt = cnpTime('SELECT created_at FROM cases.case_links WHERE linked_case_id = ?', [$this->sibling]);
    $this->linkId = (string) DB::scalar('SELECT id FROM cases.case_links WHERE linked_case_id = ?', [$this->sibling]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the internal notes oldest first, marked staff only', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Staff only: the citizen never sees these. Oldest first.')
        ->assertSeeInOrder(['Internal notes', 'Synthetic: called the woreda office', '[am] synthetic note', 'Related cases'])
        ->assertSeeInOrder([
            'Staff supervisor.cnp@gms.invalid (Supervisor), '.$this->noteTimes[0]->at, '· English', 'Synthetic: called the woreda office',
            'Staff officer.cnp@gms.invalid (Case officer), '.$this->noteTimes[1]->at, '· Amharic', '[am] synthetic note',
        ]);

    expect($page->instance()->notes())->toBe([
        ['author' => 'Staff supervisor.cnp@gms.invalid', 'role' => 'Supervisor', 'at' => $this->noteTimes[0]->at, 'language' => 'English', 'body' => 'Synthetic: called the woreda office, no answer.'],
        ['author' => 'Staff officer.cnp@gms.invalid', 'role' => 'Case officer', 'at' => $this->noteTimes[1]->at, 'language' => 'Amharic', 'body' => "[am] synthetic note\nsecond line"],
    ]);
});

it('says so when a case has no note and no related case', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->sibling])
        ->assertSee('No internal note yet.')
        ->assertDontSee('Synthetic: called the woreda office')
        ->assertSee('GMS-2019-460001');

    (function () {
        DB::statement('RESET ROLE');
        $this->lonely = $this->case('GMS-2019-460003', $this->office);
        DB::statement('SET ROLE gms_staff');
    })->call($this);

    Livewire::test(CasePage::class, ['case' => $this->lonely])
        ->assertSee('No internal note yet.')
        ->assertSee('No case is linked to this one.');
});

it('adds a note in its language, trimmed, and shows it at once', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('note', data: ['body' => "  Synthetic: the citizen's brother called.  ", 'language' => 'om'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['[am] synthetic note', "Synthetic: the citizen's brother called.", 'Related cases'], false);

    DB::statement('RESET ROLE');
    expect(DB::select(
        "SELECT body, language, author_role FROM cases.internal_notes WHERE case_id = ? AND author_staff_id = ? AND body LIKE 'Synthetic: the%'",
        [$this->case, $this->officer->id],
    ))->toEqual([(object) ['body' => "Synthetic: the citizen's brother called.", 'language' => 'om', 'author_role' => 'case_officer']])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'note.added' AND case_id = ? AND actor_ref = ?", [$this->case, $this->officer->id]))->toBe(1);
    DB::statement('SET ROLE gms_staff');
});

it('asks for the note\'s text and a known language', function () {
    $this->actingAs($this->officer);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('note', data: $data);

    $try(['body' => '', 'language' => 'en'])->assertHasActionErrors(['body' => 'required']);
    $try(['body' => str_repeat('a', 4001), 'language' => 'en'])->assertHasActionErrors(['body' => 'max']);
    $try(['body' => 'Synthetic.', 'language' => 'fr'])->assertHasActionErrors(['language' => 'in']);
    $try(['body' => str_repeat('a', 4000), 'language' => 'har'])->assertHasNoActionErrors();
    $try(['body' => 'Synthetic.', 'language' => null])->assertHasActionErrors(['language' => 'required']);

    expect(CasePage::languages())->toBe(['en' => 'English', 'am' => 'Amharic', 'om' => 'Afaan Oromoo', 'har' => 'Harari', 'und' => 'Another or unknown language']);
});

it('writes a note in English unless another language is chosen', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('note')
        ->assertActionDataSet(['language' => 'en'])
        ->setActionData(['body' => 'Synthetic: default language.'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT language FROM cases.internal_notes WHERE body = 'Synthetic: default language.'"))->toBe('en');
    DB::statement('SET ROLE gms_staff');
});

it('keeps the dialog open with the reason when the database refuses the note', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);
    DB::statement('SET ROLE gms_staff');

    $page->callAction('note', data: ['body' => 'Synthetic: should not be kept.', 'language' => 'en'])
        ->assertNotified('Not changed')
        ->assertActionMounted('note');

    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT count(*) FROM cases.internal_notes WHERE body = 'Synthetic: should not be kept.'"))->toBe(0);
    DB::statement('SET ROLE gms_staff');
});

it('lists the related cases the person may see, each opening its own page', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('href="'.CasePage::urlFor($this->sibling).'"', false)
        ->assertDontSee('GMS-2019-460009')
        ->assertDontSee('Synthetic: same contractor.')
        ->assertSeeInOrder(['Related cases', 'GMS-2019-460002', 'Related', 'Registered', 'Synthetic: same water point, same week.', 'Staff supervisor.cnp@gms.invalid, '.$this->linkedAt, 'SLA clocks']);

    expect($page->instance()->related())->toBe([[
        'id' => $this->linkId,
        'link' => true,
        'kind' => 'Related',
        'reference' => 'GMS-2019-460002',
        'url' => CasePage::urlFor($this->sibling),
        'state' => 'Registered',
        'reason' => 'Synthetic: same water point, same week.',
        'by' => 'Staff supervisor.cnp@gms.invalid',
        'at' => $this->linkedAt,
    ]])->and(CasePage::kinds())->toBe(['link' => 'Related', 'split_from' => 'This case was split off it', 'split_into' => 'Split off this case']);
});
