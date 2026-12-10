<?php

namespace App\Actions\Identity;

use App\Domain\Identity\UnsealedIdentity;
use App\Domain\Identity\UnsealNotAllowed;
use App\Domain\Identity\UnsealNotFound;
use App\Domain\Identity\UnsealRefused;
use App\Domain\Identity\UnsealRole;
use App\Domain\Identity\UnsealStatus;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\VaultCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Break-glass unseal of a confidential filer (C12; domain-model.md §4.2;
 * data-model.md §5.4; threat-model.md §6.4; issue #74).
 *
 * 1. request(): a member of staff who can see the case asks, with a
 *    reason code, free text and a legal basis.
 * 2. decide(): a supervisor and the DPO, neither the requester and not
 *    the same person, each with a step-up grant for the case.
 * 3. read(): the requester, once, within 24 hours of the second approval.
 *    The name is unwrapped with vault-kek in this process and returned;
 *    the caller shows it and keeps nothing.
 *
 * The rules are in the identity.* functions, which also write the audit
 * events. This class turns their refusals into exceptions.
 */
final class Unseal
{
    public function __construct(private readonly VaultCipher $vault) {}

    /**
     * @return string the request id
     *
     * @throws UnsealNotFound|UnsealNotAllowed|InvalidArgumentException
     */
    public function request(StaffUser $user, string $caseId, string $reasonCode, string $reason, string $legalBasis, ?string $sourceIp = null): string
    {
        return (string) $this->run($user, $caseId, fn () => DB::scalar(
            'SELECT identity.request_unseal(?::uuid, ?, ?, ?, ?::inet)',
            [$caseId, $reasonCode, $reason, $legalBasis, $sourceIp],
        ));
    }

    /**
     * @throws UnsealNotFound|UnsealNotAllowed|UnsealRefused|StepUpRequired
     */
    public function decide(StaffUser $user, string $requestId, UnsealRole $role, bool $approve, ?string $sourceIp = null): UnsealStatus
    {
        return UnsealStatus::from((string) $this->run($user, null, fn () => DB::scalar(
            'SELECT identity.decide_unseal(?::uuid, ?, ?::boolean, ?::inet)',
            [$requestId, $role->value, $approve ? 'true' : 'false', $sourceIp],
        )));
    }

    /**
     * @throws UnsealNotFound|UnsealNotAllowed|UnsealRefused
     */
    public function read(StaffUser $user, string $requestId, ?string $sourceIp = null): UnsealedIdentity
    {
        /** @var object{name_enc: string, represented_person_enc: ?string, wrapped_dek: string} $row */
        $row = $this->run($user, null, fn () => DB::selectOne(
            'SELECT name_enc, represented_person_enc, wrapped_dek FROM identity.unseal_read(?::uuid, ?::inet)',
            [$requestId, $sourceIp],
        ));

        $opened = $this->vault->open(
            $row->wrapped_dek,
            ['name_enc' => $row->name_enc, 'represented_person_enc' => $row->represented_person_enc],
            VaultCipher::VAULT_KEK,
            'identity.vault_entries',
        );

        return new UnsealedIdentity((string) $opened['name_enc'], $opened['represented_person_enc']);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(StaffUser $user, ?string $caseId, \Closure $call): mixed
    {
        try {
            return StaffContext::run($user->id, $call);
        } catch (QueryException $e) {
            throw self::map($e, $caseId);
        }
    }

    private static function map(QueryException $e, ?string $caseId): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            'P0002' => new UnsealNotFound('No such case or unseal request.', previous: $e),
            '55000' => new UnsealNotAllowed('This unseal is not possible now.', previous: $e),
            '23505' => new UnsealNotAllowed('An unseal request is already open, or this has been decided.', previous: $e),
            '22023', '23514' => new InvalidArgumentException('The unseal request is incomplete.', previous: $e),
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired(UnsealRole::STEP_UP_ACTION, $caseId)
                : new UnsealRefused('This person may not do this.', previous: $e),
            default => $e,
        };
    }
}
