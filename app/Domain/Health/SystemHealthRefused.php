<?php

namespace App\Domain\Health;

use RuntimeException;

/**
 * Only an administrator in force reads the system health page (D18;
 * staff-console-map.md §5, §7; Q106).
 */
final class SystemHealthRefused extends RuntimeException {}
