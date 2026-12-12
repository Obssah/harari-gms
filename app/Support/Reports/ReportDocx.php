<?php

namespace App\Support\Reports;

use RuntimeException;
use ZipArchive;

/**
 * A scheduled report's DOCX (C19; issue #315; Q118): plain
 * WordprocessingML in a zip, written here so no new dependency is needed.
 * It holds the same text as the PDF, from ReportLayout, on a landscape
 * A4 page, marked with the report's language. Ethiopic-script reports ask
 * for Noto Sans Ethiopic, the others for Noto Sans; Word substitutes a
 * font it has when one is missing.
 */
final class ReportDocx
{
    private const TEAL = '0B5E63';

    private const INK_2 = '4D5E63';

    /**
     * @param  array{locale: string, title: string, scope: string, period: string, facts: ?string, columns: list<string>, rows: list<array{office: string, cells: list<string>}>, notes: list<string>, month: string}  $layout
     */
    public function render(array $layout): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gms-report-');
        if ($path === false) {
            throw new RuntimeException('No temporary file for the report.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The report could not be written.');
            }
            $zip->addFromString('[Content_Types].xml', self::contentTypes());
            $zip->addFromString('_rels/.rels', self::rels());
            $zip->addFromString('word/document.xml', $this->document($layout));
            $zip->close();

            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('The report could not be read back.');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    /**
     * The document part on its own, so tests can read it.
     *
     * @param  array{locale: string, title: string, scope: string, period: string, facts: ?string, columns: list<string>, rows: list<array{office: string, cells: list<string>}>, notes: list<string>, month: string}  $layout
     */
    public function document(array $layout): string
    {
        $font = in_array($layout['locale'], ['am', 'har'], true) ? 'Noto Sans Ethiopic' : 'Noto Sans';
        $run = fn (string $text, bool $bold = false, int $halfPoints = 18, ?string $colour = null): string => '<w:r><w:rPr>'
            .'<w:rFonts w:ascii="'.$font.'" w:hAnsi="'.$font.'" w:cs="'.$font.'" w:eastAsia="'.$font.'"/>'
            .($bold ? '<w:b/>' : '')
            .($colour !== null ? '<w:color w:val="'.$colour.'"/>' : '')
            .'<w:sz w:val="'.$halfPoints.'"/><w:szCs w:val="'.$halfPoints.'"/>'
            .'<w:lang w:val="'.self::xml($layout['locale']).'" w:bidi="'.self::xml($layout['locale']).'"/>'
            .'</w:rPr><w:t xml:space="preserve">'.self::xml($text).'</w:t></w:r>';
        $paragraph = fn (string $runs, string $align = 'left'): string => '<w:p><w:pPr><w:spacing w:after="60"/><w:jc w:val="'.$align.'"/></w:pPr>'.$runs.'</w:p>';
        $cell = fn (string $text, bool $bold, string $align): string => '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/></w:tcPr>'
            .$paragraph($run($text, $bold, 16), $align).'</w:tc>';

        $body = $paragraph($run($layout['title'], true, 26, self::TEAL))
            .$paragraph($run(__('brand.system', [], $layout['locale']), false, 18, self::INK_2))
            .$paragraph($run($layout['scope']))
            .$paragraph($run($layout['period']))
            .($layout['facts'] !== null ? $paragraph($run($layout['facts'])) : '');

        $header = '<w:tr><w:trPr><w:tblHeader/></w:trPr>';
        foreach ($layout['columns'] as $i => $column) {
            $header .= $cell($column, true, $i === 0 ? 'left' : 'right');
        }
        $rows = $header.'</w:tr>';
        foreach ($layout['rows'] as $row) {
            $rows .= '<w:tr>'.$cell($row['office'], false, 'left');
            foreach ($row['cells'] as $value) {
                $rows .= $cell($value, false, 'right');
            }
            $rows .= '</w:tr>';
        }
        $body .= '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/>'
            .'<w:tblBorders><w:bottom w:val="single" w:sz="4" w:color="'.self::TEAL.'"/><w:insideH w:val="single" w:sz="2" w:color="C9D6D8"/></w:tblBorders>'
            .'</w:tblPr>'.$rows.'</w:tbl>';

        foreach ($layout['notes'] as $note) {
            $body .= $paragraph($run($note, false, 16, self::INK_2));
        }

        // A4 landscape with 12.7 mm margins.
        $body .= '<w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>'
            .'<w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="360" w:footer="360" w:gutter="0"/></w:sectPr>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>';
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';
    }

    private static function rels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
