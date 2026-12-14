<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * No file on its way with this id for this case and proof: unknown, started
 * with another proof, already taken, or past its lifetime (A12; Q269).
 */
final class PartialUploadNotFound extends RuntimeException {}
