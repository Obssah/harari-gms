<?php

namespace App\Domain\Audit;

use RuntimeException;

/**
 * The person may not place or lift this hold: not a DPO (or auditor, to
 * lift), or lifting a hold they placed themselves (Q47).
 */
final class LegalHoldRefused extends RuntimeException {}
