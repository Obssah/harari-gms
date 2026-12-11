<?php

namespace App\Domain\Audit;

use RuntimeException;

/** Only the DPO changes a retention period. */
final class RetentionChangeRefused extends RuntimeException {}
