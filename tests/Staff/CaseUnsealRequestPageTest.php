<?php

use App\Actions\Identity\Unseal;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\UnsealNotAllowed;
use App\Domain\Identity\UnsealNotFound;
use App\Domain\Identity\UnsealRefused;
use App\Domain\Identity\UnsealRole;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\UnsealPage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: ask for an unseal (screen C12, part b; issue #546;
| domain-model.md §4.2; threat-model.md §6.4; Q170). A case officer or
| supervisor asks, with a reason, a legal basis and a step-up, on a
| confidential case with no request waiting or open; "How it was filed"
| shows where the latest request stands. Fixtures by the test superuser;
| the site itself as gms_staff, so RLS and the identity.* rules apply.
| Synthetic staff, filers and texts only.
*/

const CUR_REASON = 'Synthetic: the regional court asks who filed this complaint.';
const CUR_BASIS = 'Synthetic court order 14/2019';

/** A staff member who can sign in, with $roles across the region. */
function curStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cur';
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

/** $who's current authenticator code. */
function curCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** A case from the citizen site: confidential with $identity, anonymous without. */
function curCase(?ConfidentialIdentity $identity): string
{
    return app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'am', description: 'Synthetic complaint about a land office.', descriptionLanguage: 'am'),
        '492107',
        $identity,
    )->caseId;
}

/** Asks for an unseal with the step-up the case page takes first (issue #1169). */
function curAsk(StaffUser $user, string $caseId, string $reasonCode, string $reason, string $legalBasis): string
{
    test()->stepUp($user->id, UnsealRole::STEP_UP_ACTION, $caseId);

    return app(Unseal::class)->request($user, $caseId, $reasonCode, $reason, $legalBasis);
}

/** Runs $call as the test superuser, then goes back to gms_staff. */
function curAsOwner(Closure $call): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $call();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array<string, mixed>> the case's unseal requests as stored, oldest first */
function curStored(string $case): array
{
    return curAsOwner(fn () => array_map(fn (object $row): array => (array) $row, DB::select(
        'SELECT requested_by::text AS by, reason_code AS code, reason, legal_basis AS basis, status FROM identity.unseal_requests WHERE case_id = ? ORDER BY created_at, id',
        [$case],
    )));
}

/** Moves $request a day back: requests made in the test's one transaction share a time, and the newest must be plain. */
function curEarlier(string $request): void
{
    curAsOwner(fn () => DB::update("UPDATE identity.unseal_requests SET created_at = now() - interval '1 day' WHERE id = ?", [$request]));
}

/** Approves $request as the supervisor and the DPO. */
function curApprove(string $request, string $case): void
{
    test()->stepUp(test()->supervisor->id, UnsealRole::STEP_UP_ACTION, $case);
    app(Unseal::class)->decide(test()->supervisor, $request, UnsealRole::Supervisor, true);
    test()->stepUp(test()->dpo->id, UnsealRole::STEP_UP_ACTION, $case);
    app(Unseal::class)->decide(test()->dpo, $request, UnsealRole::Dpo, true);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cur');
    $this->approver = $this->staff('Approver Cur');
    $this->officer = curStaff('officer.cur@gms.invalid', ['case_officer']);
    $this->supervisor = curStaff('supervisor.cur@gms.invalid', ['supervisor']);
    $this->triage = curStaff('triage.cur@gms.invalid', ['triage_officer']);
    $this->dpo = curStaff('dpo.cur@gms.invalid', ['dpo', 'triage_officer']);
    $this->case = curCase(new ConfidentialIdentity(name: 'Synthetic Filer Cur-Test'));
    $this->anonymous = curCase(null);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers an unseal to a case officer or supervisor on a confidential case only', function () {
    $offered = fn (StaffUser $user, string $case): bool => (function () use ($user, $case): bool {
        $this->actingAs($user);
        $page = Livewire::test(CasePage::class, ['case' => $case])->assertDontSee('Unseal request');

        return $page->instance()->getAction('request_unseal')?->isVisible() === true;
    })->call($this);

    expect([$offered($this->officer, $this->case), $offered($this->supervisor, $this->case), $offered($this->triage, $this->case), $offered($this->dpo, $this->case)])
        ->toBe([true, true, false, false])
        ->and([$offered($this->officer, $this->anonymous), $offered($this->supervisor, $this->anonymous)])->toBe([false, false]);
});

it('asks for an unseal with a reason, a legal basis and a step-up, then shows where it stands', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('request_unseal')
        ->assertActionExists('request_unseal', fn (Action $a): bool => $a->getModalDescription() === 'The filer asked for their identity to stay sealed. A supervisor and the DPO, neither of them you, must both approve; then you alone may see who filed, once, within 24 hours, on the Unseal requests page. Every step is recorded in the audit log.'
            && $a->getLabel() === 'Ask to unseal who filed');

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('request_unseal', data: [...['reason_code' => 'court_order', 'reason' => CUR_REASON, 'legal_basis' => CUR_BASIS, 'step_up_code' => curCode($this->officer)], ...$data]);
    $try(['reason_code' => '', 'reason' => '', 'legal_basis' => '', 'step_up_code' => ''])
        ->assertHasActionErrors(['reason_code' => 'required', 'reason' => 'required', 'legal_basis' => 'required', 'step_up_code' => 'required']);
    $try(['reason_code' => 'police_letter'])->assertHasActionErrors(['reason_code' => 'in']);
    $try(['reason' => 'Too short', 'legal_basis' => 'ab'])->assertHasActionErrors(['reason' => 'min', 'legal_basis' => 'min']);
    $try(['reason' => str_repeat('x', 2001), 'legal_basis' => str_repeat('x', 501)])->assertHasActionErrors(['reason' => 'max', 'legal_basis' => 'max']);
    $code = curCode($this->officer);
    $try(['step_up_code' => $code === '000000' ? '111111' : '000000'])->assertNotified('That code is not right. Try the newest code.');
    expect(curStored($this->case))->toBe([]);

    $try(['reason' => str_repeat('x', 2000), 'legal_basis' => str_repeat('y', 500)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['How it was filed', 'Identity', 'Unseal request', 'Waiting for a supervisor and the DPO', 'Unseal requests', 'Language'])
        ->assertSee(UnsealPage::getUrl())
        ->assertActionHidden('request_unseal');

    expect(curStored($this->case))->toBe([['by' => $this->officer->id, 'code' => 'court_order', 'reason' => str_repeat('x', 2000), 'basis' => str_repeat('y', 500), 'status' => 'pending']])
        ->and(curAsOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'identity.unseal_requested' AND case_id = ?", [$this->case])))->toBe(1);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Waiting for a supervisor and the DPO')
        ->assertActionHidden('request_unseal');
});

it('offers a new request once the last one was rejected', function () {
    $request = curAsk($this->officer, $this->case, 'court_order', CUR_REASON, CUR_BASIS);
    $this->stepUp($this->dpo->id, UnsealRole::STEP_UP_ACTION, $this->case);
    app(Unseal::class)->decide($this->dpo, $request, UnsealRole::Dpo, false);
    curEarlier($request);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Unseal request', 'Rejected'])
        ->callAction('request_unseal', data: ['reason_code' => 'threat_to_life', 'reason' => CUR_REASON, 'legal_basis' => CUR_BASIS, 'step_up_code' => curCode($this->supervisor)])
        ->assertNotified('Saved')
        ->assertSee('Waiting for a supervisor and the DPO')
        ->assertDontSee('Rejected');

    expect(array_column(curStored($this->case), 'status'))->toBe(['rejected', 'pending'])
        ->and(array_column(curStored($this->case), 'code'))->toBe(['court_order', 'threat_to_life'])
        ->and(array_column(curStored($this->case), 'by'))->toBe([$this->officer->id, $this->supervisor->id]);
});

it('offers no request while an approval is open, and a new one once it ran out unused', function () {
    $request = curAsk($this->officer, $this->case, 'court_order', CUR_REASON, CUR_BASIS);
    curApprove($request, $this->case);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Approved: the person who asked may see the identity once')
        ->assertActionHidden('request_unseal');

    curAsOwner(fn () => DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '25 hours' WHERE id = ?", [$request]));
    curEarlier($request);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Unseal request', 'Expired unused'])
        ->assertActionVisible('request_unseal')
        ->callAction('request_unseal', data: ['reason_code' => 'other', 'reason' => CUR_REASON, 'legal_basis' => CUR_BASIS, 'step_up_code' => curCode($this->supervisor)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSee('Waiting for a supervisor and the DPO');

    expect(array_column(curStored($this->case), 'status'))->toBe(['expired', 'pending']);
});

it('refuses a second request made meanwhile on the same case', function () {
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('request_unseal');
    curAsk($this->officer, $this->case, 'court_order', CUR_REASON, CUR_BASIS);

    expect(fn () => curAsk($this->supervisor, $this->case, 'other', CUR_REASON, CUR_BASIS))
        ->toThrow(UnsealNotAllowed::class)
        ->and(CasePage::REFUSALS)->toContain(UnsealNotAllowed::class, UnsealNotFound::class, UnsealRefused::class);
    $page->call('$refresh')->assertActionHidden('request_unseal');
});
