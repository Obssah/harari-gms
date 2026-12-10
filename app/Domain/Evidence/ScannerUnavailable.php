<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * The scanner gave no verdict (not running, timed out, or answered with an
 * error). Fail closed: the item stays pending in quarantine.
 */
final class ScannerUnavailable extends RuntimeException {}
