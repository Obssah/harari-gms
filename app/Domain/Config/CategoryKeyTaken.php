<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Another category already has this key; keys are stable and unique
 * (D03; Q94).
 */
final class CategoryKeyTaken extends RuntimeException {}
