<?php

namespace App\Actions\Audit;

use App\Audit\ChainStatus;
use App\Domain\Audit\AuditLogRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * "Check now" on the audit integrity page (D17; issue #244; Q90): an
 * auditor or the DPO in force runs the nightly check on demand. The
 * database runs the chain and anchor checks and keeps the result with the
 * person's name; this class adds the signature checks, as the job does.
 */
final class CheckAuditChainNow
{
    public function __construct(private readonly VerifyAuditChain $verify) {}

    /**
     * @throws AuditLogRefused|JsonException
     */
    public function handle(StaffUser $user): ChainStatus
    {
        try {
            /** @var list<object{id: int, events_checked: int, first_bad_id: ?int, problem: ?string, anchors: int, anchor_problems: string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT '.VerifyAuditChain::CHECK_COLUMNS.' FROM audit.check_chain_now(ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))',
                [json_encode($this->verify->statementProblems(), JSON_THROW_ON_ERROR)],
            ));
        } catch (QueryException $e) {
            throw $e->getCode() === '42501'
                ? new AuditLogRefused('Only an auditor or the DPO checks the audit chain.', previous: $e)
                : $e;
        }

        return VerifyAuditChain::stored($rows[0]);
    }
}
