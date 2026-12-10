<?php

namespace App\Domain\Audit;

use RuntimeException;

/** No such case, or no such hold (or one the person cannot see). */
final class LegalHoldNotFound extends RuntimeException {}
