<?php

namespace App\Domain\Evidence;

use finfo;

/**
 * The evidence allow-list (ADR-0011, A12): a file is what its bytes say,
 * never what its name or the browser says. Anything else is refused,
 * including SVG, HTML, scripts and executables.
 *
 * libmagic reports many Office files as plain ZIP, so a ZIP is opened
 * (its central directory only, in memory) and accepted as DOCX or XLSX
 * when it holds the parts that make one. Files with macros
 * (vbaProject.bin) are refused.
 */
final class EvidenceType
{
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** The "version made by" host of a ZIP entry whose external attributes hold a Unix mode. */
    private const ZIP_MADE_ON_UNIX = 3;

    /** What libmagic says => the type we store. */
    private const DETECTED = [
        'image/jpeg' => 'image/jpeg',
        'image/png' => 'image/png',
        'image/webp' => 'image/webp',
        'image/heic' => 'image/heic',
        'image/heif' => 'image/heic',
        'application/pdf' => 'application/pdf',
        'audio/mpeg' => 'audio/mpeg',
        'audio/mp4' => 'audio/mp4',
        'audio/x-m4a' => 'audio/mp4',
        'audio/ogg' => 'audio/ogg',
        'video/mp4' => 'video/mp4',
        self::DOCX => self::DOCX,
        self::XLSX => self::XLSX,
    ];

    /**
     * @return list<string> the types that can be stored
     */
    public static function allowed(): array
    {
        return array_values(array_unique(self::DETECTED));
    }

    /**
     * The type to store, or null when the file is not allowed.
     */
    public static function detect(string $bytes): ?string
    {
        $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if ($detected === 'application/zip' || $detected === self::DOCX || $detected === self::XLSX) {
            return self::officeType($bytes);
        }

        return is_string($detected) ? (self::DETECTED[$detected] ?? null) : null;
    }

    private static function officeType(string $bytes): ?string
    {
        $names = self::zipEntryNames($bytes);

        if ($names === null || ! in_array('[Content_Types].xml', $names, true)) {
            return null;
        }

        foreach ($names as $name) {
            if (str_ends_with(strtolower($name), 'vbaproject.bin') || ! self::isPlainPartName($name)) {
                return null;
            }
        }

        return match (true) {
            in_array('word/document.xml', $names, true) => self::DOCX,
            in_array('xl/workbook.xml', $names, true) => self::XLSX,
            default => null,
        };
    }

    /**
     * Whether a part name could be in an Office package: a relative path
     * with no "." or ".." step, no backslash and no control character
     * (ECMA-376 Part 2 §6.2.2; ASVS V5.2; issue #819). A name that climbs
     * out of the folder it is unpacked into is refused wherever it ends up.
     */
    private static function isPlainPartName(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return false;
        }

        foreach (explode('/', rtrim($name, '/')) as $step) {
            if ($step === '' || $step === '.' || $step === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * The file names in a ZIP's central directory, or null when it is not
     * a well-formed single-disk ZIP, or when an entry is a symbolic link
     * (a Unix mode of 0120000 in its external attributes; ASVS V5.2; issue
     * #819): an Office package holds none, and unpacked, one could point
     * anywhere on the disk.
     *
     * @return list<string>|null
     */
    private static function zipEntryNames(string $bytes): ?array
    {
        // The end-of-central-directory record is in the last 22 + 65535 bytes.
        $tail = substr($bytes, -65557);
        $at = strrpos($tail, "PK\x05\x06");

        if ($at === false || strlen($tail) - $at < 22) {
            return null;
        }

        /** @var array{entries: int, size: int, offset: int} $end */
        $end = unpack('ventries/Vsize/Voffset', $tail, $at + 10);

        if (strlen($bytes) < $end['offset'] + $end['size'] || $end['entries'] > 10000) {
            return null;
        }

        $names = [];
        $pos = $end['offset'];

        for ($i = 0; $i < $end['entries']; $i++) {
            if (substr($bytes, $pos, 4) !== "PK\x01\x02" || $pos + 46 > strlen($bytes)) {
                return null;
            }

            /** @var array{made: int, name: int, extra: int, comment: int, disk: int, internal: int, external: int} $entry */
            $entry = unpack('vmade', $bytes, $pos + 4) + unpack('vname/vextra/vcomment/vdisk/vinternal/Vexternal', $bytes, $pos + 28);
            if ($entry['made'] >> 8 === self::ZIP_MADE_ON_UNIX && ($entry['external'] >> 16 & 0170000) === 0120000) {
                return null;
            }
            $names[] = substr($bytes, $pos + 46, $entry['name']);
            $pos += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
        }

        return $names;
    }
}
