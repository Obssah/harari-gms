<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Translation/Support/TranslationFile.php. Changes: GMS kit rows (id, en, reference, text, state, note) instead of the portal catalogue and models; XLIFF 1.2 added in the Gate D kit layout, read without DTDs or external entities; formula prefixes escaped in csv and xlsx (asvs-mapping.md V5) and unescaped on the way back; an unpacked-size limit for xlsx; TranslationFileException instead of abort() and validation messages; no origin column, since every text comes from a person. */

namespace App\Support\Translation;

use DOMDocument;
use DOMElement;
use Generator;
use JsonException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;
use ZipArchive;

/**
 * The translator kit on disk (issue #94; i18n.md §4.2). One file per
 * locale, in XLIFF 1.2, xlsx, csv or flat json. Each unit is a key, or a
 * key and a plural form ("case.days_left#other"; PluralForms).
 *
 * Writing takes kit rows; reading returns unit id → text, and nothing
 * else from the file is trusted: the English, the reference and the state
 * come from the database again on import.
 */
final class TranslationFile
{
    /** Format → file extension. */
    public const FORMATS = ['xliff' => 'xlf', 'xlsx' => 'xlsx', 'csv' => 'csv', 'json' => 'json'];

    /** Largest file read. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Largest total an xlsx may unpack to. */
    public const MAX_UNPACKED_BYTES = 50 * 1024 * 1024;

    private const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:1.2';

    /** Cells a spreadsheet would run as a formula (OWASP CSV injection). */
    private const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    public static function formatOf(string $fileName): ?string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $format = array_search($extension === 'xliff' ? 'xlf' : $extension, self::FORMATS, true);

        return $format === false ? null : $format;
    }

    /**
     * @param  list<array{id: string, en: string, reference: string, text: string, state: string, note: string}>  $rows
     */
    public function write(string $path, string $format, string $locale, array $rows): void
    {
        match ($format) {
            'xliff' => file_put_contents($path, $this->xliff($locale, $rows)),
            'json' => file_put_contents($path, self::encode(array_column($rows, 'text', 'id'))),
            'csv' => $this->writeCsv($path, $locale, $rows),
            'xlsx' => $this->writeXlsx($path, $locale, $rows),
            default => throw new TranslationFileException('format'),
        };
    }

    /**
     * The layout of the language files in the repository, so a json kit
     * diffs cleanly against them.
     *
     * @param  array<string, string>  $values
     */
    public static function encode(array $values): string
    {
        return json_encode((object) $values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Reads a kit into unit id → text for the locale.
     *
     * @return array<string, string>
     *
     * @throws TranslationFileException
     */
    public function read(string $path, string $format, string $locale): array
    {
        if (! array_key_exists($format, self::FORMATS)) {
            throw new TranslationFileException('format');
        }
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new TranslationFileException('size');
        }

        try {
            $values = match ($format) {
                'xliff' => $this->readXliff((string) file_get_contents($path)),
                'json' => $this->readJson($path),
                'csv' => $this->readSheet($this->csvRows($path), $locale),
                default => $this->readSheet($this->xlsxRows($path), $locale),
            };
        } catch (TranslationFileException $e) {
            throw $e;
        } catch (Throwable) {
            throw new TranslationFileException('unreadable');
        }

        foreach ($values as $text) {
            if (! mb_check_encoding($text, 'UTF-8')) {
                throw new TranslationFileException('encoding');
            }
        }

        return $values;
    }

    /** A cell that a spreadsheet would run gets a leading apostrophe. */
    public static function escapeCell(string $text): string
    {
        return $text !== '' && in_array($text[0], self::FORMULA_START, true) ? "'".$text : $text;
    }

    /** Undoes escapeCell(), so a round trip gives back the text. */
    public static function unescapeCell(string $text): string
    {
        return strlen($text) > 1 && $text[0] === "'" && in_array($text[1], self::FORMULA_START, true) ? substr($text, 1) : $text;
    }

    /**
     * @param  list<array{id: string, en: string, reference: string, text: string, state: string, note: string}>  $rows
     */
    private function xliff(string $locale, array $rows): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $xliff = $dom->createElementNS(self::XLIFF_NS, 'xliff');
        $xliff->setAttribute('version', '1.2');
        $dom->appendChild($xliff);

        $file = self::element($dom, $xliff, 'file');
        $file->setAttribute('source-language', 'en');
        $file->setAttribute('target-language', $locale);
        $file->setAttribute('datatype', 'plaintext');
        $file->setAttribute('original', 'gms-ui');
        $body = self::element($dom, $file, 'body');

        foreach ($rows as $row) {
            $unit = self::element($dom, $body, 'trans-unit');
            $unit->setAttribute('id', $row['id']);
            self::element($dom, $unit, 'source', $row['en']);
            self::element($dom, $unit, 'target', $row['text'])->setAttribute('state', $row['state']);
            if ($row['reference'] !== '') {
                self::element($dom, $unit, 'note', $row['reference'])->setAttribute('from', 'reference-am');
            }
            if ($row['note'] !== '') {
                self::element($dom, $unit, 'note', $row['note'])->setAttribute('from', 'gms');
            }
        }

        return (string) $dom->saveXML();
    }

    /** A new element in the XLIFF namespace, with text if given, appended to $parent. */
    private static function element(DOMDocument $dom, DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        $element = $dom->createElementNS(self::XLIFF_NS, $name);
        if ($text !== null) {
            $element->appendChild($dom->createTextNode($text));
        }
        $parent->appendChild($element);

        return $element;
    }

    /**
     * @return array<string, string>
     */
    private function readXliff(string $xml): array
    {
        // No DTD, so no entity can be declared, let alone an external one.
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new TranslationFileException('unreadable');
        }

        $dom = new DOMDocument;
        if (! $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new TranslationFileException('unreadable');
        }

        $values = [];
        foreach ($dom->getElementsByTagNameNS(self::XLIFF_NS, 'trans-unit') as $unit) {
            $id = trim($unit->getAttribute('id'));
            $target = $unit->getElementsByTagNameNS(self::XLIFF_NS, 'target')->item(0);
            if ($id !== '' && $target !== null) {
                $values[$id] = $target->textContent;
            }
        }

        return $values;
    }

    /**
     * @param  list<array{id: string, en: string, reference: string, text: string, state: string, note: string}>  $rows
     */
    private function writeCsv(string $path, string $locale, array $rows): void
    {
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new TranslationFileException('unwritable');
        }
        // A byte-order mark so spreadsheet programs open the file as UTF-8 (Ethiopic script).
        fwrite($out, "\u{FEFF}");
        fputcsv($out, self::headings($locale), escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(self::escapeCell(...), self::cells($row)), escape: '');
        }
        fclose($out);
    }

    /**
     * @param  list<array{id: string, en: string, reference: string, text: string, state: string, note: string}>  $rows
     */
    private function writeXlsx(string $path, string $locale, array $rows): void
    {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(self::headings($locale)));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(self::escapeCell(...), self::cells($row))));
        }
        $writer->close();
    }

    /** @return list<string> */
    private static function headings(string $locale): array
    {
        return ['key', 'en', 'reference_am', $locale, 'state', 'note'];
    }

    /**
     * @param  array{id: string, en: string, reference: string, text: string, state: string, note: string}  $row
     * @return list<string>
     */
    private static function cells(array $row): array
    {
        return [$row['id'], $row['en'], $row['reference'], $row['text'], $row['state'], $row['note']];
    }

    /**
     * @return array<string, string>
     */
    private function readJson(string $path): array
    {
        try {
            $data = json_decode((string) file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new TranslationFileException('unreadable');
        }
        if (! is_array($data)) {
            throw new TranslationFileException('unreadable');
        }

        $values = [];
        foreach ($data as $key => $text) {
            if (is_string($key) && is_string($text)) {
                $values[$key] = $text;
            }
        }

        return $values;
    }

    /**
     * The key column and the locale's column, found by their headings.
     *
     * @param  iterable<array<mixed>>  $rows
     * @return array<string, string>
     */
    private function readSheet(iterable $rows, string $locale): array
    {
        $keyColumn = null;
        $textColumn = null;
        $values = [];
        foreach ($rows as $cells) {
            $cells = array_values(array_map(fn (mixed $cell): string => is_scalar($cell) ? (string) $cell : '', $cells));
            if ($keyColumn === null) {
                $headings = array_map(fn (string $h): string => strtolower(trim(str_replace("\u{FEFF}", '', $h))), $cells);
                $keyColumn = array_search('key', $headings, true);
                $textColumn = array_search($locale, $headings, true);
                if ($keyColumn === false || $textColumn === false) {
                    throw new TranslationFileException('columns');
                }

                continue;
            }
            $key = trim($cells[$keyColumn] ?? '');
            if ($key !== '') {
                $values[$key] = self::unescapeCell(str_replace("\r\n", "\n", $cells[$textColumn] ?? ''));
            }
        }

        return $values;
    }

    /**
     * @return Generator<array<mixed>>
     */
    private function csvRows(string $path): Generator
    {
        $in = fopen($path, 'rb');
        if ($in === false) {
            return;
        }
        while (($row = fgetcsv($in, escape: '')) !== false) {
            yield $row;
        }
        fclose($in);
    }

    /**
     * @return Generator<array<mixed>>
     */
    private function xlsxRows(string $path): Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new TranslationFileException('unreadable');
        }
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $unpacked += $stat === false ? 0 : $stat['size'];
        }
        $zip->close();
        if ($unpacked > self::MAX_UNPACKED_BYTES) {
            throw new TranslationFileException('size');
        }

        $reader = new XlsxReader;
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                yield $row->toArray();
            }

            break;
        }
        $reader->close();
    }
}
