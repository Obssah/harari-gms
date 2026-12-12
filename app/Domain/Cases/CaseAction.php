<?php

namespace App\Domain\Cases;

/**
 * The actions that change a case's state: T2–T22 of domain-model.md §1.3
 * (T1 is registering the case). The database holds the same names in
 * cases.transition_rules, with who may take each and from which state.
 */
enum CaseAction: string
{
    case StartTriage = 'start_triage';
    case RouteCase = 'route_case';
    case CloseEarly = 'close_early';
    case AcceptCase = 'accept_case';
    case TransferCase = 'transfer_case';
    case RequestInformation = 'request_information';
    case ProvideInformation = 'provide_information';
    case CancelRequest = 'cancel_request';
    case PutOnHold = 'put_on_hold';
    case ResumeCase = 'resume_case';
    case ProposeResolution = 'propose_resolution';
    case ApproveResolution = 'approve_resolution';
    case ReturnProposal = 'return_proposal';
    case LodgeAppeal = 'lodge_appeal';
    case CloseAfterRating = 'close_after_rating';
    case UpholdAppeal = 'uphold_appeal';
    case DismissAppeal = 'dismiss_appeal';
    case WithdrawCase = 'withdraw_case';
    case CloseNoResponse = 'close_no_response';
    case MergeCase = 'merge_case';
    case ReopenCase = 'reopen_case';

    /** T12, T17, T18, T21 and T22 need a fresh authenticator code (ADR-0023; T21: issue #321; T17, T18: issue #504). */
    public function needsStepUp(): bool
    {
        return in_array($this, [self::ApproveResolution, self::UpholdAppeal, self::DismissAppeal, self::MergeCase, self::ReopenCase], true);
    }

    /** The action name a step-up grant is recorded and spent under. */
    public function stepUpAction(): string
    {
        return 'case.'.$this->value;
    }
}
