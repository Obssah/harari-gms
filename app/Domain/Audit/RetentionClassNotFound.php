<?php

namespace App\Domain\Audit;

use RuntimeException;

/** No retention class has that name. */
final class RetentionClassNotFound extends RuntimeException {}
