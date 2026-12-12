<?php

namespace App\Domain\Identity;

use RuntimeException;

/**
 * The code cannot be checked: unknown, already used, past its 5 minutes,
 * or tried wrongly 5 times. All look the same to the citizen, who asks
 * for a new code (Q145).
 */
final class OtpCodeEnded extends RuntimeException {}
