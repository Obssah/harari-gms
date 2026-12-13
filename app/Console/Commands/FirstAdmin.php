<?php

namespace App\Console\Commands;

use App\Actions\Access\CreateFirstAdmin;
use App\Domain\Access\FirstAdminRefused;
use App\Providers\StaffSiteServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * The one-time first administrator (ASVS V6.3; issue #791; ADR-0032): no
 * account ships with the system and none has a default password. Run once
 * on a new installation, with the migrator's settings (migrator.env). The
 * password is asked for twice, never taken as an argument, so it stays out
 * of the shell history and the process list.
 */
final class FirstAdmin extends Command
{
    protected $signature = 'gms:first-admin
        {email : The administrator\'s work email address, their sign-in name}
        {--name= : Their full name}';

    protected $description = 'Make the first administrator, once, on a new installation (run with migrator.env).';

    public function handle(CreateFirstAdmin $create): int
    {
        $email = trim((string) $this->argument('email'));
        $name = trim((string) ($this->option('name') ?? $this->ask('Full name')));
        $password = (string) $this->secret('Password (8 to 128 characters)');
        $again = (string) $this->secret('The same password again');

        $check = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $again],
            [
                'name' => ['required', 'string', 'max:200'],
                'email' => ['required', 'string', 'email:rfc', 'max:254'],
                'password' => ['required', 'string', 'confirmed', StaffSiteServiceProvider::staffPassword()],
            ],
        );
        if ($check->fails()) {
            foreach ($check->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        try {
            $id = $create->handle($name, $email, Hash::make($password));
        } catch (FirstAdminRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Made the first administrator, {$email} (staff id {$id}).");
        $this->line('Sign in on the staff site: it asks you to set up an authenticator app before anything else.');
        $this->line('Every later role needs a request and a second administrator\'s decision (D11).');

        return self::SUCCESS;
    }
}
