<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * The object is not in the store.
 */
final class EvidenceMissing extends RuntimeException {}
