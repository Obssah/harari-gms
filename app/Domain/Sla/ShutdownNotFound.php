<?php

namespace App\Domain\Sla;

use RuntimeException;

/** No open shutdown has that id: it never existed, or it has ended. */
final class ShutdownNotFound extends RuntimeException {}
