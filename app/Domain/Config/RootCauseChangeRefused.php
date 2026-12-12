<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Only a content owner in force adds or changes a root cause
 * (staff-console-map.md C16; issue #307; Q114).
 */
final class RootCauseChangeRefused extends RuntimeException {}
