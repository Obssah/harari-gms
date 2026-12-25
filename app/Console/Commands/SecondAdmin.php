<?php

namespace App\Console\Commands;

use App\Actions\Access\ApproveSecondAdmin;
use App\Domain\Access\SecondAdminRefused;
use Illuminate\Console\Command;

/**
 * The one-time second administrator (issue #1157; ADR-0047; Q301). The
 * one administrator first asks for the new account on the staff site
 * (Admin, Account requests). Then the operator runs this once, with the
 * migrator's settings (migrator.env): it approves that request with the
 * disabled installation account and makes the account an administrator.
 * The sender e-mails the new administrator a 24-hour invitation; they set
 * their own password and authenticator. Nobody types a password here.
 */
final class SecondAdmin extends Command
{
    protected $signature = 'gms:second-admin
        {--request= : The account request\'s id, when the administrator has asked for more than one account}
        {--yes : Approve without asking, for a non-interactive run}';

    protected $description = 'Make the second administrator, once, from the one administrator\'s own account request (run with migrator.env).';

    public function handle(ApproveSecondAdmin $approve): int
    {
        try {
            $pending = $approve->pending();
        } catch (SecondAdminRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $wanted = $this->option('request');
        $matches = array_values(array_filter($pending, fn (array $r): bool => ! is_string($wanted) || $r['id'] === $wanted));
        if ($matches === []) {
            $this->error($pending === []
                ? 'No pending account request by the one active administrator. Ask for the account first: Admin, Account requests, on the staff site.'
                : 'No such pending account request by the one active administrator.');

            return self::FAILURE;
        }
        if (count($matches) > 1) {
            $this->error('The administrator has asked for more than one account. Name one with --request=<id>:');
            foreach ($matches as $r) {
                $this->line("  {$r['id']}  {$r['name']}  ".self::masked($r['email']));
            }

            return self::FAILURE;
        }

        $request = $matches[0];
        $this->line("Account request {$request['id']}: {$request['name']}, ".self::masked($request['email']).'.');
        if (! $this->option('yes') && ! $this->confirm('Make this person the second administrator? This runs once.')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $id = $approve->handle($request['id'], $request['email']);
        } catch (SecondAdminRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Made the second administrator (staff id {$id}).");
        $this->line('The sender e-mails them a link valid 24 hours: they set their own password, then an authenticator app.');
        $this->line('From now on every role, account and sign-in reset is decided by a second administrator (D11).');

        return self::SUCCESS;
    }

    /** An address shown only in part: "o****@example.org". */
    public static function masked(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '****';
        }

        return substr($email, 0, 1).str_repeat('*', max(3, $at - 1)).substr($email, $at);
    }
}
