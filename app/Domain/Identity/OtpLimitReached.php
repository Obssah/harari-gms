<?php

namespace App\Domain\Identity;

use RuntimeException;

/**
 * No new code now: 3 an hour or 10 a day for this number, or the day's
 * budget across all numbers is spent (notifications.md §9; TM-3.5; Q145).
 */
final class OtpLimitReached extends RuntimeException {}
