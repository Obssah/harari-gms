<?php

use App\Actions\Access\RedeemStaffInvitation;
use App\Actions\Access\StaffAccountRequests;
use App\Actions\Access\StaffFactorResets;
use App\Actions\Messaging\SendStaffInvitations;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| A staff member who lost their authenticator app (ASVS V6.4.4; ADR-0034;
| Q229; issue #803). One administrator asks to reset another account, a
| second approves; approving clears the password, the authenticator and
| the recovery codes, ends the sessions and makes a one-use invitation to
| the account's own address, sent by the invitation sender. Synthetic names
| and addresses only; every test is rolled back.
*/

const FRS_PASSWORD = 'lantern above the eastern market';

beforeEach(function (): void {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['email'],
        'gms.staff_url' => 'https://staff.gms.test',
    ]);
    app()->forgetInstance(NoticeGateways::class);

    $this->granter = $this->staff('Synthetic Frs Granter');
    $this->approver = $this->staff('Synthetic Frs Approver');
    $this->asker = frsStaff('Synthetic Frs Asker', 'administrator');
    $this->decider = frsStaff('Synthetic Frs Decider', 'administrator');
    $this->person = frsStaff('Synthetic Frs Officer', 'case_officer');
    frsSignedUp($this->person->id);
});

function frsStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, ?, 'region', ?, ?, now() - interval '1 day')",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Gives the account a password, an authenticator, two recovery codes, a lock and failed sign-ins. */
function frsSignedUp(string $id): void
{
    DB::update(
        "UPDATE access.staff_users SET password_hash = 'synthetic-hash-frs', app_authentication_secret_enc = 'p2v1.synthetic-sealed-secret-frs',
                mfa_confirmed_at = now() - interval '30 days', locked_at = now(), failed_sign_ins = 5,
                sessions_valid_after = now() - interval '30 days'
          WHERE id = ?",
        [$id],
    );
    DB::insert(
        "INSERT INTO access.mfa_recovery_codes (staff_user_id, code_hash) VALUES (?, 'synthetic-code-frs-1'), (?, 'synthetic-code-frs-2')",
        [$id, $id],
    );
}

function frsResets(): StaffFactorResets
{
    return app(StaffFactorResets::class);
}

/** Asks as $asker (the asker by default), with a fresh step-up. */
function frsRequest(?StaffUser $asker = null, ?string $staffId = null, string $reason = 'Synthetic: lost the phone with the authenticator.'): string
{
    $asker ??= test()->asker;
    test()->stepUp($asker->id, StaffFactorResets::REQUEST_STEP_UP, null);

    return frsResets()->request($asker, $staffId ?? test()->person->id, $reason, '10.20.0.31');
}

/** Decides as $decider (the decider by default), with a fresh step-up. */
function frsDecide(string $reset, bool $approve, ?string $reason = null, ?StaffUser $decider = null): ?string
{
    $decider ??= test()->decider;
    test()->stepUp($decider->id, StaffFactorResets::APPROVE_STEP_UP, null);

    return frsResets()->decide($decider, $reset, $approve, $reason, '10.20.0.32');
}

function frsAccount(): object
{
    return DB::selectOne('SELECT * FROM access.staff_users WHERE id = ?', [test()->person->id]);
}

/** Runs the sender once, as gms_worker. */
function frsSend(): void
{
    try {
        DB::transaction(function (): void {
            DB::statement('SET LOCAL ROLE gms_worker');
            app(SendStaffInvitations::class)->handle();
        });
    } finally {
        DB::statement('RESET ROLE');
    }
}

function frsGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('email');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

function frsToken(object $invitation): string
{
    return (string) app(VaultCipher::class)->open($invitation->wrapped_dek, ['contact_enc' => $invitation->contact_enc, 'token_enc' => $invitation->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations')['token_enc'];
}

/** The undelivered-invitation alert's count for $who, now. */
function frsAlertTries(StaffUser $who): ?int
{
    DB::beginTransaction();
    try {
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$who->id]);
        $tries = DB::scalar("SELECT tries FROM messaging.staff_system_alerts_at(clock_timestamp()) WHERE kind = 'invitations_not_delivered'");
    } finally {
        DB::rollBack();
    }

    return $tries === null ? null : (int) $tries;
}

it('clears the password, the authenticator, the recovery codes, the lock and the sessions on approval, and keeps the roles', function (): void {
    $reset = frsRequest();
    $before = frsAccount();
    $invitation = frsDecide($reset, true);

    $account = frsAccount();
    expect($account->password_hash)->toBeNull()
        ->and($account->app_authentication_secret_enc)->toBeNull()
        ->and($account->mfa_confirmed_at)->toBeNull()
        ->and($account->locked_at)->toBeNull()
        ->and($account->failed_sign_ins)->toBe(0)
        ->and($account->status)->toBe('active')
        ->and($account->sessions_valid_after > $before->sessions_valid_after)->toBeTrue()
        ->and(DB::scalar('SELECT count(*) FROM access.mfa_recovery_codes WHERE staff_user_id = ?', [$this->person->id]))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ? AND role = 'case_officer'", [$this->person->id]))->toBe(1);

    $row = DB::selectOne('SELECT * FROM access.staff_invitations WHERE id = ?', [$invitation]);
    expect($row->staff_user_id)->toBe($this->person->id)
        ->and($row->factor_reset_id)->toBe($reset)
        ->and($row->account_request_id)->toBeNull()
        ->and($row->token_hash)->toBe(hash('sha256', frsToken($row)));

    $decided = DB::selectOne('SELECT decision, decided_by, decision_reason FROM access.factor_resets WHERE id = ?', [$reset]);
    expect($decided->decision)->toBe('approved')
        ->and($decided->decided_by)->toBe($this->decider->id)
        ->and($decided->decision_reason)->toBeNull();
});

it('records who asked and who approved, with the address only as the source, never the e-mail or the token', function (): void {
    $reset = frsRequest();
    $invitation = frsDecide($reset, true);

    $events = DB::select('SELECT action, actor_ref, data, source_ip FROM audit.events WHERE subject = ? ORDER BY id', ['access.factor_resets:'.$reset]);
    expect(array_map(fn (object $e): string => $e->action, $events))->toBe(['access.factor_reset_requested', 'access.factor_reset'])
        ->and($events[0]->actor_ref)->toBe($this->asker->id)
        ->and(json_decode($events[0]->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['staff_user_id' => $this->person->id])
        ->and($events[0]->source_ip)->toBe('10.20.0.31')
        ->and($events[1]->actor_ref)->toBe($this->decider->id)
        ->and(json_decode($events[1]->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['requested_by' => $this->asker->id, 'invitation_id' => $invitation, 'staff_user_id' => $this->person->id])
        ->and($events[1]->source_ip)->toBe('10.20.0.32');

    $all = (string) DB::scalar("SELECT string_agg(data::text, ' ') FROM audit.events WHERE subject = ?", ['access.factor_resets:'.$reset]);
    expect($all)->not->toContain($this->person->email)
        ->and($all)->not->toContain(frsToken(DB::selectOne('SELECT * FROM access.staff_invitations WHERE id = ?', [$invitation])));
});

it('sends the link to the account\'s own address, and the person chooses a new password with it once', function (): void {
    $invitation = frsDecide(frsRequest(), true);
    $token = frsToken(DB::selectOne('SELECT * FROM access.staff_invitations WHERE id = ?', [$invitation]));

    frsSend();
    expect(frsGateway()->sent)->toHaveCount(1)
        ->and(frsGateway()->sent[0]->to)->toBe($this->person->email)
        ->and(DB::scalar('SELECT sent_at FROM access.staff_invitations WHERE id = ?', [$invitation]))->not->toBeNull();

    expect(app(RedeemStaffInvitation::class)->handle($token, FRS_PASSWORD, FRS_PASSWORD))->toBe($this->person->id)
        ->and(frsAccount()->password_hash)->toStartWith('$argon2id$')
        ->and(frsAccount()->app_authentication_secret_enc)->toBeNull();
});

it('rejects with a reason and changes nothing on the account', function (): void {
    $reset = frsRequest();

    expect(fn () => frsDecide($reset, false))->toThrow(InvalidArgumentException::class);
    expect(frsDecide($reset, false, 'Synthetic: could not reach the person by telephone.'))->toBeNull();

    $account = frsAccount();
    expect($account->password_hash)->toBe('synthetic-hash-frs')
        ->and($account->app_authentication_secret_enc)->toBe('p2v1.synthetic-sealed-secret-frs')
        ->and(DB::scalar('SELECT count(*) FROM access.mfa_recovery_codes WHERE staff_user_id = ?', [$this->person->id]))->toBe(2)
        ->and(DB::scalar('SELECT count(*) FROM access.staff_invitations WHERE staff_user_id = ?', [$this->person->id]))->toBe(0)
        ->and(DB::scalar('SELECT action FROM audit.events WHERE subject = ? ORDER BY id DESC LIMIT 1', ['access.factor_resets:'.$reset]))->toBe('access.factor_reset_rejected');

    expect(fn () => frsDecide($reset, true))->toThrow(RoleChangeNotFound::class);
});

it('refuses a request by a non-administrator, for one\'s own account, without a reason, or for a missing account', function (): void {
    $clerk = frsStaff('Synthetic Frs Clerk', 'case_officer');
    expect(fn () => frsRequest($clerk))->toThrow(RoleChangeRefused::class)
        ->and(fn () => frsRequest(staffId: $this->asker->id))->toThrow(RoleChangeRefused::class, 'own account')
        ->and(fn () => frsRequest(reason: 'short'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => frsRequest(staffId: '019a0000-0000-7000-8000-000000000000'))->toThrow(RoleChangeNotFound::class)
        ->and(DB::scalar('SELECT count(*) FROM access.factor_resets'))->toBe(0);
});

it('refuses a request for an account disabled, with no password yet, or with a reset waiting already', function (): void {
    frsRequest();
    expect(fn () => frsRequest())->toThrow(RoleChangeNotAllowed::class);

    $other = frsStaff('Synthetic Frs Newcomer', 'case_officer');
    expect(fn () => frsRequest(staffId: $other->id))->toThrow(RoleChangeNotAllowed::class);

    frsSignedUp($other->id);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$other->id]);
    expect(fn () => frsRequest(staffId: $other->id))->toThrow(RoleChangeNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM access.factor_resets'))->toBe(1);
});

it('takes a fresh step-up for each step, named for that step', function (): void {
    expect(fn () => frsResets()->request($this->asker, $this->person->id, 'Synthetic: lost the phone with the authenticator.'))->toThrow(StepUpRequired::class);

    $this->stepUp($this->asker->id, StaffFactorResets::APPROVE_STEP_UP, null);
    expect(fn () => frsResets()->request($this->asker, $this->person->id, 'Synthetic: lost the phone with the authenticator.'))->toThrow(StepUpRequired::class);

    $reset = frsRequest();
    $this->stepUp($this->decider->id, StaffFactorResets::REQUEST_STEP_UP, null);
    expect(fn () => frsResets()->decide($this->decider, $reset, true))->toThrow(StepUpRequired::class)
        ->and(DB::scalar('SELECT decision FROM access.factor_resets WHERE id = ?', [$reset]))->toBeNull();
});

it('lets only a second administrator decide: never the one who asked, the person or a non-administrator', function (): void {
    $admin = frsStaff('Synthetic Frs Admin Person', 'administrator');
    frsSignedUp($admin->id);
    $reset = frsRequest(staffId: $admin->id);

    expect(fn () => frsDecide($reset, true, decider: $this->asker))->toThrow(RoleChangeRefused::class)
        ->and(fn () => frsDecide($reset, true, decider: $admin))->toThrow(RoleChangeRefused::class)
        ->and(fn () => frsDecide($reset, true, decider: $this->person))->toThrow(RoleChangeRefused::class)
        ->and(DB::scalar('SELECT decision FROM access.factor_resets WHERE id = ?', [$reset]))->toBeNull();

    expect(frsDecide($reset, true))->toBeString();
});

it('lists the resets and the accounts to reset to administrators only', function (): void {
    $reset = frsRequest();

    $rows = frsResets()->list($this->decider);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($reset)
        ->and($rows[0]['staff_name'])->toBe('Synthetic Frs Officer')
        ->and($rows[0]['requested_by_name'])->toBe('Synthetic Frs Asker')
        ->and($rows[0]['decision'])->toBeNull();

    $accounts = frsResets()->resettable($this->asker);
    expect($accounts)->toHaveKey($this->person->id)
        ->and($accounts)->not->toHaveKey($this->asker->id)
        ->and($accounts)->not->toHaveKey($this->decider->id);

    try {
        DB::statement('SET ROLE gms_staff');
        expect(frsResets()->list($this->person))->toBe([]);
    } finally {
        DB::statement('RESET ROLE');
    }
});

it('keeps reset invitations off the account requests, counts an undelivered one in the alert, and holds a resend while one can be used', function (): void {
    $requests = app(StaffAccountRequests::class);
    $this->stepUp($this->asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $request = $requests->request($this->asker, 'Synthetic Joining Officer', 'joining.frs@gms.invalid', 'Synthetic: joins the Jugol office.', null);
    $this->stepUp($this->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);
    $joiner = (string) $requests->decide($this->decider, $request, true, null, null);
    $first = DB::selectOne('SELECT * FROM access.staff_invitations WHERE account_request_id = ?', [$request]);
    app(RedeemStaffInvitation::class)->handle(frsToken($first), FRS_PASSWORD, FRS_PASSWORD);

    $invitation = frsDecide(frsRequest(staffId: $joiner), true);
    expect($requests->invitationStates($this->asker)[$request]['state'])->toBe('used');

    $this->stepUp($this->asker->id, StaffAccountRequests::RESEND_STEP_UP, null);
    expect(fn () => $requests->resend($this->asker, $request))->toThrow(RoleChangeNotAllowed::class);

    expect(frsAlertTries($this->asker))->toBeNull();
    DB::update('UPDATE access.staff_invitations SET given_up_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL WHERE id = ?', [$invitation]);
    expect(frsAlertTries($this->asker))->toBe(1);
});

it('holds every invitation to exactly one account request or one reset', function (): void {
    $invitation = frsDecide(frsRequest(), true);

    expect(fn () => DB::update('UPDATE access.staff_invitations SET factor_reset_id = NULL WHERE id = ?', [$invitation]))
        ->toThrow(QueryException::class, 'staff_invitations');
});

it('says in the e-mail that the sign-in was reset, not that an account was made (issue #805)', function (): void {
    $invitation = frsDecide(frsRequest(), true);
    $token = frsToken(DB::selectOne('SELECT * FROM access.staff_invitations WHERE id = ?', [$invitation]));

    frsSend();
    $message = frsGateway()->sent[0];

    expect($message->subject)->toBe('Your Harari GMS sign-in was reset')
        ->and($message->text)->toContain('https://staff.gms.test/invitation/'.$token, 'reset the sign-in', 'no longer work', 'within 24 hours', 'call your administrator')
        ->and($message->text)->not->toContain('has been made for you')
        ->and($message->subject)->not->toContain($token);
});

it('tells the sender which invitation is for a new account and which for a reset (issue #805)', function (): void {
    $requests = app(StaffAccountRequests::class);
    $this->stepUp($this->asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $request = $requests->request($this->asker, 'Synthetic Joining Officer', 'joining.frs@gms.invalid', 'Synthetic: joins the Jugol office.', null);
    $this->stepUp($this->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);
    $joiner = (string) $requests->decide($this->decider, $request, true, null, null);
    frsDecide(frsRequest(), true);

    try {
        $claimed = DB::transaction(function (): array {
            DB::statement('SET LOCAL ROLE gms_worker');

            return DB::select('SELECT id, kind FROM access.claim_staff_invitations(10) ORDER BY kind');
        });
    } finally {
        DB::statement('RESET ROLE');
    }

    expect(array_map(fn (object $c): array => [DB::scalar('SELECT staff_user_id FROM access.staff_invitations WHERE id = ?', [$c->id]), $c->kind], $claimed))
        ->toBe([[$joiner, 'account'], [$this->person->id, 'reset']]);
});

/** Resends the reset's link as the asker, with a fresh step-up. */
function frsResend(string $reset): string
{
    test()->stepUp(test()->asker->id, StaffFactorResets::RESEND_STEP_UP, null);

    return frsResets()->resend(test()->asker, $reset, '10.20.0.33');
}

it('shows what became of each reset\'s link, with no token or address (issue #807)', function (): void {
    $reset = frsRequest();
    expect(frsResets()->invitationStates($this->asker))->toBe([]);

    $invitation = frsDecide($reset, true);
    $states = frsResets()->invitationStates($this->asker);
    expect($states[$reset]['state'])->toBe('waiting')
        ->and(array_keys($states[$reset]))->toBe(['state', 'expires_at']);

    frsSend();
    expect(frsResets()->invitationStates($this->asker)[$reset]['state'])->toBe('sent');

    DB::update("UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE id = ?", [$invitation]);
    expect(frsResets()->invitationStates($this->asker)[$reset]['state'])->toBe('expired');

    $clerk = frsStaff('Synthetic Frs Clerk', 'case_officer');
    expect(fn () => frsResets()->invitationStates($clerk))->toThrow(QueryException::class, 'only an administrator');
});

it('resends an expired or undelivered link to the account\'s own address, never one that can still be used (issue #807)', function (): void {
    $reset = frsRequest();
    $old = frsDecide($reset, true);
    expect(fn () => frsResend($reset))->toThrow(RoleChangeNotAllowed::class);

    DB::update('UPDATE access.staff_invitations SET given_up_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL WHERE id = ?', [$old]);
    $new = frsResend($reset);
    $row = DB::selectOne('SELECT * FROM access.staff_invitations WHERE id = ?', [$new]);
    expect($row->factor_reset_id)->toBe($reset)
        ->and($row->staff_user_id)->toBe($this->person->id)
        ->and(frsResets()->invitationStates($this->asker)[$reset]['state'])->toBe('waiting');

    $event = DB::selectOne("SELECT actor_ref, data, source_ip FROM audit.events WHERE action = 'access.invitation_resent' AND subject = ?", ['access.staff_invitations:'.$new]);
    expect($event->actor_ref)->toBe($this->asker->id)
        ->and(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['replaces' => $old, 'staff_user_id' => $this->person->id, 'factor_reset_id' => $reset])
        ->and($event->source_ip)->toBe('10.20.0.33');

    $token = frsToken($row);
    frsSend();
    expect(frsGateway()->sent[0]->to)->toBe($this->person->email)
        ->and(frsGateway()->sent[0]->subject)->toBe('Your Harari GMS sign-in was reset');
    app(RedeemStaffInvitation::class)->handle($token, FRS_PASSWORD, FRS_PASSWORD);
    expect(frsResets()->invitationStates($this->asker)[$reset]['state'])->toBe('used');
});

it('refuses a resend without its own fresh step-up, by a non-administrator, for a reset not approved, or once the account has its password (issue #807)', function (): void {
    $pending = frsRequest();
    expect(fn () => frsResets()->resend($this->asker, $pending))->toThrow(RoleChangeNotFound::class);

    $other = frsStaff('Synthetic Frs Second Officer', 'case_officer');
    frsSignedUp($other->id);
    $reset = frsRequest(staffId: $other->id);
    $invitation = frsDecide($reset, true);
    DB::update("UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE id = ?", [$invitation]);

    expect(fn () => frsResets()->resend($this->asker, $reset))->toThrow(StepUpRequired::class);
    $this->stepUp($this->asker->id, StaffAccountRequests::RESEND_STEP_UP, null);
    expect(fn () => frsResets()->resend($this->asker, $reset))->toThrow(StepUpRequired::class);

    $this->stepUp($this->person->id, StaffFactorResets::RESEND_STEP_UP, null);
    expect(fn () => frsResets()->resend($this->person, $reset))->toThrow(RoleChangeRefused::class);

    DB::update("UPDATE access.staff_users SET password_hash = 'synthetic-hash-frs' WHERE id = ?", [$other->id]);
    expect(fn () => frsResend($reset))->toThrow(RoleChangeNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM access.staff_invitations WHERE factor_reset_id = ?', [$reset]))->toBe(1);
});
