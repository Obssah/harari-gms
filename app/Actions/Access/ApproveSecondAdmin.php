<?php

namespace App\Actions\Access;

use App\Domain\Access\SecondAdminRefused;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The one-time second administrator (issue #1157; ADR-0047; Q301). With
 * one administrator, no role, staff account or sign-in reset can be
 * decided. That administrator asks for the new account in D12; this
 * decides that one request with the disabled installation account, as
 * the owner (access.approve_second_admin), and the account gets the role
 * administrator and the usual sealed 24-hour invitation. The operator runs
 * it with the migrator's settings, whose sessions may take the owner role;
 * no runtime role can.
 */
final class ApproveSecondAdmin
{
    public function __construct(private readonly StaffAccountRequests $requests) {}

    /**
     * The one administrator's pending account requests, oldest first.
     *
     * @return list<array{id: string, name: string, email: string, requested_at: string}>
     *
     * @throws SecondAdminRefused
     */
    public function pending(): array
    {
        /** @var list<object{id: string, name: string, email: string, requested_at: string}> $rows */
        $rows = $this->asOwner(fn (): array => DB::select('SELECT id, name, email, requested_at FROM access.second_admin_requests()'));

        return array_map(fn (object $r): array => ['id' => (string) $r->id, 'name' => (string) $r->name, 'email' => (string) $r->email, 'requested_at' => (string) $r->requested_at], $rows);
    }

    /**
     * Approve $requestId, made by the one administrator, for $email.
     *
     * @return string the new administrator's id
     *
     * @throws SecondAdminRefused
     */
    public function handle(string $requestId, string $email): string
    {
        $invitation = $this->requests->seal($email);

        return $this->asOwner(fn (): string => (string) DB::scalar(
            'SELECT access.approve_second_admin(?::uuid, ?, ?, ?, ?)',
            [$requestId, ...$invitation],
        ));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     *
     * @throws SecondAdminRefused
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
                '55000' => new SecondAdminRefused(match (true) {
                    str_contains($e->getMessage(), 'made already') => 'The second administrator was made already: this runs once. Every later role needs a request and a second administrator\'s decision.',
                    str_contains($e->getMessage(), 'exactly one administrator') => 'This runs only while exactly one administrator is active.',
                    str_contains($e->getMessage(), 'installation account') => 'No installation account: make the first administrator with gms:first-admin.',
                    str_contains($e->getMessage(), 'has an account') => 'That email address has a staff account already.',
                    default => 'The request must be the one administrator\'s own pending account request.',
                }, previous: $e),
                'P0002' => new SecondAdminRefused('No such pending account request.', previous: $e),
                '42501' => new SecondAdminRefused('This database role cannot make the second administrator. Run the command with the migrator\'s settings (migrator.env), as a release runs its migrations.', previous: $e),
                '22023' => new SecondAdminRefused('The sealed invitation was refused.', previous: $e),
                default => $e,
            };
        }
    }
}
