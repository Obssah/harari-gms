<?php

namespace App\Actions\Access;

use App\Domain\Access\FirstAdminRefused;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The one-time first administrator (ASVS V6.3; issue #791; ADR-0032). The
 * database does the work and the audit (access.create_first_admin), as the
 * owner: the operator runs the command with the migrator's settings, whose
 * sessions may take the owner role, as a release's migrations do. No
 * runtime role can, so the staff and citizen sites cannot call this.
 */
final class CreateFirstAdmin
{
    /**
     * @return string the new administrator's id
     *
     * @throws FirstAdminRefused
     */
    public function handle(string $name, string $email, string $passwordHash): string
    {
        try {
            return DB::transaction(function () use ($name, $email, $passwordHash): string {
                $role = (string) DB::scalar('SELECT current_user');

                // On failure the transaction ends, and the role switch with it.
                DB::statement('SET LOCAL ROLE gms_owner');
                $id = (string) DB::scalar('SELECT access.create_first_admin(?, ?, ?)', [$name, $email, $passwordHash]);
                DB::select("SELECT set_config('role', ?, true)", [$role]);

                return $id;
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '55000' => new FirstAdminRefused('Staff accounts exist already: the first administrator is made only once. Ask an administrator to request a role on the staff accounts page.', previous: $e),
                '42501' => new FirstAdminRefused('This database role cannot make the first administrator. Run the command with the migrator\'s settings (migrator.env), as a release runs its migrations.', previous: $e),
                '22023' => new FirstAdminRefused('The name, email address or password hash was refused.', previous: $e),
                default => $e,
            };
        }
    }
}
