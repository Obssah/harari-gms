<?php

use App\Actions\Access\RedeemStaffInvitation;
use App\Actions\Access\StaffAccountRequests;
use App\Domain\Access\InvitationNotUsable;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/*
| New staff accounts by invitation, part a (ASVS V6.4.1; ADR-0033; Q224;
| issue #793): one administrator asks, a second approves, and the joiner
| sets their own password with a one-use link valid 24 hours that no
| administrator sees. Synthetic names, addresses and passwords only.
*/

const INV_EMAIL = 'new.officer@synthetic.gms.test';
const INV_REASON = 'Synthetic: joins the Harar city office.';
const INV_PASSWORD = 'quiet river behind the old gate';

beforeEach(function (): void {
    $granter = $this->staff('Synthetic Granter');
    $approver = $this->staff('Synthetic Approver');
    $this->asker = invAdmin('Synthetic Asking Admin', $granter, $approver);
    $this->decider = invAdmin('Synthetic Deciding Admin', $granter, $approver);
    $this->requests = app(StaffAccountRequests::class);
});

function invAdmin(string $name, string $granter, string $approver): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, 'administrator', 'region', ?, ?, now() - interval '1 day')",
        [$id, $granter, $approver],
    );

    return StaffUser::query()->findOrFail($id);
}

function invAsk(?StaffUser $by = null, string $email = INV_EMAIL): string
{
    $by ??= test()->asker;
    test()->stepUp($by->id, StaffAccountRequests::REQUEST_STEP_UP, null);

    return test()->requests->request($by, 'Synthetic New Officer', $email, INV_REASON, '10.20.0.5');
}

function invApprove(string $requestId, ?StaffUser $by = null): ?string
{
    $by ??= test()->decider;
    test()->stepUp($by->id, StaffAccountRequests::APPROVE_STEP_UP, null);

    return test()->requests->decide($by, $requestId, true, null, '10.20.0.6');
}

/** The invitation's token, opened as the sender would. */
function invToken(string $staffId): string
{
    $row = DB::selectOne('SELECT wrapped_dek, contact_enc, token_enc FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]);
    $open = app(VaultCipher::class)->open($row->wrapped_dek, ['contact_enc' => $row->contact_enc, 'token_enc' => $row->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations');

    return (string) $open['token_enc'];
}

it('makes an account with no password and a sealed 24-hour invitation once a second administrator approves', function (): void {
    $request = invAsk();
    $staffId = invApprove($request);

    $user = StaffUser::query()->findOrFail($staffId);
    $inv = DB::selectOne('SELECT token_hash, extract(epoch FROM expires_at - created_at)::int AS valid_for, used_at, wrapped_dek, contact_enc, token_enc FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]);
    $row = DB::selectOne('SELECT decision, decided_by, requested_by FROM access.account_requests WHERE id = ?', [$request]);
    $opened = app(VaultCipher::class)->open($inv->wrapped_dek, ['contact_enc' => $inv->contact_enc, 'token_enc' => $inv->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations');
    $events = DB::select("SELECT action, actor_ref, data::text AS data FROM audit.events WHERE action IN ('access.account_requested', 'access.account_created') ORDER BY id");

    expect($user->status)->toBe('active')
        ->and($user->email)->toBe(INV_EMAIL)
        ->and($user->password_hash)->toBeNull()
        ->and($row->decision)->toBe('approved')
        ->and($row->requested_by)->toBe($this->asker->id)
        ->and($row->decided_by)->toBe($this->decider->id)
        ->and($inv->valid_for)->toBe(86400)
        ->and($inv->used_at)->toBeNull()
        ->and($opened['contact_enc'])->toBe(INV_EMAIL)
        ->and(strlen((string) $opened['token_enc']))->toBe(43)
        ->and($inv->token_hash)->toBe(hash('sha256', (string) $opened['token_enc']))
        ->and($inv->token_enc)->not->toContain((string) $opened['token_enc'])
        ->and(array_column($events, 'action'))->toBe(['access.account_requested', 'access.account_created'])
        ->and($events[1]->actor_ref)->toBe($this->decider->id)
        ->and($events[0]->data.$events[1]->data)->not->toContain(INV_EMAIL)
        ->and($events[0]->data.$events[1]->data)->not->toContain($inv->token_hash);
});

it('lets the joiner set their own password once, and wipes the sealed link', function (): void {
    $staffId = invApprove(invAsk());
    $token = invToken($staffId);

    $redeemed = app(RedeemStaffInvitation::class)->handle($token, INV_PASSWORD, INV_PASSWORD, '10.20.0.9');

    $user = StaffUser::query()->findOrFail($staffId);
    $inv = DB::selectOne('SELECT used_at, wrapped_dek, contact_enc, token_enc FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]);
    $event = DB::selectOne("SELECT actor_kind, actor_ref, source_ip::text AS ip FROM audit.events WHERE action = 'auth.invitation_used'");

    expect($redeemed)->toBe($staffId)
        ->and(Hash::check(INV_PASSWORD, (string) $user->password_hash))->toBeTrue()
        ->and(str_starts_with((string) $user->getRawOriginal('password_hash'), '$argon2id$'))->toBeTrue()
        ->and($user->mfa_confirmed_at)->toBeNull()
        ->and($inv->used_at)->not->toBeNull()
        ->and([$inv->wrapped_dek, $inv->contact_enc, $inv->token_enc])->toBe([null, null, null])
        ->and($event->actor_kind)->toBe('staff')
        ->and($event->actor_ref)->toBe($staffId)
        ->and($event->ip)->toBe('10.20.0.9/32');

    expect(fn () => app(RedeemStaffInvitation::class)->handle($token, 'another long passphrase here', 'another long passphrase here'))
        ->toThrow(InvitationNotUsable::class);
});

it('refuses an expired, unknown or disabled account\'s link alike, and changes nothing', function (string $case): void {
    $staffId = invApprove(invAsk());
    $token = invToken($staffId);

    match ($case) {
        'expired' => DB::update("UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE staff_user_id = ?", [$staffId]),
        'disabled' => DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$staffId]),
        'unknown' => $token = strrev($token),
    };

    expect(fn () => app(RedeemStaffInvitation::class)->handle($token, INV_PASSWORD, INV_PASSWORD))
        ->toThrow(InvitationNotUsable::class, 'cannot be used');

    expect(DB::scalar('SELECT password_hash FROM access.staff_users WHERE id = ?', [$staffId]))->toBeNull()
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'auth.invitation_used'"))->toBe(0);
})->with(['expired', 'unknown', 'disabled']);

it('keeps the link when the password does not meet the staff rule', function (string $password, string $again): void {
    $staffId = invApprove(invAsk());

    expect(fn () => app(RedeemStaffInvitation::class)->handle(invToken($staffId), $password, $again))
        ->toThrow(ValidationException::class);

    expect(DB::scalar('SELECT used_at FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]))->toBeNull()
        ->and(DB::scalar('SELECT password_hash FROM access.staff_users WHERE id = ?', [$staffId]))->toBeNull();
})->with([
    'too short' => ['short1', 'short1'],
    'breached' => ['password123', 'password123'],
    'typed differently' => [INV_PASSWORD, INV_PASSWORD.'!'],
]);

it('lets nobody decide their own request, and only administrators ask', function (): void {
    $request = invAsk();

    expect(fn () => invApprove($request, $this->asker))->toThrow(RoleChangeRefused::class);

    $officer = StaffUser::query()->findOrFail($this->staff('Synthetic Plain Officer'));
    expect(fn () => invAsk($officer, 'other.joiner@synthetic.gms.test'))->toThrow(RoleChangeRefused::class)
        ->and(DB::scalar('SELECT decision FROM access.account_requests WHERE id = ?', [$request]))->toBeNull();
});

it('needs a fresh step-up to ask and to decide', function (): void {
    expect(fn () => $this->requests->request($this->asker, 'Synthetic New Officer', INV_EMAIL, INV_REASON))
        ->toThrow(StepUpRequired::class);

    $request = invAsk();
    expect(fn () => $this->requests->decide($this->decider, $request, true))->toThrow(StepUpRequired::class);
});

it('rejects with a reason and makes no account', function (): void {
    $request = invAsk();
    $this->stepUp($this->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);

    expect($this->requests->decide($this->decider, $request, false, 'Synthetic: no such post in that office.'))->toBeNull()
        ->and((int) DB::scalar('SELECT count(*) FROM access.staff_users WHERE email = ?', [INV_EMAIL]))->toBe(0)
        ->and((int) DB::scalar('SELECT count(*) FROM access.staff_invitations'))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.account_request_rejected'"))->toBe(1);

    $again = invAsk();
    $this->stepUp($this->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);
    expect(fn () => $this->requests->decide($this->decider, $again, false, ''))->toThrow(InvalidArgumentException::class);
});

it('refuses an address that has an account, or a second pending request for it', function (): void {
    expect(fn () => invAsk(null, $this->asker->email))->toThrow(RoleChangeNotAllowed::class);

    invAsk();
    expect(fn () => invAsk(null, strtoupper(INV_EMAIL)))->toThrow(RoleChangeNotAllowed::class);
});

it('refuses a request that is not pending', function (): void {
    $request = invAsk();
    invApprove($request);

    expect(fn () => invApprove($request))->toThrow(RoleChangeNotFound::class);
});

it('keeps the invitations from every runtime role, and lets no administrator set another person\'s password', function (): void {
    $staffId = invApprove(invAsk());

    expect(fn () => $this->asRole('gms_staff', $this->decider->id, fn () => DB::select('SELECT token_hash FROM access.staff_invitations')))
        ->toThrow(QueryException::class, 'permission denied');

    $changed = $this->asRole('gms_staff', $this->decider->id, function () use ($staffId): int {
        try {
            return DB::update("UPDATE access.staff_users SET password_hash = '\$argon2id\$v=19\$m=65536,t=4,p=1\$c2FsdA\$aGFzaA' WHERE id = ?", [$staffId]);
        } catch (QueryException) {
            return -1;
        }
    });

    expect($changed)->toBeLessThan(1)
        ->and(DB::scalar('SELECT password_hash FROM access.staff_users WHERE id = ?', [$staffId]))->toBeNull();
});
