<?php

namespace App\Actions\Cases;

use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The appellate officer who claimed an appeal decides it (screen C10;
 * issue #176; Q60). T17 upholds it, with a reason code and the new lead
 * office. T18 dismisses it, with written reasons (Proc. 1183/2020 by
 * analogy, A22). The decision, its reasons and their language are kept
 * on the appeal and never changed. The rules are in cases.decide_appeal.
 * Both decisions need a step-up for case.uphold_appeal or
 * case.dismiss_appeal on the case (issue #504).
 */
final class DecideAppeal
{
    /**
     * @param  string|null  $reasons  the written reasons, required for a dismissal
     * @param  string|null  $language  the reasons' language: har, om, am or en
     * @param  string|null  $officeId  the new lead office, required when upheld
     * @return string the transition code, T17 or T18
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException|StepUpRequired
     */
    public function handle(
        StaffUser $user,
        string $caseId,
        AppealDecision $decision,
        string $reasonCode,
        ?string $reasons = null,
        ?string $language = null,
        ?string $officeId = null,
        ?string $sourceIp = null,
    ): string {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.decide_appeal(?::uuid, ?, ?, ?, ?, ?::uuid, ?::inet)',
                [$caseId, $decision->value, $reasonCode, $reasons, $language, $officeId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, $decision->action()->value, $caseId, $decision->action()->stepUpAction());
        }
    }
}
