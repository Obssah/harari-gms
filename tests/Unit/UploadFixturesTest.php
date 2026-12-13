<?php

use App\Adapters\MetadataStripper\GdMetadataStripper;
use App\Adapters\MetadataStripper\QpdfMetadataStripper;
use App\Domain\Evidence\EvidenceType;

/*
| The upload fixture suite of ASVS V5.2 (asvs-verification.md V5.2;
| issue #819): polyglots, symbolic links and names that climb out of an
| Office package. Bombs and pixel floods are in EvidenceTypeTest and
| OfficeMetadataStripperTest. Synthetic bytes only; nothing here is run.
*/

/** The Unix mode of a symbolic link (S_IFLNK and rwxrwxrwx). */
const UPF_SYMLINK_MODE = 0120777;

/**
 * A ZIP of $entries; each name in $links becomes a symbolic link whose
 * target is its body.
 *
 * @param  array<string, string>  $entries
 * @param  list<string>  $links
 */
function upfZip(array $entries, array $links = []): string
{
    $path = tempnam(sys_get_temp_dir(), 'gms-upf');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $body) {
        $zip->addFromString($name, $body);
        if (in_array($name, $links, true)) {
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, UPF_SYMLINK_MODE << 16);
        }
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** @return array<string, string> the parts of a minimal DOCX */
function upfDocx(): array
{
    return ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>'];
}

function upfJpeg(): string
{
    $image = imagecreatetruecolor(4, 3);
    ob_start();
    imagejpeg($image, null, 90);

    return (string) ob_get_clean();
}

function upfPng(): string
{
    $image = imagecreatetruecolor(4, 3);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** A PNG with a tEXt chunk put in after IHDR. */
function upfPngWithText(string $text): string
{
    $png = upfPng();
    $data = "Comment\0".$text;
    $chunk = pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
    $afterHeader = 8 + 4 + 4 + 13 + 4;

    return substr($png, 0, $afterHeader).$chunk.substr($png, $afterHeader);
}

/** A one-page PDF with a cross-reference table qpdf can read. */
function upfPdf(): string
{
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
    ];
    $pdf = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 4\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }

    return $pdf."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

it('refuses an Office package with a symbolic link in it, which unpacked could point anywhere', function () {
    $linked = upfZip([...upfDocx(), 'word/media/image1.png' => '/etc/passwd'], links: ['word/media/image1.png']);
    $plain = upfZip([...upfDocx(), 'word/media/image1.png' => '/etc/passwd']);

    expect(EvidenceType::detect($linked))->toBeNull()
        ->and(EvidenceType::detect($plain))->toBe(EvidenceType::DOCX);
});

it('refuses an Office package whose part names climb out of where it is unpacked', function (string $name) {
    expect(EvidenceType::detect(upfZip([...upfDocx(), $name => '<x/>'])))->toBeNull();
})->with([
    'parent step' => ['../evil.xml'],
    'parent step inside' => ['word/../../evil.xml'],
    'absolute' => ['/etc/cron.d/evil'],
    'backslashes' => ['word\\..\\..\\evil.xml'],
    'a control character' => ["word/evil\x01.xml"],
    'a current-folder step' => ['word/./evil.xml'],
    'an empty step' => ['word//evil.xml'],
]);

it('takes the usual part names of a real document', function () {
    $docx = upfZip([...upfDocx(),
        '_rels/.rels' => '<Relationships/>',
        'word/_rels/document.xml.rels' => '<Relationships/>',
        'word/media/image1.png' => upfPng(),
        'docProps/core.xml' => '<cp:coreProperties/>',
    ]);

    expect(EvidenceType::detect($docx))->toBe(EvidenceType::DOCX);
});

it('refuses scripts, markup and programs, whatever they start with', function (string $bytes) {
    expect(EvidenceType::detect($bytes))->toBeNull();
})->with([
    'SVG with a script' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="1" height="1"/></svg>'],
    'HTML' => ["<!DOCTYPE html>\n<html><body><script>alert(1)</script></body></html>"],
    'GIF that is also JavaScript' => ["GIF89a=1;alert(1);//\x01\x00\x01\x00\x00\x00\x00;"],
    'PHP' => ["<?php echo 'synthetic'; ?>"],
    'shell script' => ["#!/bin/sh\necho synthetic\n"],
    'Windows program' => ['MZ'.str_repeat("\0", 58).pack('V', 64)."PE\0\0".str_repeat("\0", 200)],
    'Linux program' => ["\x7FELF\x02\x01\x01".str_repeat("\0", 120)],
    'Java archive' => [upfZip(['META-INF/MANIFEST.MF' => "Manifest-Version: 1.0\n", 'Synthetic.class' => "\xCA\xFE\xBA\xBE"])],
]);

it('drops what is hidden after or inside an image from its safe copy', function (string $bytes, string $type, string $hidden) {
    expect(EvidenceType::detect($bytes))->toBe($type)
        ->and($bytes)->toContain($hidden);

    $copy = (new GdMetadataStripper)->safeCopy($bytes, $type);

    expect($copy)->not->toBeNull()
        ->and($copy->bytes)->not->toContain($hidden)
        ->and(array_slice((array) getimagesizefromstring($copy->bytes), 0, 2))->toBe([4, 3]);
})->with([
    'PHP after the end of a JPEG' => fn () => [upfJpeg()."<?php system('synthetic'); ?>", 'image/jpeg', '<?php'],
    'a ZIP after the end of a JPEG' => fn () => [upfJpeg().upfZip(['payload.txt' => 'synthetic']), 'image/jpeg', "PK\x03\x04"],
    'a script in a PNG text chunk' => fn () => [upfPngWithText('<script>alert(1)</script>'), 'image/png', '<script>'],
    'HTML after the end of a PNG' => fn () => [upfPng().'<html><script>alert(1)</script></html>', 'image/png', '<script>'],
]);

it('drops a ZIP hidden after the end of a PDF from its safe copy', function () {
    $bytes = upfPdf().upfZip(['payload.txt' => 'synthetic']);

    expect(EvidenceType::detect($bytes))->toBe('application/pdf');

    $copy = (new QpdfMetadataStripper)->safeCopy($bytes, 'application/pdf');

    expect($copy)->not->toBeNull()
        ->and($copy->bytes)->toStartWith('%PDF-')
        ->and($copy->bytes)->not->toContain("PK\x03\x04")->not->toContain('payload.txt');
});
