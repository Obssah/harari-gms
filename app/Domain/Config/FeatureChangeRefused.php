<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only an administrator in force changes a feature flag or an AI kill
 * switch (staff-console-map.md D13; Q93).
 */
final class FeatureChangeRefused extends RuntimeException {}
