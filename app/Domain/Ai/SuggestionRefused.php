<?php

namespace App\Domain\Ai;

use RuntimeException;

/** A suggestion that may not be recorded or decided now (ADR-0012; Q111). */
final class SuggestionRefused extends RuntimeException {}
