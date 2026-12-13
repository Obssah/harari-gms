<?php

namespace App\Domain\Evidence;

use RuntimeException;

/**
 * Citizens together have added the most bytes allowed for the day
 * (evidence.citizen_daily_bytes(); threat model TM-6.4, Q193). Nothing is
 * wrong with the file or the case; it can be sent again tomorrow.
 */
final class EvidenceQuotaReached extends RuntimeException {}
