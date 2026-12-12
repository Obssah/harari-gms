<?php

namespace App\Domain\Audit;

use RuntimeException;

/** No data-subject request, case or staff member has that id. */
final class SubjectRequestNotFound extends RuntimeException {}
