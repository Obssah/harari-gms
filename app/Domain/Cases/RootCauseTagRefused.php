<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * The case cannot be tagged now: it has not left triage, or it already
 * has that root cause (staff-console-map.md C16; issue #307; Q114).
 */
final class RootCauseTagRefused extends RuntimeException {}
