<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * No such evidence, or not on a case this person can see.
 */
final class EvidenceNotFound extends RuntimeException {}
