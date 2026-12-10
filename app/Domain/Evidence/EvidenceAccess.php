<?php

namespace App\Domain\Evidence;

/**
 * How a member of staff opens an item. A download spends a step-up grant
 * (ADR-0023, C01b); a view does not.
 */
enum EvidenceAccess: string
{
    case View = 'viewed';
    case Download = 'downloaded';

    public const STEP_UP_ACTION = 'evidence.download';
}
