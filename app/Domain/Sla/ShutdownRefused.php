<?php

namespace App\Domain\Sla;

use RuntimeException;

/**
 * Only the Grievance Office head or a named shutdown deputy in force
 * declares or ends a shutdown (sla-escalation.md §7; Q25).
 */
final class ShutdownRefused extends RuntimeException {}
