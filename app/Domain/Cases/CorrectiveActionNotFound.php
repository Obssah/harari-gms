<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * No corrective action with that id, or one the person's scope does not
 * cover. The two are not told apart (issue #309).
 */
final class CorrectiveActionNotFound extends RuntimeException {}
