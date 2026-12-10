<?php

namespace App\Support\Auth;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * The action needs a step-up grant that the person does not hold: none,
 * used, expired, or for another action or case (ADR-0023). The staff site
 * answers it by showing the step-up dialog (C01b).
 */
final class StepUpRequired extends AuthorizationException
{
    public function __construct(public readonly string $action, public readonly ?string $caseId)
    {
        parent::__construct("A fresh authenticator code is needed for {$action}.");
    }
}
