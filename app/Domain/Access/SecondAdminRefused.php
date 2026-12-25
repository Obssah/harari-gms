<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * The one-time second administrator is made only while exactly one
 * administrator is active, once, for that administrator's own pending
 * account request, and only with the migrator's settings (ADR-0047; Q301).
 */
final class SecondAdminRefused extends RuntimeException {}
