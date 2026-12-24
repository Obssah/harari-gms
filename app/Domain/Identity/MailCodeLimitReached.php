<?php

namespace App\Domain\Identity;

use RuntimeException;

/**
 * No new code by e-mail now: 3 an hour or 10 a day for this address, or
 * the day's budget across all addresses is spent (ADR-0046; issue #1127).
 */
final class MailCodeLimitReached extends RuntimeException {}
