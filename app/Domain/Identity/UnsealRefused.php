<?php

namespace App\Domain\Identity;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * Not this person: the requester deciding their own request, a role not
 * held, the same person approving twice, or someone other than the
 * requester reading.
 */
final class UnsealRefused extends AuthorizationException {}
