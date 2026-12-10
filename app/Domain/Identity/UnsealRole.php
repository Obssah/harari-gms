<?php

namespace App\Domain\Identity;

/**
 * The two approvers of an unseal (domain-model.md §4.2), each a different
 * person from the requester and from each other.
 */
enum UnsealRole: string
{
    case Supervisor = 'supervisor';
    case Dpo = 'dpo';

    public const STEP_UP_ACTION = 'identity.unseal';
}
