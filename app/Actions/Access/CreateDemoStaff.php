<?php

namespace App\Actions\Access;

use App\Domain\Access\DemoStaffRefused;
use App\Support\Auth\DemoMode;
use App\Support\Crypto\FieldCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * Demo staff on a staging installation (ADR-0048): one synthetic account
 * per staff role of DemoMode::roster(), as the owner
 * (access.create_demo_staff), with its roles granted by the disabled demo
 * set-up account and approved by the disabled installation account. Each
 * account gets an authenticator secret of its own (16 base32 characters,
 * as the staff panel's authenticator-app provider makes them), kept
 * P2-encrypted like anyone's, so a step-up checks a code as usual; nobody
 * gets a password.
 *
 * The operator runs it with the migrator's settings, whose sessions may
 * take the owner role; no runtime role can. It refuses on a production
 * installation before it touches the database.
 */
final class CreateDemoStaff
{
    public function __construct(
        private readonly FieldCipher $cipher,
        private readonly Google2FA $google2fa,
    ) {}

    /**
     * Makes each demo account that is missing, restores each one that was
     * removed, and leaves the others alone.
     *
     * @return list<array{key: string, name: string, id: string, outcome: 'made'|'kept'|'restored'}>
     *
     * @throws DemoStaffRefused
     */
    public function handle(): array
    {
        self::refuseHere();

        $done = [];
        foreach (DemoMode::roster() as $key => $entry) {
            $secret = $this->cipher->encrypt($this->google2fa->generateSecretKey(16), 'access.staff_users.app_authentication_secret_enc');

            /** @var object{staff_id: string, outcome: 'made'|'kept'|'restored'} $row */
            $row = $this->asOwner(fn (): object => DB::selectOne(
                'SELECT staff_id, outcome FROM access.create_demo_staff(?, ?, ?::jsonb, ?)',
                [$key, $entry['name'], json_encode($entry['roles'], JSON_THROW_ON_ERROR), $secret],
            ));

            $done[] = ['key' => $key, 'name' => $entry['name'], 'id' => (string) $row->staff_id, 'outcome' => $row->outcome];
        }

        return $done;
    }

    /**
     * Disables every demo account and ends its roles.
     *
     * @return int the accounts disabled
     *
     * @throws DemoStaffRefused
     */
    public function remove(): int
    {
        return (int) $this->asOwner(fn (): mixed => DB::scalar('SELECT access.remove_demo_staff()'));
    }

    /** @throws DemoStaffRefused */
    private static function refuseHere(): void
    {
        if (! DemoMode::allowedHere()) {
            throw new DemoStaffRefused('Demo staff are for a staging installation only. This installation is '.app()->environment().'.');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws DemoStaffRefused
     */
    private function asOwner(callable $call): mixed
    {
        try {
            return DB::transaction(function () use ($call): mixed {
                $role = (string) DB::scalar('SELECT current_user');

                // On failure the transaction ends, and the role switch with it.
                DB::statement('SET LOCAL ROLE gms_owner');
                $result = $call();
                DB::select("SELECT set_config('role', ?, true)", [$role]);

                return $result;
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '55000' => new DemoStaffRefused(match (true) {
                    str_contains($e->getMessage(), 'installation account') => 'No installation account: make the first administrator with gms:first-admin.',
                    str_contains($e->getMessage(), 'no office') => 'The synthetic offices are missing: run the directory seeder first (php artisan db:seed --class=DirectorySeeder).',
                    default => 'A demo address has a staff account already.',
                }, previous: $e),
                '42501' => new DemoStaffRefused(str_contains($e->getMessage(), 'administrator')
                    ? 'A demo account is never an administrator.'
                    : 'This database role cannot make demo staff. Run the command with the migrator\'s settings (migrator.env), as a release runs its migrations.', previous: $e),
                '22023' => new DemoStaffRefused('A demo account was refused: '.$e->getMessage(), previous: $e),
                default => $e,
            };
        }
    }
}
