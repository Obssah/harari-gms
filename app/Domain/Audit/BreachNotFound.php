<?php

namespace App\Domain\Audit;

use RuntimeException;

/** No breach has that id. */
final class BreachNotFound extends RuntimeException {}
