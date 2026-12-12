<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part o: the public messages (issue #486; C05b), over
| CaseThread (messaging.post_message and messaging.mark_read, #133; Q168).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS
| and the rules apply. Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cpmStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cpm';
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

/** A message on the case from the citizen or the system, written by the test superuser. */
function cpmMessage(string $authorKind, string $body): void
{
    DB::statement('RESET ROLE');
    try {
        DB::select(
            'SELECT messaging.append(c, ?, NULL, NULL, ?, ?, NULL) FROM cases.cases c WHERE c.id = ?',
            [$authorKind, $body, 'en', test()->case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<object{author_kind: string, author_staff_id: ?string, author_role: ?string, body: ?string, language: ?string, read: bool}> the case's messages, oldest first */
function cpmMessages(): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::select(
            'SELECT author_kind, author_staff_id::text AS author_staff_id, author_role, body, language, read_at IS NOT NULL AS read
             FROM messaging.messages WHERE case_id = ? ORDER BY created_at, id',
            [test()->case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cpm');
    $this->approver = $this->staff('Approver Cpm');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPM-A', 'Synthetic Office Cpm') RETURNING id");
    $this->officer = cpmStaff('officer.cpm@gms.invalid', 'case_officer', $this->office);
    $this->head = cpmStaff('head.cpm@gms.invalid', 'office_head', $this->office);

    $this->case = $this->case('GMS-2019-486001', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets the case officer write to the citizen, with the name staff see', function () {
    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Public messages', 'No message yet.', 'Internal notes'])
        ->assertActionHidden('post_message');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('post_message')
        ->assertActionExists('post_message', fn (Action $a): bool => $a->getModalDescription() === 'PUBLIC: the citizen will read this. A message is never changed; a correction is a new message.');

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('post_message', data: [...['body' => 'Synthetic: we visited the site today.', 'language' => 'am'], ...$data]);
    $try(['body' => ''])->assertHasActionErrors(['body' => 'required']);
    $try(['body' => str_repeat('a', 4001)])->assertHasActionErrors(['body' => 'max']);
    $try(['language' => ''])->assertHasActionErrors(['language' => 'required']);
    $try(['language' => 'xx'])->assertHasActionErrors(['language' => 'in']);
    expect(cpmMessages())->toBe([]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('Synthetic: we visited the site today.')
        ->assertDontSee('No message yet.');

    expect(cpmMessages())->toEqual([(object) [
        'author_kind' => 'staff', 'author_staff_id' => $this->officer->id, 'author_role' => 'case_officer',
        'body' => 'Synthetic: we visited the site today.', 'language' => 'am', 'read' => false,
    ]]);

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Public messages', 'Staff officer.cpm@gms.invalid (Case officer)', 'Amharic', 'Synthetic: we visited the site today.', 'Not yet read by the citizen', 'Internal notes'])
        ->assertDontSee('No message yet.');
});

it('shows the citizen and the system by kind, and lets the case staff mark the citizen read', function () {
    cpmMessage('citizen', 'Synthetic: the road is still closed.');
    cpmMessage('system', 'Synthetic: your case was received.');
    cpmMessage('citizen', 'Synthetic: any news?');

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Public messages',
            'The citizen', 'Synthetic: the road is still closed.', 'Not yet read by staff',
            'The system', 'Synthetic: your case was received.', 'Not yet read by the citizen',
            'The citizen', 'Synthetic: any news?', 'Not yet read by staff',
            'Internal notes',
        ])
        ->assertActionHidden('mark_read');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('mark_read')
        ->callAction('mark_read')
        ->assertNotified('Saved')
        ->assertSee('Read by staff')
        ->assertDontSee('Not yet read by staff');

    expect(array_map(fn (object $m): array => [$m->author_kind, $m->read], cpmMessages()))->toBe([
        ['citizen', true], ['system', false], ['citizen', true],
    ]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('mark_read')
        ->assertSeeInOrder(['Synthetic: the road is still closed.', 'Read by staff', 'Synthetic: your case was received.', 'Not yet read by the citizen', 'Synthetic: any news?', 'Read by staff'])
        ->assertDontSee('Not yet read by staff');
});

it('hides marking read when only staff have written', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('post_message', data: ['body' => 'Synthetic: we are looking into it.', 'language' => 'en'])
        ->assertNotified('Saved');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('mark_read')
        ->assertSee('Synthetic: we are looking into it.');
});

it('keeps the dialog open with the reason when the case goes out of sight', function () {
    cpmMessage('citizen', 'Synthetic: still waiting.');
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);
    DB::statement('SET ROLE gms_staff');

    $page->callAction('post_message', data: ['body' => 'Synthetic: should not be kept.', 'language' => 'en'])
        ->assertNotified('Not changed')
        ->assertActionMounted('post_message');

    expect(array_map(fn (object $m): string => $m->author_kind, cpmMessages()))->toBe(['citizen']);
});
