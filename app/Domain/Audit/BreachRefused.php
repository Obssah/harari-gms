<?php

namespace App\Domain\Audit;

use RuntimeException;

/** Only the DPO keeps the breach register, and a step is refused in the entry's present state. */
final class BreachRefused extends RuntimeException {}
