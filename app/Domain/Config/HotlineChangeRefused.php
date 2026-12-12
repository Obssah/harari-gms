<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only an administrator in force sets a hotline number (screens A01, A02b;
 * Q160).
 */
final class HotlineChangeRefused extends RuntimeException {}
