<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * No such case, or one the person cannot see. The two are not told apart,
 * so the exclusion set does not leak (SQLSTATE P0002).
 */
final class CaseNotFound extends RuntimeException {}
