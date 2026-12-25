<?php

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Access\ApproveSecondAdmin;
use App\Actions\Access\CreateFirstAdmin;
use App\Actions\Access\StaffAccountRequests;
use App\Console\Commands\SecondAdmin;
use App\Domain\Access\SecondAdminRefused;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
| The one-time second administrator (issue #1157; ADR-0047; Q301): with one
| administrator nothing can be decided, so `gms:second-admin` decides that
| administrator's own account request once, with the disabled installation
| account, and makes the account an administrator with the usual sealed
| invitation. Synthetic names and addresses only.
*/

const SAD_EMAIL = 'second.admin@synthetic.gms.test';
const SAD_REASON = 'Synthetic: the second administrator of the installation.';

beforeEach(function (): void {
    $id = app(CreateFirstAdmin::class)->handle('Synthetic Sole Admin', 'sole.admin@synthetic.gms.test', Hash::make('orange kettle under seven bridges'));
    $this->sole = StaffUser::query()->findOrFail($id);
    $this->installer = (string) DB::scalar("SELECT id FROM access.staff_users WHERE email = 'installation@gms.invalid'");
});

/** The administrator $by asks for an account for $email, after their step-up. Returns the request's id. */
function sadAsk(StaffUser $by, string $email = SAD_EMAIL, string $name = 'Synthetic Second Admin'): string
{
    test()->stepUp($by->id, StaffAccountRequests::REQUEST_STEP_UP, null);

    return app(StaffAccountRequests::class)->request($by, $name, $email, SAD_REASON, null);
}

function sadAdmins(): int
{
    return (int) DB::scalar("SELECT count(*) FROM access.role_assignments WHERE role = 'administrator'");
}

it('decides the one administrator\'s own request with the installation account, and makes an administrator with an invitation', function (): void {
    $request = sadAsk($this->sole);

    $this->artisan('gms:second-admin', ['--yes' => true])
        ->expectsOutputToContain('Synthetic Second Admin, s***********@synthetic.gms.test')
        ->expectsOutputToContain('Made the second administrator')
        ->assertExitCode(0);

    $made = StaffUser::query()->where('email', SAD_EMAIL)->firstOrFail();
    $role = DB::selectOne("SELECT id, scope_kind, granted_by, approved_by, valid_to FROM access.role_assignments WHERE staff_user_id = ? AND role = 'administrator'", [$made->id]);
    $decided = DB::selectOne('SELECT decision, decided_by, decided_by_installation, decide_step_up_id, staff_user_id FROM access.account_requests WHERE id = ?', [$request]);
    $invitation = DB::selectOne("SELECT id, account_request_id, expires_at - created_at = interval '24 hours' AS day, wrapped_dek, contact_enc, token_enc FROM access.staff_invitations WHERE staff_user_id = ?", [$made->id]);
    $event = DB::selectOne("SELECT actor_kind, subject, data FROM audit.events WHERE action = 'access.second_admin_created'");
    $sealed = app(VaultCipher::class)->open($invitation->wrapped_dek, ['contact_enc' => $invitation->contact_enc, 'token_enc' => $invitation->token_enc], VaultCipher::CONTACT_KEK, 'access.staff_invitations');

    expect($made->status)->toBe('active')
        ->and($made->password_hash)->toBeNull()
        ->and($made->mfa_confirmed_at)->toBeNull()
        ->and($role->scope_kind)->toBe('region')
        ->and($role->valid_to)->toBeNull()
        ->and($role->granted_by)->toBe($this->sole->id)
        ->and($role->approved_by)->toBe($this->installer)
        ->and(app(AdminPanelAccess::class)->hasAny($made, ['administrator']))->toBeTrue()
        ->and($decided->decision)->toBe('approved')
        ->and($decided->decided_by)->toBe($this->installer)
        ->and($decided->decided_by_installation)->toBeTrue()
        ->and($decided->decide_step_up_id)->toBeNull()
        ->and($decided->staff_user_id)->toBe($made->id)
        ->and($invitation->account_request_id)->toBe($request)
        ->and($invitation->day)->toBeTrue()
        ->and($sealed['contact_enc'])->toBe(SAD_EMAIL)
        ->and($event->actor_kind)->toBe('system')
        ->and($event->subject)->toBe('access.staff_users:'.$made->id)
        ->and(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe([
            'requested_by' => $this->sole->id, 'assignment_id' => $role->id, 'invitation_id' => $invitation->id,
            'account_request_id' => $request, 'installation_account' => $this->installer,
        ])
        ->and((string) $event->data)->not->toContain(SAD_EMAIL)
        ->and(sadAdmins())->toBe(2);
});

it('runs once: never again, even when the installation is back to one administrator', function (): void {
    sadAsk($this->sole);
    $this->artisan('gms:second-admin', ['--yes' => true])->assertExitCode(0);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE email = ?", [SAD_EMAIL]);
    sadAsk($this->sole, 'third.admin@synthetic.gms.test', 'Synthetic Third Admin');

    $this->artisan('gms:second-admin', ['--yes' => true])
        ->expectsOutputToContain('runs once')
        ->assertExitCode(1);

    expect(StaffUser::query()->where('email', 'third.admin@synthetic.gms.test')->exists())->toBeFalse()
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.second_admin_created'"))->toBe(1);
});

it('refuses while two administrators are active', function (): void {
    $request = sadAsk($this->sole);
    $other = $this->staff('Synthetic Other Admin');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)", [$other, $this->sole->id, $this->installer]);

    expect(fn () => app(ApproveSecondAdmin::class)->handle($request, SAD_EMAIL))
        ->toThrow(SecondAdminRefused::class, 'exactly one administrator');

    $this->artisan('gms:second-admin', ['--yes' => true])
        ->expectsOutputToContain('No pending account request by the one active administrator')
        ->assertExitCode(1);

    expect(sadAdmins())->toBe(2);
});

it('asks for the account first when there is no request, and for --request when there are several', function (): void {
    $this->artisan('gms:second-admin', ['--yes' => true])
        ->expectsOutputToContain('Ask for the account first')
        ->assertExitCode(1);

    $first = sadAsk($this->sole);
    $second = sadAsk($this->sole, 'other.admin@synthetic.gms.test', 'Synthetic Other Candidate');

    $this->artisan('gms:second-admin', ['--yes' => true])
        ->expectsOutputToContain('--request=<id>')
        ->expectsOutputToContain($second)
        ->assertExitCode(1);

    $this->artisan('gms:second-admin', ['--yes' => true, '--request' => $first])->assertExitCode(0);

    expect(StaffUser::query()->where('email', SAD_EMAIL)->exists())->toBeTrue()
        ->and(StaffUser::query()->where('email', 'other.admin@synthetic.gms.test')->exists())->toBeFalse();
});

it('changes nothing when the operator answers no', function (): void {
    sadAsk($this->sole);

    $this->artisan('gms:second-admin')
        ->expectsConfirmation('Make this person the second administrator? This runs once.', 'no')
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(1);

    expect(sadAdmins())->toBe(1);
});

it('refuses an address that has a staff account already', function (): void {
    $request = sadAsk($this->sole);
    $this->staff('Synthetic Taken');
    DB::update("UPDATE access.staff_users SET email = ? WHERE name = 'Synthetic Taken'", [strtoupper(SAD_EMAIL)]);

    expect(fn () => app(ApproveSecondAdmin::class)->handle($request, SAD_EMAIL))
        ->toThrow(SecondAdminRefused::class, 'has a staff account already');
});

it('still needs a step-up for every other decision of an account request', function (): void {
    $request = sadAsk($this->sole);

    expect(fn () => DB::update(
        "UPDATE access.account_requests SET decision = 'rejected', decided_by = ?, decided_at = now(), decision_reason = 'Synthetic: no step-up given.' WHERE id = ?",
        [$this->installer, $request],
    ))->toThrow(QueryException::class, 'account_requests_decision_complete');
});

/** The SQLSTATE that $call fails with, inside a transaction that is rolled back, as the login role $role. */
function sadStateAs(string $role, Closure $call): ?string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL SESSION AUTHORIZATION '.$role);
        $call();

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

it('is the owner\'s alone: no runtime role, nor the migrator without the owner role, may call the functions', function (string $role): void {
    $request = sadAsk($this->sole);

    expect(sadStateAs($role, fn () => DB::select('SELECT access.approve_second_admin(?::uuid, ?, ?, ?, ?)', [$request, str_repeat('a', 64), 'x', 'x', 'x'])))->toBe('42501')
        ->and(sadStateAs($role, fn () => DB::select('SELECT * FROM access.second_admin_requests()')))->toBe('42501')
        ->and(sadStateAs($role, fn () => DB::select('SELECT access.sole_administrator()')))->toBe('42501')
        ->and(sadAdmins())->toBe(1);
})->with(['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator']);

it('tells an operator with a runtime role\'s settings to use the migrator\'s', function (): void {
    $message = null;

    try {
        DB::beginTransaction();
        DB::statement('SET LOCAL SESSION AUTHORIZATION gms_staff');
        app(ApproveSecondAdmin::class)->pending();
    } catch (SecondAdminRefused $e) {
        $message = $e->getMessage();
    } finally {
        DB::rollBack();
    }

    expect($message)->toContain('migrator.env');
});

it('shows an address only in part', function (): void {
    expect(SecondAdmin::masked('obssah@example.org'))->toBe('o*****@example.org')
        ->and(SecondAdmin::masked('ab@example.org'))->toBe('a***@example.org')
        ->and(SecondAdmin::masked('nobody'))->toBe('****');
});
