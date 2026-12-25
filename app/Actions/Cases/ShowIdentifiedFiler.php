<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\FilerContactNotAllowed;
use App\Domain\Cases\IdentifiedFiler;
use App\Models\StaffUser;
use App\Support\Crypto\FieldCipher;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Who filed an identified case, for the officer on its open assignment
 * only (domain model §4.1; issue #382; Q150). An excluded official never
 * sees the case, so never the filer. Every read is audited, without the
 * number or name. Null for a case that is not identified.
 *
 * The answer says whether an SMS code ever proved the number (ADR-0046;
 * issue #1141), so the officer does not take a typed number for proof.
 */
final class ShowIdentifiedFiler
{
    public function __construct(private readonly FieldCipher $fields) {}

    /**
     * @throws CaseNotFound
     * @throws FilerContactNotAllowed
     */
    public function handle(StaffUser $user, string $caseId, ?string $sourceIp): ?IdentifiedFiler
    {
        try {
            /** @var object{phone_enc: ?string, display_name_enc: ?string, phone_proved: bool}|null $row */
            $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
                'SELECT phone_enc, display_name_enc, phone_proved FROM cases.identified_filer(?::uuid, ?::inet)',
                [$caseId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new CaseNotFound('No such case.'),
                '42501' => new FilerContactNotAllowed('Only the assigned officer sees the filer.'),
                default => $e,
            };
        }

        if ($row === null || $row->phone_enc === null) {
            return null;
        }

        return new IdentifiedFiler(
            $this->fields->decrypt($row->phone_enc, 'identity.citizen_accounts.phone_enc'),
            $row->display_name_enc === null ? null : $this->fields->decrypt($row->display_name_enc, 'identity.citizen_accounts.display_name_enc'),
            $row->phone_proved === true,
        );
    }
}
