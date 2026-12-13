<?php

use App\Models\MfaRecoveryCode;
use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
| Mass assignment on the GMS's two Eloquent models (threat model TM-5.6;
| issue #687). Case data has no model at all (FilamentWritesTest item 3),
| and every write goes through a domain action with explicit fields. The
| two models may be filled only with columns that grant nothing: a staff
| member's name and e-mail, and a recovery code's owner and hash. Every
| other column, read from the database itself so that a new column starts
| out guarded, is refused: status, password, authenticator secret, MFA
| confirmation, lockout, and a used code's used_at.
*/

/**
 * The columns of $table that $model would take by mass assignment.
 *
 * @return list<string>
 */
function mflFillable(Model $model, string $table): array
{
    [$schema, $name] = explode('.', $table);
    $columns = array_map(
        fn (object $c): string => $c->column_name,
        DB::select('SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY column_name', [$schema, $name]),
    );

    return array_values(array_filter($columns, fn (string $column): bool => $model->isFillable($column)));
}

it('lets a staff account be filled with its name and e-mail only', function () {
    expect(mflFillable(new StaffUser, 'access.staff_users'))->toBe(['email', 'name']);

    $user = new StaffUser([
        'name' => 'Synthetic Mfl', 'email' => 'mfl@gms.invalid',
        'status' => 'active', 'password_hash' => 'synthetic-password-mfl', 'app_authentication_secret_enc' => 'synthetic',
        'mfa_confirmed_at' => now(), 'disabled_at' => null, 'failed_sign_ins' => 0, 'locked_at' => null,
    ]);

    expect(array_keys($user->getAttributes()))->toBe(['name', 'email']);
});

it('lets a recovery code be filled with its owner and hash only, never as unused again', function () {
    expect(mflFillable(new MfaRecoveryCode, 'access.mfa_recovery_codes'))->toBe(['code_hash', 'staff_user_id']);

    $code = new MfaRecoveryCode(['staff_user_id' => '00000000-0000-0000-0000-000000000000', 'code_hash' => 'synthetic', 'used_at' => null, 'id' => 'x']);

    expect(array_keys($code->getAttributes()))->toBe(['staff_user_id', 'code_hash']);
});

it('reads the columns from the database, so the check cannot pass on an empty list', function () {
    expect(count(DB::select("SELECT 1 FROM information_schema.columns WHERE table_schema = 'access' AND table_name = 'staff_users'")))->toBeGreaterThan(8)
        ->and(count(DB::select("SELECT 1 FROM information_schema.columns WHERE table_schema = 'access' AND table_name = 'mfa_recovery_codes'")))->toBeGreaterThan(3);
});
