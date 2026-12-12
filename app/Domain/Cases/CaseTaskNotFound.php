<?php

namespace App\Domain\Cases;

use RuntimeException;

/**
 * No task with that id, or one on a case the person cannot see. The two
 * are not told apart (C05e; Q128).
 */
final class CaseTaskNotFound extends RuntimeException {}
