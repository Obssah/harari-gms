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
 *
 * libmagic reports every WebM as video/webm, so a WebM is read up to its
 * track list and accepted as audio/webm only when its one track is Opus
 * audio: the voice notes browsers record (ADR-0038 point 3; issue #968).
 * Video WebM stays refused.
 */
final class EvidenceType
{
    public const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const WEBM = 'audio/webm';

    /** The EBML element IDs a WebM is read by (Matroska, RFC 9559 §5.1). */
    private const EBML_HEADER = 0x1A45DFA3;

    private const EBML_DOC_TYPE = 0x4282;

    private const EBML_SEGMENT = 0x18538067;

    private const EBML_TRACKS = 0x1654AE6B;

    private const EBML_TRACK_ENTRY = 0xAE;

    private const EBML_TRACK_TYPE = 0x83;

    private const EBML_CODEC_ID = 0x86;

    private const EBML_CLUSTER = 0x1F43B675;

    /** TrackType 2 is audio (RFC 9559 §5.1.4.1.3). */
    private const EBML_AUDIO_TRACK = 2;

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
        'audio/webm' => self::WEBM,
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

        if ($detected === 'video/webm' || $detected === self::WEBM) {
            return self::webmType($bytes);
        }

        return is_string($detected) ? (self::DETECTED[$detected] ?? null) : null;
    }

    /**
     * audio/webm when the WebM's track list, before any media, holds one
     * track and it is Opus audio; otherwise null. Only the header and the
     * track list are read, element by element, never the media.
     */
    private static function webmType(string $bytes): ?string
    {
        $header = self::ebmlElement($bytes, 0);
        if ($header === null || $header['id'] !== self::EBML_HEADER || $header['size'] === null
            || self::ebmlChild($bytes, $header, self::EBML_DOC_TYPE) !== 'webm') {
            return null;
        }

        $segment = self::ebmlElement($bytes, $header['start'] + $header['size']);
        if ($segment === null || $segment['id'] !== self::EBML_SEGMENT) {
            return null;
        }

        $end = $segment['size'] === null ? strlen($bytes) : min(strlen($bytes), $segment['start'] + $segment['size']);
        $at = $segment['start'];

        while ($at < $end) {
            $element = self::ebmlElement($bytes, $at);
            // The track list comes before the media (RFC 9559 §6.3).
            if ($element === null || $element['size'] === null || $element['id'] === self::EBML_CLUSTER) {
                return null;
            }
            if ($element['id'] === self::EBML_TRACKS) {
                return self::isOneOpusTrack($bytes, $element) ? self::WEBM : null;
            }
            $at = $element['start'] + $element['size'];
        }

        return null;
    }

    /**
     * @param  array{id: int, start: int, size: int|null}  $tracks
     */
    private static function isOneOpusTrack(string $bytes, array $tracks): bool
    {
        $entries = self::ebmlChildren($bytes, $tracks);
        if ($entries === null || count($entries) !== 1 || $entries[0]['id'] !== self::EBML_TRACK_ENTRY) {
            return false;
        }

        $type = self::ebmlChild($bytes, $entries[0], self::EBML_TRACK_TYPE);

        return $type !== null && self::ebmlUnsigned($type) === self::EBML_AUDIO_TRACK
            && self::ebmlChild($bytes, $entries[0], self::EBML_CODEC_ID) === 'A_OPUS';
    }

    /** An unsigned integer element's value, or null when it is longer than 7 bytes. */
    private static function ebmlUnsigned(string $data): ?int
    {
        if (strlen($data) > 7) {
            return null;
        }

        $value = 0;
        foreach (str_split($data) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        return $value;
    }

    /**
     * The data of the first child with this ID, or null when there is none.
     *
     * @param  array{id: int, start: int, size: int|null}  $parent
     */
    private static function ebmlChild(string $bytes, array $parent, int $id): ?string
    {
        foreach (self::ebmlChildren($bytes, $parent) ?? [] as $child) {
            if ($child['id'] === $id && $child['size'] !== null) {
                return substr($bytes, $child['start'], $child['size']);
            }
        }

        return null;
    }

    /**
     * The children of an element of known size, or null when one does not
     * read or runs past it.
     *
     * @param  array{id: int, start: int, size: int|null}  $parent
     * @return list<array{id: int, start: int, size: int|null}>|null
     */
    private static function ebmlChildren(string $bytes, array $parent): ?array
    {
        if ($parent['size'] === null) {
            return null;
        }

        $end = $parent['start'] + $parent['size'];
        $children = [];

        for ($at = $parent['start']; $at < $end;) {
            $child = self::ebmlElement($bytes, $at);
            if ($child === null || $child['size'] === null || $end < $child['start'] + $child['size']) {
                return null;
            }
            $children[] = $child;
            $at = $child['start'] + $child['size'];
        }

        return $children;
    }

    /**
     * The element at $at: its ID (marker bits kept), where its data starts
     * and its size (null when unknown), or null when it does not read or
     * its data runs past the end of the file.
     *
     * @return array{id: int, start: int, size: int|null}|null
     */
    private static function ebmlElement(string $bytes, int $at): ?array
    {
        $id = self::ebmlNumber($bytes, $at, 4, true);
        if ($id === null) {
            return null;
        }
        $size = self::ebmlNumber($bytes, $at + $id['length'], 8, false);
        if ($size === null) {
            return null;
        }

        $start = $at + $id['length'] + $size['length'];
        $known = $size['value'] !== (1 << (7 * $size['length'])) - 1;
        if ($known && $start + $size['value'] > strlen($bytes)) {
            return null;
        }

        return ['id' => $id['value'], 'start' => $start, 'size' => $known ? $size['value'] : null];
    }

    /**
     * An EBML variable-length number (RFC 8794 §4): its value, with or
     * without the length marker, and how many bytes it takes.
     *
     * @return array{value: int, length: int}|null
     */
    private static function ebmlNumber(string $bytes, int $at, int $maxLength, bool $keepMarker): ?array
    {
        if ($at >= strlen($bytes)) {
            return null;
        }

        $first = ord($bytes[$at]);
        $length = 1;
        while ($length <= $maxLength && ($first & (0x80 >> ($length - 1))) === 0) {
            $length++;
        }
        if ($length > $maxLength || $at + $length > strlen($bytes)) {
            return null;
        }

        $value = $keepMarker ? $first : $first & ((0x80 >> ($length - 1)) - 1);
        for ($i = 1; $i < $length; $i++) {
            $value = ($value << 8) | ord($bytes[$at + $i]);
        }

        return ['value' => $value, 'length' => $length];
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
