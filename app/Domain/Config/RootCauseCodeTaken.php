<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Another root cause already has this code (issue #307).
 */
final class RootCauseCodeTaken extends RuntimeException {}
