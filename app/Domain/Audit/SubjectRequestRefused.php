<?php

namespace App\Domain\Audit;

use RuntimeException;

/** Only the DPO keeps the register of data-subject requests, and a step is refused in the request's present state. */
final class SubjectRequestRefused extends RuntimeException {}
