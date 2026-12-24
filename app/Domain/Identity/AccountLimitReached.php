<?php

namespace App\Domain\Identity;

use RuntimeException;

/** The day's budget of new accounts with an unproved number is spent (ADR-0046; issue #1118). */
final class AccountLimitReached extends RuntimeException {}
