<?php

use App\Domain\Cases\CaseState;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\PublicStage;

/*
| domain-model.md §1.5: the public stage is a pure function of the state.
*/

it('maps every internal state to its public stage', function (CaseState $state, PublicStage $stage) {
    expect(PublicStage::of($state))->toBe($stage);
})->with([
    [CaseState::Registered, PublicStage::Received],
    [CaseState::Triage, PublicStage::InitialReview],
    [CaseState::Assigned, PublicStage::BeingLookedInto],
    [CaseState::Investigation, PublicStage::BeingLookedInto],
    [CaseState::AwaitingCitizen, PublicStage::BeingLookedInto],
    [CaseState::OnHold, PublicStage::BeingLookedInto],
    [CaseState::PendingApproval, PublicStage::BeingLookedInto],
    [CaseState::Resolved, PublicStage::DecisionMade],
    [CaseState::Appeal, PublicStage::Appeal],
    [CaseState::Closed, PublicStage::Closed],
]);

it('lets only redirected and not-accepted closures be appealed', function () {
    $appealable = array_values(array_filter(ClosureReason::cases(), fn (ClosureReason $r): bool => $r->isAppealable()));

    expect($appealable)->toBe([ClosureReason::Redirected, ClosureReason::NotAccepted]);
});
