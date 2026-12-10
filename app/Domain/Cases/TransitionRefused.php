<?php

namespace App\Domain\Cases;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * The person may not take this action on this case: a role they do not
 * hold now, four-eyes, one appeal, the transfer cap, or the appellate
 * officer rule (SQLSTATE 42501 or 23514 from cases.apply_transition).
 */
final class TransitionRefused extends AuthorizationException {}
