<?php

namespace App\Domain\Intake;

use RuntimeException;

/**
 * Only an administrator registers, lists and retires the citizen displays,
 * and a retired display stays retired (C14; ADR-0030; issue #623).
 */
final class DeskDisplayRefused extends RuntimeException {}
