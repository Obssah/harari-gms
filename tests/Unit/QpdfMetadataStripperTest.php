<?php

use App\Adapters\MetadataStripper\QpdfMetadataStripper;
use Symfony\Component\Process\Process;

/*
| The PDF safe copy (issue #705; threat model TM-6.2 and §10 item 2;
| Q194, Q197) keeps the pages and drops the document information, the XMP
| streams, application data and the authors of comments. It needs qpdf,
| as the worker host and CI have it. Synthetic names only.
*/

/**
 * A PDF of the given objects, with a correct cross-reference table.
 *
 * @param  array<int, string>  $objects  number => body
 */
function qpdPdf(array $objects, string $trailer = ''): string
{
    $pdf = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
    }
    $size = max(array_keys($objects)) + 1;
    $xref = strlen($pdf);
    $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
    for ($n = 1; $n < $size; $n++) {
        $pdf .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 65535 f \n";
    }

    return $pdf."trailer\n<< /Size {$size} /Root 1 0 R {$trailer}>>\nstartxref\n{$xref}\n%%EOF\n";
}

function qpdStream(string $dict, string $data): string
{
    return '<< '.$dict.' /Length '.strlen($data)." >>\nstream\n{$data}\nendstream";
}

/** A synthetic complaint letter with every kind of metadata the stripper drops, and a form field it keeps. */
function qpdLetter(): string
{
    $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><dc:creator>Abebe Kebede XMP</dc:creator></x:xmpmeta>';

    return qpdPdf([
        1 => '<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R /AcroForm << /Fields [9 0 R] >> >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 10 0 R >> >>'
            .' /Annots [8 0 R 9 0 R << /Subtype /Highlight /Rect [72 650 200 670] /QuadPoints [72 670 200 670 72 650 200 650] /T (Almaz Tesfaye Inline) >>]'
            .' /PieceInfo << /SyntheticApp << /Private (Abebe Kebede Private) >> >> >>',
        4 => qpdStream('', 'BT /F1 12 Tf 72 720 Td (Synthetic complaint about a road) Tj ET q 1 0 0 1 72 500 cm /Im1 Do Q'),
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        6 => qpdStream('/Type /Metadata /Subtype /XML', $xmp),
        7 => '<< /Author (Abebe Kebede Info) /Creator (Synthetic Writer 1.0) /Producer (Synthetic Producer) /CreationDate (D:20270101120000+03\'00\') >>',
        8 => '<< /Type /Annot /Subtype /Text /Rect [72 600 92 620] /Contents (Synthetic note on the road) /T (Almaz Tesfaye Note) >>',
        9 => '<< /Type /Annot /Subtype /Widget /FT /Tx /Rect [72 550 300 570] /T (synthetic_field_name) /V (Synthetic answer) >>',
        10 => qpdStream('/Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 /Metadata 11 0 R', "\x7f"),
        11 => qpdStream('/Type /Metadata /Subtype /XML', '<x:xmpmeta xmlns:x="adobe:ns:meta/"><dc:creator>Abebe Kebede Image</dc:creator></x:xmpmeta>'),
        12 => '<< /Author (Abebe Kebede Unreferenced) >>',
    ], '/Info 7 0 R ');
}

/**
 * Runs qpdf on $pdf with $arguments before the input file; [exit code, output].
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
function qpdQpdf(string $pdf, array $arguments, bool $output = true): array
{
    $in = tempnam(sys_get_temp_dir(), 'qpd');
    $out = tempnam(sys_get_temp_dir(), 'qpd');
    file_put_contents($in, $pdf);
    $process = new Process(['qpdf', ...$arguments, $in, ...($output ? [$out] : [])]);
    $process->run();
    $result = [(int) $process->getExitCode(), $output ? (string) file_get_contents($out) : $process->getOutput()];
    unlink($in);
    unlink($out);

    return $result;
}

/** The PDF uncompressed, one object after another, so a leftover name cannot hide in a compressed stream. */
function qpdReadable(string $pdf): string
{
    [$code, $qdf] = qpdQpdf($pdf, ['--qdf', '--object-streams=disable', '--decrypt']);
    expect($code)->toBe(0);

    return $qdf;
}

it('drops the document information, the XMP streams, application data and the comment authors (TM-6.2)', function () {
    $copy = (new QpdfMetadataStripper)->safeCopy(qpdLetter(), 'application/pdf');

    expect($copy)->not->toBeNull()
        ->and($copy->mimeType)->toBe('application/pdf')
        ->and($copy->bytes)->toStartWith('%PDF-');

    $readable = qpdReadable($copy->bytes);
    expect($readable)->not->toContain('Abebe Kebede')
        ->not->toContain('Almaz Tesfaye')
        ->not->toContain('Synthetic Writer')
        ->not->toContain('Synthetic Producer')
        ->not->toContain('/PieceInfo')
        ->not->toContain('/Metadata')
        ->not->toContain('/Info')
        // The page, its text, the image, the note's text and the form field stay.
        ->toContain('Synthetic complaint about a road')
        ->toContain('/Im1 Do')
        ->toContain('Synthetic note on the road')
        ->toContain('/T (synthetic_field_name)')
        ->toContain('Synthetic answer')
        ->and(qpdQpdf($copy->bytes, ['--check'], false)[0])->toBe(0)
        ->and(trim(qpdQpdf($copy->bytes, ['--show-npages'], false)[1]))->toBe('1');

    // The original had all of it.
    $original = qpdReadable(qpdLetter());
    expect($original)->toContain('Abebe Kebede Info')->toContain('Abebe Kebede XMP')->toContain('Abebe Kebede Image')
        ->toContain('Abebe Kebede Private')->toContain('Almaz Tesfaye Note')->toContain('Almaz Tesfaye Inline');
});

it('keeps the image data when it drops the image\'s own metadata', function () {
    $copy = (new QpdfMetadataStripper)->safeCopy(qpdLetter(), 'application/pdf');
    [$code, $json] = qpdQpdf($copy->bytes, ['--json=2', '--json-key=qpdf', '--json-stream-data=inline', '--decode-level=all'], false);
    $images = array_values(array_filter(
        json_decode($json, true, 1024, JSON_THROW_ON_ERROR)['qpdf'][1],
        fn (array $object): bool => ($object['stream']['dict']['/Subtype'] ?? null) === '/Image',
    ));

    expect($code)->toBe(0)
        ->and($images)->toHaveCount(1)
        ->and($images[0]['stream']['dict'])->not->toHaveKey('/Metadata')
        ->and(base64_decode($images[0]['stream']['data']))->toBe("\x7f");
});

it('writes a copy that is not encrypted, from a PDF anyone may open', function () {
    [$code, $encrypted] = qpdQpdf(qpdLetter(), ['--encrypt', '', 'synthetic-owner', '256', '--']);
    expect($code)->toBe(0)
        ->and(qpdQpdf($encrypted, ['--show-encryption'], false)[1])->toContain('R = 6');

    $copy = (new QpdfMetadataStripper)->safeCopy($encrypted, 'application/pdf');

    expect($copy)->not->toBeNull()
        ->and(qpdQpdf($copy->bytes, ['--show-encryption'], false)[1])->toContain('File is not encrypted')
        ->and(qpdReadable($copy->bytes))->not->toContain('Abebe Kebede')->toContain('Synthetic complaint about a road');
});

it('gives no copy of a PDF that needs a password, of what is not a PDF, or without qpdf', function () {
    [, $locked] = qpdQpdf(qpdLetter(), ['--encrypt', 'synthetic-user', 'synthetic-owner', '256', '--']);
    $stripper = new QpdfMetadataStripper;

    expect($stripper->safeCopy($locked, 'application/pdf'))->toBeNull()
        ->and($stripper->safeCopy("%PDF-1.4\n% Synthetic scanned intake form\n%%EOF\n", 'application/pdf'))->toBeNull()
        ->and($stripper->safeCopy('not a pdf at all', 'application/pdf'))->toBeNull()
        ->and($stripper->safeCopy(qpdLetter(), 'image/png'))->toBeNull()
        ->and($stripper->safeCopy(qpdLetter(), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))->toBeNull()
        ->and((new QpdfMetadataStripper('/nonexistent/qpdf'))->safeCopy(qpdLetter(), 'application/pdf'))->toBeNull();
});

it('gives the same copy each time, with a file id of its own', function () {
    $stripper = new QpdfMetadataStripper;
    $first = $stripper->safeCopy(qpdLetter(), 'application/pdf');
    $second = $stripper->safeCopy(qpdLetter(), 'application/pdf');
    $withId = qpdPdf([
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [] /Count 0 >>',
    ], '/ID [<0123456789abcdef0123456789abcdef> <0123456789abcdef0123456789abcdef>] ');

    expect($first?->bytes)->toBe($second?->bytes)
        ->and(qpdReadable((string) $stripper->safeCopy($withId, 'application/pdf')?->bytes))->not->toContain('0123456789abcdef');
});

it('leaves no scratch file behind, whether it worked or not', function () {
    $before = glob(sys_get_temp_dir().'/gms-pdf-*') ?: [];
    $stripper = new QpdfMetadataStripper;
    $stripper->safeCopy(qpdLetter(), 'application/pdf');
    $stripper->safeCopy('not a pdf at all', 'application/pdf');
    (new QpdfMetadataStripper('/nonexistent/qpdf'))->safeCopy(qpdLetter(), 'application/pdf');

    expect(glob(sys_get_temp_dir().'/gms-pdf-*') ?: [])->toBe($before);
});
