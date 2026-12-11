<?php

namespace App\Domain\Sla;

use RuntimeException;

/**
 * Only a content owner in force keeps the holiday calendar, and a second
 * content owner confirms what one entered or moved (sla-escalation.md §6;
 * data-model §11).
 */
final class HolidayChangeRefused extends RuntimeException {}
