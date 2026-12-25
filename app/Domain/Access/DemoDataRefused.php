<?php

namespace App\Domain\Access;

use RuntimeException;

/**
 * Demo data is added only on a staging, local or testing installation,
 * only with the staff site's settings, and only once the demo staff exist
 * (gms:demo-data; ADR-0048; issue #1165).
 */
final class DemoDataRefused extends RuntimeException {}
