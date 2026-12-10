<?php

namespace App\Audit;

/**
 * Who acted (data-model.md §8). Citizens are never identified in the audit
 * log: their events carry no actor reference and no IP address.
 */
enum ActorKind: string
{
    case Citizen = 'citizen';
    case Staff = 'staff';
    case System = 'system';
}
