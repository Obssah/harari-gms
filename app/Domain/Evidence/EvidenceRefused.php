<?php

namespace App\Domain\Evidence;

use InvalidArgumentException;

/**
 * The file cannot be added: wrong type, empty, too large, or the case holds the most files allowed.
 */
final class EvidenceRefused extends InvalidArgumentException {}
