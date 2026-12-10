<?php

namespace App\Domain\Intake;

/**
 * What opening a receipt gave. An unknown receipt and a wrong PIN give the
 * same outcome, so the answer does not tell whether a receipt exists
 * (threat-model.md TM-3.2).
 */
enum ReceiptOutcome: string
{
    case Opened = 'opened';
    case Refused = 'refused';
    case Locked = 'locked';
    case Mistyped = 'mistyped';
}
