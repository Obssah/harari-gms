<?php

namespace App\Domain\Cases;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * The person holds none of the roles that see this queue tab now
 * (staff-console-map.md §4).
 */
final class QueueNotAllowed extends AuthorizationException {}
