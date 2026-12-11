<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * No such feature flag, or no such AI capability or language (D13; Q93).
 */
final class FeatureNotFound extends RuntimeException {}
