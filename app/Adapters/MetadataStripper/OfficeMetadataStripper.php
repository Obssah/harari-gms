<?php

namespace App\Adapters\MetadataStripper;

use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\SafeCopy;
use App\Ports\MetadataStripper;
use SimpleXMLElement;
use Throwable;
use ZipArchive;

/**
 * The safe copy of a DOCX or XLSX file without its document properties
 * and the names of the people who wrote in it (threat model TM-6.2;
 * ADR-0011 step 4; Q194).
 *
 * An Office file is a zip of XML parts. The copy keeps every part, so the
 * document reads the same, but:
 *
 * - the core, extended and custom properties (author, last modified by,
 *   company, manager, template path, dates, custom fields) are emptied,
 *   wherever the package's relationships put them;
 * - in the document's own parts, the author, initials and account ids of
 *   comments, tracked changes and people are blanked, and so are the
 *   names in a workbook's comment authors and people list;
 * - every entry gets the same fixed date, as the zip's own dates show
 *   when, and in which time zone, the file was saved.
 *
 * The rest of ADR-0011 step 5 (re-rendering, dropping macros and outside
 * links) is the v1.1 CDR. A package with more than MAX_ENTRIES parts or
 * more than MAX_UNPACKED_BYTES unpacked, or one that cannot be read, gets
 * no safe copy: staff download the original, behind its warning.
 */
final class OfficeMetadataStripper implements MetadataStripper
{
    public const MAX_ENTRIES = 2000;

    public const MAX_UNPACKED_BYTES = 100 * 1024 * 1024;

    /** 1980-01-01 00:00 UTC, the earliest date a zip entry holds. */
    public const FIXED_MTIME = 315532800;

    private const PARTS = [
        EvidenceType::DOCX => 'word/',
        EvidenceType::XLSX => 'xl/',
    ];

    private const RELATIONSHIP = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const EMPTY_PROPERTIES = [
        'core-properties' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"/>',
        'extended-properties' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"/>',
        'custom-properties' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"/>',
    ];

    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy
    {
        if (! isset(self::PARTS[$mimeType]) || ! class_exists(ZipArchive::class)) {
            return null;
        }

        $in = self::scratchFile();
        $out = self::scratchFile();

        try {
            // The plaintext is on disk only while this runs, readable by
            // this user alone.
            $handle = fopen($in, 'xb');
            if ($handle === false) {
                return null;
            }
            chmod($in, 0600);
            $written = fwrite($handle, $bytes);
            fclose($handle);
            if ($written !== strlen($bytes)) {
                return null;
            }

            $copy = self::rewrite($in, $out, self::PARTS[$mimeType]);

            return $copy !== null ? new SafeCopy($copy, $mimeType) : null;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    private static function rewrite(string $in, string $out, string $documentFolder): ?string
    {
        $source = new ZipArchive;
        if ($source->open($in, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $count = $source->count();
            if ($count < 1 || $count > self::MAX_ENTRIES) {
                return null;
            }

            $unpacked = 0;
            for ($i = 0; $i < $count; $i++) {
                $stat = $source->statIndex($i);
                if ($stat === false) {
                    return null;
                }
                $unpacked += $stat['size'];
                if ($unpacked > self::MAX_UNPACKED_BYTES) {
                    return null;
                }
            }

            $properties = self::propertyParts($source);

            $target = new ZipArchive;
            if ($target->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return null;
            }

            for ($i = 0; $i < $count; $i++) {
                $name = (string) $source->getNameIndex($i);
                if (str_ends_with($name, '/')) {
                    $target->addEmptyDir(rtrim($name, '/'));
                } else {
                    $data = $source->getFromIndex($i);
                    if ($data === false) {
                        $target->close();

                        return null;
                    }
                    $target->addFromString($name, self::clean($name, $data, $properties, $documentFolder));
                }
                $index = $target->locateName($name);
                if ($index !== false) {
                    $target->setMtimeIndex($index, self::FIXED_MTIME);
                }
            }

            if (! $target->close()) {
                return null;
            }
        } finally {
            $source->close();
        }

        $copy = file_get_contents($out);

        return $copy === false || $copy === '' ? null : $copy;
    }

    /**
     * The parts the package's relationships name as its properties, by
     * kind ('core-properties', …), plus the usual names.
     *
     * @return array<string, string> part name => kind
     */
    private static function propertyParts(ZipArchive $zip): array
    {
        $parts = [
            'docProps/core.xml' => 'core-properties',
            'docProps/app.xml' => 'extended-properties',
            'docProps/custom.xml' => 'custom-properties',
        ];

        $rels = $zip->getFromName('_rels/.rels');
        if ($rels === false) {
            return $parts;
        }

        $xml = @simplexml_load_string($rels, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            return $parts;
        }

        foreach ($xml->children(self::RELATIONSHIP)->Relationship as $relationship) {
            // The attributes have no namespace, unlike their element.
            $attributes = $relationship->attributes();
            $type = (string) $attributes['Type'];
            foreach (array_keys(self::EMPTY_PROPERTIES) as $kind) {
                if (str_ends_with($type, '/'.$kind) && (string) $attributes['TargetMode'] !== 'External') {
                    $parts[ltrim((string) $attributes['Target'], '/')] = $kind;
                }
            }
        }

        return $parts;
    }

    /**
     * @param  array<string, string>  $properties
     */
    private static function clean(string $name, string $data, array $properties, string $documentFolder): string
    {
        if (isset($properties[$name])) {
            return self::EMPTY_PROPERTIES[$properties[$name]];
        }

        if (! str_starts_with($name, $documentFolder) || ! preg_match('/\.(xml|rels)$/i', $name)) {
            return $data;
        }

        // Comments, tracked changes and people: who wrote them.
        $data = (string) preg_replace('/(\s(?:[A-Za-z][\w.-]*:)?(?:author|initials|userId|providerId))="[^"]*"/', '$1=""', $data);

        if (str_starts_with($name, 'xl/persons/')) {
            $data = (string) preg_replace('/(\sdisplayName)="[^"]*"/', '$1=""', $data);
        }

        if (preg_match('#^xl/comments[^/]*\.xml$#i', $name) === 1) {
            $data = (string) preg_replace('#<((?:[A-Za-z][\w.-]*:)?author)>[^<]*</\1>#', '<$1></$1>', $data);
        }

        return $data;
    }

    private static function scratchFile(): string
    {
        return sys_get_temp_dir().'/gms-office-'.bin2hex(random_bytes(16)).'.zip';
    }
}
