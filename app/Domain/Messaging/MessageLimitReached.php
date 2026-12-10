<?php

namespace App\Domain\Messaging;

use RuntimeException;

/**
 * The filer has sent the most messages a case takes in one local day
 * (Q51; SQLSTATE 53400). It lifts at the next local midnight.
 */
final class MessageLimitReached extends RuntimeException {}
