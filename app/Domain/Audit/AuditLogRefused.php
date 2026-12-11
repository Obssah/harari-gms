<?php

namespace App\Domain\Audit;

use RuntimeException;

/**
 * Only an auditor or the DPO in force reads or exports the audit log
 * (C20; domain-model.md §7; Q88).
 */
final class AuditLogRefused extends RuntimeException {}
