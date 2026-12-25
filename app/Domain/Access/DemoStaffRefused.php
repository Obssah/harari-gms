<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * Demo staff are made only on a staging, local or testing installation,
 * only with the migrator's settings, and never as administrators
 * (ADR-0048).
 */
final class DemoStaffRefused extends RuntimeException {}
