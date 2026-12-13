<?php

use App\Actions\Access\RedeemStaffInvitation;
use App\Actions\Access\StaffAccountRequests;
use App\Actions\Messaging\ListSystemAlerts;
use App\Actions\Messaging\SendStaffInvitations;
use App\Domain\Messaging\SystemAlertKind;
use App\Filament\Pages\NotificationsPage;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Support\Facades\DB;

/*
| The system alert to administrators when a new staff account's invitation
| was not delivered (ADR-0033; Q228; issue #801). Accounts are made and
| approved as in part a; the sender runs as gms_worker with a fake gateway
| and gives up on an invitation that expired before it was sent. Synthetic
| names and addresses only; every test is rolled back.
*/

beforeEach(function (): void {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['email'],
        'gms.staff_url' => 'https://staff.gms.test',
    ]);
    app()->forgetInstance(NoticeGateways::class);

    $this->granter = $this->staff('Synthetic Iad Granter');
    $this->approver = $this->staff('Synthetic Iad Approver');
    $this->asker = iadStaff('Synthetic Iad Asker', 'administrator');
    $this->decider = iadStaff('Synthetic Iad Decider', 'administrator');
    $this->request = iadApprove('joining.iad@gms.invalid');
});

function iadStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, ?, 'region', ?, ?, now() - interval '1 day')",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Asks for and approves an account for $email; returns the request. */
function iadApprove(string $email): string
{
    $requests = app(StaffAccountRequests::class);
    test()->stepUp(test()->asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $request = $requests->request(test()->asker, 'Synthetic Joining Officer', $email, 'Synthetic: joins the Jugol office.', null);
    test()->stepUp(test()->decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);
    $requests->decide(test()->decider, $request, true, null, null);

    return $request;
}

/** The request's account. */
function iadAccount(string $request): string
{
    return (string) DB::scalar('SELECT staff_user_id FROM access.account_requests WHERE id = ?', [$request]);
}

/** Moves the request's invitations 25 hours into the past, so they have expired. */
function iadExpire(string $request): void
{
    DB::update(
        "UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours'
          WHERE account_request_id = ?",
        [$request],
    );
}

/** Runs the sender once, as gms_worker. */
function iadSend(): void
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

/**
 * The invitation alerts for $who as the clock stands, as "tries @ at" lines.
 *
 * @return list<string>
 */
function iadAlerts(StaffUser $who): array
{
    DB::beginTransaction();
    try {
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$who->id]);
        $rows = DB::select(
            "SELECT tries, failed, at::text AS at FROM messaging.staff_system_alerts_at(clock_timestamp()) WHERE kind = 'invitations_not_delivered'",
        );
    } finally {
        DB::rollBack();
    }

    return array_map(fn (object $r): string => $r->tries.($r->failed === null ? '' : ' /'.$r->failed).' @ '.$r->at, $rows);
}

/** When the request's newest invitation was given up. */
function iadGivenUpAt(string $request): string
{
    return (string) DB::scalar(
        'SELECT given_up_at::text FROM access.staff_invitations WHERE account_request_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
        [$request],
    );
}

it('tells administrators when an invitation was not delivered, until it is resent', function (): void {
    expect(iadAlerts($this->asker))->toBe([]);

    iadExpire($this->request);
    iadSend();
    $givenUp = iadGivenUpAt($this->request);
    expect($givenUp)->not->toBe('')
        ->and(iadAlerts($this->asker))->toBe(['1 @ '.$givenUp])
        ->and(iadAlerts($this->decider))->toBe(['1 @ '.$givenUp]);

    test()->stepUp($this->asker->id, StaffAccountRequests::RESEND_STEP_UP, null);
    app(StaffAccountRequests::class)->resend($this->asker, $this->request);
    expect(iadAlerts($this->asker))->toBe([]);
});

it('counts every request that waits, dated at the latest give-up', function (): void {
    $second = iadApprove('second.iad@gms.invalid');
    iadExpire($this->request);
    iadExpire($second);
    iadSend();
    DB::update("UPDATE access.staff_invitations SET given_up_at = given_up_at - interval '1 minute' WHERE account_request_id = ?", [$this->request]);

    expect(iadGivenUpAt($second) > iadGivenUpAt($this->request))->toBeTrue()
        ->and(iadAlerts($this->asker))->toBe(['2 @ '.iadGivenUpAt($second)]);
});

it('tells no one but administrators', function (): void {
    iadExpire($this->request);
    iadSend();

    $dpo = iadStaff('Synthetic Iad Dpo', 'dpo');
    $clerk = StaffUser::query()->findOrFail($this->staff('Synthetic Iad Clerk'));

    expect(iadAlerts($dpo))->toBe([])
        ->and(iadAlerts($clerk))->toBe([])
        ->and(iadAlerts($this->asker))->toHaveCount(1);
});

it('stops once the account is disabled or has its password', function (): void {
    iadExpire($this->request);
    iadSend();
    $account = iadAccount($this->request);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$account]);
    expect(iadAlerts($this->asker))->toBe([]);

    DB::update("UPDATE access.staff_users SET status = 'active', disabled_at = NULL, password_hash = 'synthetic-hash-iad' WHERE id = ?", [$account]);
    expect(iadAlerts($this->asker))->toBe([]);
});

it('says nothing of an invitation that was sent, used, or is still waiting', function (): void {
    expect(iadAlerts($this->asker))->toBe([]);

    iadSend();
    iadExpire($this->request);
    expect(iadAlerts($this->asker))->toBe([]);

    $used = iadApprove('used.iad@gms.invalid');
    $invitation = DB::selectOne('SELECT * FROM access.staff_invitations WHERE account_request_id = ?', [$used]);
    $token = (string) app(VaultCipher::class)->open($invitation->wrapped_dek, ['contact_enc' => $invitation->contact_enc, 'token_enc' => $invitation->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations')['token_enc'];
    app(RedeemStaffInvitation::class)->handle($token, 'quiet river behind the old gate', 'quiet river behind the old gate');
    expect(iadAlerts($this->asker))->toBe([]);
});

it('shows administrators how many wait, without a name, address or link', function (): void {
    iadExpire($this->request);
    iadSend();
    // The notification centre reads the alerts as of the start of the transaction.
    DB::update(
        "UPDATE access.staff_invitations SET given_up_at = now() - interval '1 hour', created_at = created_at - interval '1 hour', expires_at = expires_at - interval '1 hour'
          WHERE account_request_id = ?",
        [$this->request],
    );

    $items = array_values(array_filter(
        (new ListSystemAlerts)->handle($this->asker)['items'],
        fn (array $item): bool => $item['kind'] === SystemAlertKind::InvitationsNotDelivered,
    ));

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['tries' => 1, 'failed' => null, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe('New staff accounts waiting for a fresh invitation: 1. The e-mail with their invitation link could not be delivered in time. On Account requests, use Resend the invitation.')
        ->and(NotificationsPage::alertLabel($items[0]))->not->toContain('iad@gms.invalid');
});
