<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * A part sent for a place the upload has not reached or has passed, or a
 * file taken before every byte arrived (A12; Q269).
 */
final class PartialUploadConflict extends RuntimeException {}
