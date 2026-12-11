<?php

namespace App\Domain\Audit;

use RuntimeException;

/**
 * An export would hold more than 10 000 events: the person narrows the
 * range or the filters (Q88).
 */
final class AuditExportTooLarge extends RuntimeException {}
