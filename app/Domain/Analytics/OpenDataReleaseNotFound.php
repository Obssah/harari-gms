<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * No open-data release covers that month (A28c; Q127).
 */
final class OpenDataReleaseNotFound extends RuntimeException {}
