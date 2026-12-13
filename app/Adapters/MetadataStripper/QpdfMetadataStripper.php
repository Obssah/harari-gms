<?php

namespace App\Adapters\MetadataStripper;

use App\Domain\Evidence\SafeCopy;
use App\Ports\MetadataStripper;
use stdClass;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The safe copy of a PDF without its document metadata and the names of
 * the people who commented on it (threat model TM-6.2 and §10 item 2;
 * ADR-0011 step 4; Q194, Q197).
 *
 * qpdf (Apache-2.0, a Debian package on the worker host) reads the PDF's
 * objects as JSON. The copy keeps every page and its content, but:
 *
 * - the document information dictionary (author, creator, producer,
 *   dates) is no longer referenced from the trailer;
 * - every /Metadata entry (the XMP streams of the document, its pages,
 *   images and fonts) and every /PieceInfo (an application's private
 *   data) is dropped;
 * - the author (/T) of each markup annotation, such as a comment or a
 *   highlight, is blanked; form field names, also /T, are kept;
 * - the file id is dropped, as its first half is meant to stay with the
 *   file for good; qpdf computes a new one from the content;
 * - qpdf writes a new file of the objects still referenced, so earlier
 *   revisions, unreferenced objects and the encryption are gone.
 *
 * Attachments, JavaScript and the page content itself are left as they
 * are, for the v1.1 CDR (ADR-0011 step 5). A PDF that qpdf cannot read,
 * one that needs a password, or one whose objects come to more than
 * MAX_JSON_BYTES gets no safe copy: staff download the original, behind
 * its warning. So does every PDF when qpdf is not installed.
 */
final readonly class QpdfMetadataStripper implements MetadataStripper
{
    public const TIMEOUT_SECONDS = 30;

    public const MAX_JSON_BYTES = 64 * 1024 * 1024;

    /** Keys dropped from every dictionary. */
    private const DROPPED = ['/Metadata', '/PieceInfo'];

    /** Annotation subtypes whose /T is the author (PDF 32000-1:2008, 12.5.6.2). */
    private const MARKUP = [
        '/Text', '/FreeText', '/Line', '/Square', '/Circle', '/Polygon', '/PolyLine', '/Highlight', '/Underline',
        '/Squiggly', '/StrikeOut', '/Stamp', '/Caret', '/Ink', '/FileAttachment', '/Sound', '/Redact',
    ];

    /** qpdf exits 3 when it repaired the file and only warned. */
    private const EXIT_CODES = [0, 3];

    public function __construct(private string $binary = 'qpdf') {}

    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy
    {
        if ($mimeType !== 'application/pdf') {
            return null;
        }

        $in = self::scratchFile('pdf');
        $patch = self::scratchFile('json');
        $out = self::scratchFile('pdf');

        try {
            // The plaintext is on disk only while this runs, readable by
            // this user alone.
            if (! self::writePrivate($in, $bytes)) {
                return null;
            }

            $objects = $this->run([$this->binary, '--json=2', '--json-key=qpdf', $in]);
            if ($objects === null || strlen($objects) > self::MAX_JSON_BYTES) {
                return null;
            }

            $changes = self::changes($objects);
            if ($changes === null || ! self::writePrivate($patch, $changes)) {
                return null;
            }

            if ($this->run([$this->binary, '--decrypt', '--deterministic-id', '--update-from-json='.$patch, $in, $out]) === null) {
                return null;
            }

            $copy = file_get_contents($out);

            return $copy === false || $copy === '' ? null : new SafeCopy($copy, 'application/pdf');
        } catch (Throwable) {
            return null;
        } finally {
            foreach ([$in, $patch, $out] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * Runs qpdf without a shell; its output, or null when it failed.
     *
     * @param  list<string>  $command
     */
    private function run(array $command): ?string
    {
        $process = new Process($command, null, null, null, self::TIMEOUT_SECONDS);
        $process->run();

        return in_array($process->getExitCode(), self::EXIT_CODES, true) ? $process->getOutput() : null;
    }

    /**
     * The objects that change, as qpdf's JSON for --update-from-json; null
     * when the JSON is not what qpdf writes.
     */
    private static function changes(string $json): ?string
    {
        $document = json_decode($json, false, 1024, JSON_THROW_ON_ERROR);
        if (! $document instanceof stdClass || ! isset($document->qpdf) || ! is_array($document->qpdf) || count($document->qpdf) !== 2) {
            return null;
        }
        [$header, $objects] = $document->qpdf;
        if (! $header instanceof stdClass || ! $objects instanceof stdClass) {
            return null;
        }

        $changed = new stdClass;
        foreach (get_object_vars($objects) as $key => $object) {
            if (! $object instanceof stdClass) {
                continue;
            }
            if ($key === 'trailer') {
                if (isset($object->value) && $object->value instanceof stdClass) {
                    unset($object->value->{'/Info'}, $object->value->{'/ID'});
                    $changed->{$key} = $object;
                }
            } elseif (property_exists($object, 'value')) {
                if (self::clean($object->value)) {
                    $changed->{$key} = $object;
                }
            } elseif (isset($object->stream) && $object->stream instanceof stdClass && isset($object->stream->dict)) {
                // Without "data", qpdf keeps the stream's data as it is.
                if (self::clean($object->stream->dict)) {
                    $changed->{$key} = (object) ['stream' => (object) ['dict' => $object->stream->dict]];
                }
            }
        }

        return json_encode(['qpdf' => [$header, $changed]], JSON_THROW_ON_ERROR);
    }

    /** Cleans a value and the dictionaries in it, in place; whether it changed. */
    private static function clean(mixed $value): bool
    {
        if (is_array($value)) {
            $changed = false;
            foreach ($value as $item) {
                $changed = self::clean($item) || $changed;
            }

            return $changed;
        }
        if (! $value instanceof stdClass) {
            return false;
        }

        $changed = false;
        foreach (self::DROPPED as $key) {
            if (property_exists($value, $key)) {
                unset($value->{$key});
                $changed = true;
            }
        }
        $subtype = $value->{'/Subtype'} ?? null;
        if (property_exists($value, '/T') && in_array($subtype, self::MARKUP, true) && $value->{'/T'} !== 'u:') {
            $value->{'/T'} = 'u:';
            $changed = true;
        }
        foreach (get_object_vars($value) as $item) {
            $changed = self::clean($item) || $changed;
        }

        return $changed;
    }

    private static function writePrivate(string $path, #[\SensitiveParameter] string $bytes): bool
    {
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            return false;
        }
        chmod($path, 0600);
        $written = fwrite($handle, $bytes);
        fclose($handle);

        return $written === strlen($bytes);
    }

    private static function scratchFile(string $extension): string
    {
        return sys_get_temp_dir().'/gms-pdf-'.bin2hex(random_bytes(16)).'.'.$extension;
    }
}
