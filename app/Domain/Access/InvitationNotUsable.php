<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * An invitation link that is unknown, used, expired, or for an account that
 * has a password already or is disabled. All look the same (ADR-0033).
 */
final class InvitationNotUsable extends RuntimeException {}
