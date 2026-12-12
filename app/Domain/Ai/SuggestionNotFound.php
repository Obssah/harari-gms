<?php

namespace App\Domain\Ai;

use RuntimeException;

/** No such suggestion or case that the person may see. */
final class SuggestionNotFound extends RuntimeException {}
