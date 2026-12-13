<?php

use App\Actions\Access\RedeemStaffInvitation;
use App\Actions\Access\StaffAccountRequests;
use App\Actions\Messaging\SendStaffInvitations;
use App\Domain\Access\InvitationNotUsable;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| New staff accounts by invitation, part c: what became of each
| invitation, and a resend once it has expired or was not delivered
| (ADR-0033; Q227; issue #799). Accounts are made as in part a; the sender
| runs as gms_worker with a fake gateway. Synthetic names and addresses
| only; every test is rolled back.
*/

const IRS_PASSWORD = 'quiet river behind the old gate';

beforeEach(function (): void {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['email'],
        'gms.staff_url' => 'https://staff.gms.test',
    ]);
    app()->forgetInstance(NoticeGateways::class);

    $this->granter = $this->staff('Synthetic Irs Granter');
    $this->approver = $this->staff('Synthetic Irs Approver');
    $this->asker = irsAdmin('Synthetic Irs Asker');
    $this->decider = irsAdmin('Synthetic Irs Decider');
    $requests = app(StaffAccountRequests::class);
    $this->stepUp($this->asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $this->request = $requests->request($this->asker, 'Synthetic Joining Officer', 'joining.irs@gms.invalid', 'Synthetic: joins the Jugol office.', null);
    $this->stepUp($this->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);
    $this->joiner = (string) $requests->decide($this->decider, $this->request, true, null, null);
});

function irsAdmin(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, 'administrator', 'region', ?, ?, now() - interval '1 day')",
        [$id, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** The state the page would show for the request. */
function irsState(?StaffUser $admin = null): ?string
{
    return app(StaffAccountRequests::class)->invitationStates($admin ?? test()->asker)[test()->request]['state'] ?? null;
}

/** Resends as the asker, with a fresh step-up. */
function irsResend(): string
{
    test()->stepUp(test()->asker->id, StaffAccountRequests::RESEND_STEP_UP, null);

    return app(StaffAccountRequests::class)->resend(test()->asker, test()->request, '10.20.0.9');
}

/** @return list<object> the request's invitations, oldest first */
function irsInvitations(): array
{
    return DB::select('SELECT * FROM access.staff_invitations WHERE account_request_id = ? ORDER BY created_at, id', [test()->request]);
}

/** Moves every invitation of the request 25 hours into the past. */
function irsExpire(): void
{
    DB::update(
        "UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours'
          WHERE account_request_id = ?",
        [test()->request],
    );
}

/** Runs the sender once, as gms_worker. */
function irsSend(): void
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

function irsToken(object $invitation): string
{
    return (string) app(VaultCipher::class)->open($invitation->wrapped_dek, ['contact_enc' => $invitation->contact_enc, 'token_enc' => $invitation->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations')['token_enc'];
}

it('shows each invitation as waiting, sent, expired, given up or used, with no token or address', function (): void {
    expect(irsState())->toBe('waiting');
    $states = app(StaffAccountRequests::class)->invitationStates($this->asker);
    expect(array_keys($states[$this->request]))->toBe(['state', 'expires_at']);

    irsSend();
    expect(irsState())->toBe('sent');

    irsExpire();
    expect(irsState())->toBe('expired');

    DB::update('UPDATE access.staff_invitations SET sent_at = NULL, given_up_at = now() WHERE account_request_id = ?', [$this->request]);
    expect(irsState())->toBe('given_up');
});

it('shows a used invitation as used', function (): void {
    $token = irsToken(irsInvitations()[0]);
    app(RedeemStaffInvitation::class)->handle($token, IRS_PASSWORD, IRS_PASSWORD);

    expect(irsState())->toBe('used');
});

it('refuses the states to anyone but an administrator', function (): void {
    $clerk = StaffUser::query()->findOrFail($this->staff('Synthetic Irs Clerk'));

    expect(fn () => app(StaffAccountRequests::class)->invitationStates($clerk))->toThrow(QueryException::class, 'only an administrator');
});

it('refuses a resend while the invitation can still be used, waiting or sent', function (): void {
    expect(fn () => irsResend())->toThrow(RoleChangeNotAllowed::class);
    irsSend();
    expect(fn () => irsResend())->toThrow(RoleChangeNotAllowed::class)
        ->and(irsInvitations())->toHaveCount(1);
});

it('resends an expired invitation to the approved address; the sender sends it, the new link works and the old one does not', function (): void {
    irsSend();
    $old = irsInvitations()[0];
    irsExpire();

    $new = irsResend();
    $invitations = irsInvitations();
    expect($invitations)->toHaveCount(2)
        ->and($invitations[1]->id)->toBe($new)
        ->and($invitations[1]->staff_user_id)->toBe($this->joiner)
        ->and(irsState())->toBe('waiting');
    $token = irsToken($invitations[1]);

    $event = DB::selectOne("SELECT actor_ref, data, source_ip FROM audit.events WHERE action = 'access.invitation_resent' AND subject = ?", ['access.staff_invitations:'.$new]);
    expect($event->actor_ref)->toBe($this->asker->id)
        ->and(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['replaces' => $old->id, 'staff_user_id' => $this->joiner, 'account_request_id' => $this->request])
        ->and($event->source_ip)->toBe('10.20.0.9');

    irsSend();
    expect(irsState())->toBe('sent');
    expect(fn () => app(RedeemStaffInvitation::class)->handle(str_repeat('A', 43), IRS_PASSWORD, IRS_PASSWORD))->toThrow(InvitationNotUsable::class);
    app(RedeemStaffInvitation::class)->handle($token, IRS_PASSWORD, IRS_PASSWORD);
    expect(irsState())->toBe('used');
});

it('resends an invitation the sender gave up on', function (): void {
    DB::update('UPDATE access.staff_invitations SET given_up_at = now(), wrapped_dek = NULL, contact_enc = NULL, token_enc = NULL WHERE account_request_id = ?', [$this->request]);

    irsResend();

    expect(irsInvitations())->toHaveCount(2)
        ->and(irsState())->toBe('waiting');
});

it('refuses a resend without a fresh step-up, by anyone but an administrator, and for an account disabled or with its password', function (): void {
    irsExpire();

    expect(fn () => app(StaffAccountRequests::class)->resend($this->asker, $this->request))->toThrow(StepUpRequired::class);

    $clerk = StaffUser::query()->findOrFail($this->staff('Synthetic Irs Clerk'));
    $this->stepUp($clerk->id, StaffAccountRequests::RESEND_STEP_UP, null);
    expect(fn () => app(StaffAccountRequests::class)->resend($clerk, $this->request))->toThrow(RoleChangeRefused::class);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->joiner]);
    expect(fn () => irsResend())->toThrow(RoleChangeNotAllowed::class);

    DB::update("UPDATE access.staff_users SET status = 'active', disabled_at = NULL, password_hash = 'synthetic-hash-irs' WHERE id = ?", [$this->joiner]);
    expect(fn () => irsResend())->toThrow(RoleChangeNotAllowed::class)
        ->and(irsInvitations())->toHaveCount(1);
});

it('names the step-up for a resend on its own', function (): void {
    irsExpire();
    $this->stepUp($this->asker->id, StaffAccountRequests::APPROVE_STEP_UP, null);

    expect(fn () => app(StaffAccountRequests::class)->resend($this->asker, $this->request))->toThrow(StepUpRequired::class)
        ->and(irsInvitations())->toHaveCount(1);
});
