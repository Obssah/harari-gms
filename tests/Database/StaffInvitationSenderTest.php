<?php

use App\Actions\Access\RedeemStaffInvitation;
use App\Actions\Access\StaffAccountRequests;
use App\Actions\Messaging\SendStaffInvitations;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\StaffSiteAddressMissing;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| New staff accounts by invitation, part b: the sender e-mails the link
| (ADR-0033; Q225; issue #795). The accounts are made as in part a; the
| sender runs as gms_worker with a fake gateway. Synthetic names and
| addresses only; every test is rolled back.
*/

const ISN_EMAIL = 'joining.officer@synthetic.gms.test';

const ISN_SITE = 'https://staff.gms.test';

beforeEach(function (): void {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['email'],
        'gms.staff_url' => ISN_SITE,
    ]);
    app()->forgetInstance(NoticeGateways::class);

    $granter = $this->staff('Synthetic Isn Granter');
    $approver = $this->staff('Synthetic Isn Approver');
    $this->isnAdmins = [isnAdmin('Synthetic Isn Asker', $granter, $approver), isnAdmin('Synthetic Isn Decider', $granter, $approver)];
    $this->joiner = isnInvite(ISN_EMAIL);
});

function isnAdmin(string $name, string $granter, string $approver): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, 'administrator', 'region', ?, ?, now() - interval '1 day')",
        [$id, $granter, $approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Asks for and approves an account, as part a does; returns the new account. */
function isnInvite(string $email): string
{
    [$asker, $decider] = test()->isnAdmins;
    $requests = app(StaffAccountRequests::class);
    test()->stepUp($asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $request = $requests->request($asker, 'Synthetic Joining Officer', $email, 'Synthetic: joins the Jugol office.', null);
    test()->stepUp($decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);

    return (string) $requests->decide($decider, $request, true, null, null);
}

/** Runs $callback as $role in a savepoint, then returns to the test's own role. */
function isnAs(string $role, Closure $callback): mixed
{
    try {
        return DB::transaction(function () use ($role, $callback): mixed {
            DB::statement("SET LOCAL ROLE {$role}");

            return $callback();
        });
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return array{claimed: int, sent: int, retried: int, failed: int} */
function isnSend(): array
{
    return isnAs('gms_worker', fn (): array => app(SendStaffInvitations::class)->handle());
}

function isnGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('email');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

function isnRow(?string $staffId = null): object
{
    return DB::selectOne('SELECT * FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId ?? test()->joiner]);
}

/** The token, opened from the sealed copy as the sender would. */
function isnToken(): string
{
    $row = isnRow();

    return (string) app(VaultCipher::class)->open($row->wrapped_dek, ['contact_enc' => $row->contact_enc, 'token_enc' => $row->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations')['token_enc'];
}

/** @return list<string> the audit actions about this invitation, in order */
function isnAudit(): array
{
    return array_map(fn (object $e): string => $e->action, DB::select(
        'SELECT action FROM audit.events WHERE subject = ? ORDER BY id',
        ['access.staff_invitations:'.isnRow()->id],
    ));
}

/** Lets the sender try again now. */
function isnDue(): void
{
    DB::update("UPDATE access.staff_invitations SET available_at = clock_timestamp() - interval '1 second' WHERE staff_user_id = ?", [test()->joiner]);
}

it('e-mails the link to the joiner, in the body only, then wipes the sealed copy and leaves the link usable', function (): void {
    $token = isnToken();
    $hash = isnRow()->token_hash;

    expect(isnSend())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0]);

    $message = isnGateway()->sent[0];
    $row = isnRow();
    expect(isnGateway()->sent)->toHaveCount(1)
        ->and($message->to)->toBe(ISN_EMAIL)
        ->and($message->subject)->toBe('Your Harari GMS staff account')
        ->and($message->text)->toContain(ISN_SITE.'/invitation/'.$token, 'within 24 hours', 'authenticator app')
        ->and($message->discreet)->toBeFalse()
        ->and($row->sent_at)->not->toBeNull()
        ->and($row->attempts)->toBe(0)
        ->and([$row->wrapped_dek, $row->contact_enc, $row->token_enc, $row->claimed_at])->toBe([null, null, null, null])
        ->and($row->token_hash)->toBe($hash)
        ->and(isnAudit())->toBe(['access.invitation_claimed', 'access.invitation_sent'])
        ->and(json_encode(DB::select("SELECT data FROM audit.events WHERE action LIKE 'access.invitation_%'"), JSON_THROW_ON_ERROR))
        ->not->toContain(ISN_EMAIL, $token);

    app(RedeemStaffInvitation::class)->handle($token, 'quiet river behind the new gate', 'quiet river behind the new gate', null);
    expect(isnSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0])
        ->and(isnGateway()->sent)->toHaveCount(1);
});

it('tries again after 10 and then 20 minutes, and gives up and wipes the copy at the third failure', function (): void {
    isnGateway()->answers = [DeliveryResult::failed('mail_not_sent'), new RuntimeException('Synthetic outage.'), DeliveryResult::failed('mail_not_sent')];

    expect(isnSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 1, 'failed' => 0]);
    $wait = (float) DB::scalar('SELECT extract(epoch FROM available_at - clock_timestamp()) FROM access.staff_invitations WHERE staff_user_id = ?', [$this->joiner]);
    expect($wait)->toBeGreaterThan(9 * 60)->toBeLessThanOrEqual(10 * 60)
        ->and(isnSend()['claimed'])->toBe(0);

    isnDue();
    expect(isnSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 1, 'failed' => 0]);
    $wait = (float) DB::scalar('SELECT extract(epoch FROM available_at - clock_timestamp()) FROM access.staff_invitations WHERE staff_user_id = ?', [$this->joiner]);
    expect($wait)->toBeGreaterThan(19 * 60)->toBeLessThanOrEqual(20 * 60);

    isnDue();
    expect(isnSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 0, 'failed' => 1]);
    $row = isnRow();
    expect($row->attempts)->toBe(3)
        ->and($row->given_up_at)->not->toBeNull()
        ->and([$row->wrapped_dek, $row->contact_enc, $row->token_enc])->toBe([null, null, null])
        ->and(isnAudit())->toBe(['access.invitation_claimed', 'access.invitation_claimed', 'access.invitation_claimed', 'access.invitation_given_up']);

    isnDue();
    expect(isnSend()['claimed'])->toBe(0);
});

it('gives up, unsent, an invitation that expired or whose account was disabled', function (string $case): void {
    match ($case) {
        'expired' => DB::update("UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE staff_user_id = ?", [$this->joiner]),
        'disabled' => DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = clock_timestamp() WHERE id = ?", [$this->joiner]),
    };

    expect(isnSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0])
        ->and(isnGateway()->sent)->toBe([])
        ->and(isnRow()->given_up_at)->not->toBeNull()
        ->and(isnRow()->wrapped_dek)->toBeNull()
        ->and(DB::scalar("SELECT data->>'reason' FROM audit.events WHERE action = 'access.invitation_given_up' AND subject = ?", ['access.staff_invitations:'.isnRow()->id]))->toBe('not_usable');
})->with(['expired', 'disabled']);

it('claims nothing and reads no address without a usable staff site address, with email paused, or with no gateway', function (): void {
    foreach (['', 'staff.gms.test', 'https://staff.gms.test/admin', 'https://staff.gms.test?x=1', 'ftp://staff.gms.test'] as $url) {
        config(['gms.staff_url' => $url]);
        expect(fn () => isnSend())->toThrow(StaffSiteAddressMissing::class);
    }

    config(['gms.staff_url' => 'http://staff.gms.test']);
    app()['env'] = 'production';
    try {
        expect(fn () => isnSend())->toThrow(StaffSiteAddressMissing::class);
    } finally {
        app()['env'] = 'testing';
    }

    config(['gms.staff_url' => ISN_SITE.'/']);
    $admin = $this->isnAdmins[0]->id;
    $pause = fn (bool $paused) => DB::update(
        "UPDATE config.channel_settings SET paused = ?, changed_by = ?, changed_at = now() WHERE channel = 'email'",
        [$paused, $admin],
    );
    $pause(true);
    expect(fn () => isnSend())->toThrow(ChannelPaused::class);
    $pause(false);

    config(['gms.notice_gateways' => ['sms' => 'fake', 'email' => null]]);
    app()->forgetInstance(NoticeGateways::class);
    expect(fn () => isnSend())->toThrow(GatewayNotConfigured::class)
        ->and(isnRow()->claimed_at)->toBeNull()
        ->and(isnRow()->sent_at)->toBeNull()
        ->and(isnAudit())->toBe([]);
});

it('does not claim an invitation twice within 15 minutes, and records only a claimed one', function (): void {
    $first = isnAs('gms_worker', fn (): array => DB::select('SELECT id FROM access.claim_staff_invitations(10)'));
    $again = isnAs('gms_worker', fn (): array => DB::select('SELECT id FROM access.claim_staff_invitations(10)'));
    expect($first)->toHaveCount(1)->and($again)->toBe([]);

    DB::update("UPDATE access.staff_invitations SET claimed_at = clock_timestamp() - interval '16 minutes' WHERE staff_user_id = ?", [$this->joiner]);
    expect(isnAs('gms_worker', fn (): array => DB::select('SELECT id FROM access.claim_staff_invitations(10)')))->toHaveCount(1);

    $id = isnRow()->id;
    $record = fn () => isnAs('gms_worker', fn () => DB::select('SELECT access.record_staff_invitation(?::uuid, true)', [$id]));
    $record();
    expect($record)->toThrow(QueryException::class, 'not claimed')
        ->and(fn () => isnAs('gms_worker', fn () => DB::select('SELECT access.claim_staff_invitations(0)')))->toThrow(QueryException::class, 'a limit of 1 to 500');
});

it('lets only the sender claim and record invitations', function (string $role): void {
    $id = isnRow()->id;
    expect(fn () => isnAs($role, fn () => DB::select('SELECT * FROM access.claim_staff_invitations(10)')))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => isnAs($role, fn () => DB::select('SELECT access.record_staff_invitation(?::uuid, true)', [$id])))->toThrow(QueryException::class, 'permission denied');
})->with(['gms_staff', 'gms_citizen', 'gms_report', 'gms_audit']);

it('sends from the command only where the deployment sends email', function (): void {
    config(['gms.notice_channels' => ['sms']]);
    isnAs('gms_worker', fn () => $this->artisan('gms:staff-invitations-send')
        ->expectsOutput('This deployment sends no email; the staff invitations wait.')
        ->assertSuccessful()
        ->run());
    expect(isnRow()->sent_at)->toBeNull();

    config(['gms.notice_channels' => ['sms', 'email'], 'gms.staff_url' => '']);
    isnAs('gms_worker', fn () => $this->artisan('gms:staff-invitations-send')->assertFailed()->run());

    config(['gms.staff_url' => ISN_SITE]);
    isnAs('gms_worker', fn () => $this->artisan('gms:staff-invitations-send')
        ->expectsOutput('Staff invitations: claimed 1, sent 1, retried 0, failed 0.')
        ->assertSuccessful()
        ->run());
});
