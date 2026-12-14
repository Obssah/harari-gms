<?php

namespace App\Domain\Evidence;

/**
 * A12 defaults. The size limit is checked here; the file count per case is
 * checked in citizen.add_evidence (evidence.citizen_file_cap(), Q45).
 * On the citizen site a file may come in parts (PartialUploads, #926),
 * but the whole file is held to the same limit.
 */
final class EvidenceLimits
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_CITIZEN_FILES = 3;

    public const MAX_FILENAME_LENGTH = 255;

    /** A voice note plays for at most 5 minutes (ADR-0038 point 2; Q283). */
    public const MAX_VOICE_NOTE_SECONDS = 300;

    /**
     * The name as the filer gave it, made safe to store and show: no path,
     * no control or bidi-override characters, at most 255 characters.
     */
    public static function cleanFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim(mb_substr($name, 0, self::MAX_FILENAME_LENGTH));

        return $name === '' || $name === '.' || $name === '..' ? 'file' : $name;
    }
}
