<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only a content owner in force adds or changes a category
 * (staff-console-map.md D03; domain-model.md §7; Q94).
 */
final class CategoryChangeRefused extends RuntimeException {}
