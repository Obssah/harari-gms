<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * The item has not passed the scan, so it cannot be opened.
 */
final class EvidenceNotReady extends RuntimeException {}
