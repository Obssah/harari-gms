<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * The person may not do this to the corrective action, or it cannot be done
 * now: it is closed, or the case does not fit (staff-console-map.md C16;
 * issue #309; Q115).
 */
final class CorrectiveActionRefused extends RuntimeException {}
