<?php

namespace App\Support\Translation;

use RuntimeException;

/**
 * A kit file that cannot be read or written. The message is a reason
 * code (format, size, unreadable, encoding, columns, unwritable) that
 * screen D14 turns into a sentence in the staff member's language.
 */
final class TranslationFileException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Translation file: {$reason}");
    }
}
