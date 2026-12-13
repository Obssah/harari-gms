<?php

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Access\CreateFirstAdmin;
use App\Domain\Access\FirstAdminRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
| The one-time first administrator (ASVS V6.3; issue #791; ADR-0032; Q223):
| no account ships with the system; `gms:first-admin` makes one, once, with
| the migrator's settings. Synthetic names, addresses and passwords only.
*/

const FAD_EMAIL = 'first.admin@synthetic.gms.test';
const FAD_PASSWORD = 'orange kettle under seven bridges';

/** Run the command with $password typed twice (or $again the second time). */
function fadRun(string $email = FAD_EMAIL, string $password = FAD_PASSWORD, ?string $again = null, string $name = 'Synthetic First Admin'): int
{
    return test()->artisan('gms:first-admin', ['email' => $email, '--name' => $name])
        ->expectsQuestion('Password (8 to 128 characters)', $password)
        ->expectsQuestion('The same password again', $again ?? $password)
        ->run();
}

function fadStaffCount(): int
{
    return (int) DB::scalar('SELECT count(*) FROM access.staff_users');
}

it('makes the first administrator, granted by the disabled installation account, and audits it', function (): void {
    expect(fadStaffCount())->toBe(0)
        ->and(fadRun())->toBe(0);

    $admin = StaffUser::query()->where('email', FAD_EMAIL)->firstOrFail();
    $installer = DB::selectOne("SELECT id, status, disabled_at, password_hash FROM access.staff_users WHERE email = 'installation@gms.invalid'");
    $role = DB::selectOne('SELECT id, role, scope_kind, scope_id, granted_by, approved_by, valid_to FROM access.role_assignments WHERE staff_user_id = ?', [$admin->id]);
    $event = DB::selectOne("SELECT actor_kind, actor_ref, subject, data FROM audit.events WHERE action = 'access.first_admin_created'");

    expect(fadStaffCount())->toBe(2)
        ->and($admin->name)->toBe('Synthetic First Admin')
        ->and($admin->status)->toBe('active')
        ->and($admin->mfa_confirmed_at)->toBeNull()
        ->and(Hash::check(FAD_PASSWORD, (string) $admin->password_hash))->toBeTrue()
        ->and(str_starts_with((string) $admin->getRawOriginal('password_hash'), '$argon2id$'))->toBeTrue()
        ->and($installer->status)->toBe('disabled')
        ->and($installer->disabled_at)->not->toBeNull()
        ->and($installer->password_hash)->toBeNull()
        ->and($role->role)->toBe('administrator')
        ->and($role->scope_kind)->toBe('region')
        ->and($role->scope_id)->toBeNull()
        ->and($role->valid_to)->toBeNull()
        ->and($role->granted_by)->toBe($installer->id)
        ->and($role->approved_by)->toBe($admin->id)
        ->and(app(AdminPanelAccess::class)->hasAny($admin, ['administrator']))->toBeTrue()
        ->and($event->actor_kind)->toBe('system')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->subject)->toBe('access.staff_users:'.$admin->id)
        ->and(json_decode($event->data, true, 512, JSON_THROW_ON_ERROR))->toBe(['assignment_id' => $role->id, 'installation_account' => $installer->id])
        ->and((string) $event->data)->not->toContain(FAD_EMAIL);
});

it('makes it only once', function (): void {
    expect(fadRun())->toBe(0);

    $this->artisan('gms:first-admin', ['email' => 'second.admin@synthetic.gms.test', '--name' => 'Synthetic Second'])
        ->expectsQuestion('Password (8 to 128 characters)', FAD_PASSWORD)
        ->expectsQuestion('The same password again', FAD_PASSWORD)
        ->expectsOutputToContain('made only once')
        ->assertExitCode(1);

    expect(fadStaffCount())->toBe(2)
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'access.first_admin_created'"))->toBe(1);
});

it('refuses once any staff account exists, even a disabled one', function (): void {
    $this->staff('Synthetic Existing Officer');

    expect(fadRun())->toBe(1)
        ->and(fadStaffCount())->toBe(1)
        ->and((int) DB::scalar('SELECT count(*) FROM access.role_assignments'))->toBe(0);
});

it('refuses a short, breached, mismatched or over-long password, and a bad email address', function (string $email, string $password, ?string $again): void {
    expect(fadRun($email, $password, $again))->toBe(1)
        ->and(fadStaffCount())->toBe(0);
})->with([
    'too short' => [FAD_EMAIL, 'short1', null],
    'breached' => [FAD_EMAIL, 'password123', null],
    'typed differently' => [FAD_EMAIL, FAD_PASSWORD, FAD_PASSWORD.'!'],
    'over 128' => [FAD_EMAIL, str_repeat('long words ', 13), null],
    'not an email' => ['not-an-email', FAD_PASSWORD, null],
]);

/** The SQLSTATE that $call fails with, inside a transaction that is rolled back, as the login role $role. */
function fadStateAs(string $role, Closure $call): ?string
{
    DB::beginTransaction();

    try {
        // A real session of $role: SET ROLE alone keeps the test's superuser as the session user.
        DB::statement('SET LOCAL SESSION AUTHORIZATION '.$role);
        $call();

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } catch (FirstAdminRefused $e) {
        return $e->getPrevious() instanceof QueryException ? (string) $e->getPrevious()->getCode() : 'refused';
    } finally {
        DB::rollBack();
    }
}

it('is the owner\'s alone: no runtime role, nor the migrator without the owner role, may call the function', function (string $role): void {
    $hash = Hash::make(FAD_PASSWORD);

    expect(fadStateAs($role, fn () => DB::select('SELECT access.create_first_admin(?, ?, ?)', ['Synthetic', FAD_EMAIL, $hash])))->toBe('42501')
        ->and(fadStaffCount())->toBe(0);
})->with(['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator']);

it('tells an operator with a runtime role\'s settings to use the migrator\'s', function (string $role): void {
    $hash = Hash::make(FAD_PASSWORD);
    $message = null;

    try {
        DB::beginTransaction();
        DB::statement('SET LOCAL SESSION AUTHORIZATION '.$role);
        app(CreateFirstAdmin::class)->handle('Synthetic', FAD_EMAIL, $hash);
    } catch (FirstAdminRefused $e) {
        $message = $e->getMessage();
    } finally {
        DB::rollBack();
    }

    expect($message)->toContain('migrator.env')
        ->and(fadStaffCount())->toBe(0);
})->with(['gms_citizen', 'gms_staff', 'gms_worker']);

it('works for the migrator, whose sessions may take the owner role, as a release does', function (): void {
    $id = null;

    try {
        DB::beginTransaction();
        DB::statement('SET LOCAL SESSION AUTHORIZATION gms_migrator');
        $id = app(CreateFirstAdmin::class)->handle('Synthetic Migrator Run', FAD_EMAIL, Hash::make(FAD_PASSWORD));
        $user = (string) DB::scalar('SELECT current_user');
        DB::statement('SET LOCAL SESSION AUTHORIZATION DEFAULT');
        $made = (int) DB::scalar("SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ? AND role = 'administrator'", [$id]);
    } finally {
        DB::rollBack();
    }

    expect($id)->toBeString()
        ->and($made)->toBe(1)
        ->and($user)->toBe('gms_migrator');
});

it('refuses a password that is not an Argon2id hash, and a blank name', function (string $name, string $hash): void {
    expect(fn () => app(CreateFirstAdmin::class)->handle($name, FAD_EMAIL, $hash))
        ->toThrow(FirstAdminRefused::class, 'refused');

    expect(fadStaffCount())->toBe(0);
})->with([
    'plain text' => ['Synthetic', FAD_PASSWORD],
    'bcrypt' => ['Synthetic', '$2y$12$abcdefghijklmnopqrstuuJ8f7fMZxkzF4l0G1i0w0aWm0lC4M9qK'],
    'blank name' => ['   ', '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$aGFzaA'],
]);
