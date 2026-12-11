<?php

namespace App\Domain\Sla;

use RuntimeException;

/** A shutdown is still open; it must end before another is declared (sla-escalation.md §7). */
final class ShutdownAlreadyDeclared extends RuntimeException {}
