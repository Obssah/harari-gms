<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * The object does not decrypt, or its SHA-256 differs from the one recorded at upload.
 */
final class EvidenceTampered extends RuntimeException {}
