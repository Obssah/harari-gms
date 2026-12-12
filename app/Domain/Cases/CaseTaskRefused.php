<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * The person may not do this to the task, or it cannot be done now: the
 * task is closed, or the case is not being worked on (C05e; Q128).
 */
final class CaseTaskRefused extends RuntimeException {}
