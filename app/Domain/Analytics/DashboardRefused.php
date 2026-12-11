<?php

namespace App\Domain\Analytics;

use RuntimeException;

/**
 * Only the President's Office viewer or an office head in force reads the
 * executive dashboard (C17; domain-model.md §7; Q91).
 */
final class DashboardRefused extends RuntimeException {}
