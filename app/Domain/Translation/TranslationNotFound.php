<?php

namespace App\Domain\Translation;

use RuntimeException;

/** There is no such key, or no string to approve (screen D14). */
final class TranslationNotFound extends RuntimeException {}
