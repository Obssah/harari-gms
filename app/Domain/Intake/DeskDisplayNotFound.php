<?php

namespace App\Domain\Intake;

use RuntimeException;

/**
 * No such citizen display, or no such active walk-in point to register one
 * for (C14; ADR-0030; issue #623).
 */
final class DeskDisplayNotFound extends RuntimeException {}
