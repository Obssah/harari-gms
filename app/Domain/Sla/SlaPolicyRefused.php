<?php

namespace App\Domain\Sla;

use RuntimeException;

/**
 * Only an administrator in force publishes an SLA policy version
 * (staff-console-map.md D05, D06; Q107).
 */
final class SlaPolicyRefused extends RuntimeException {}
