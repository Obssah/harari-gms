<?php

use App\Adapters\MetadataStripper\GdMetadataStripper;
use App\Adapters\MetadataStripper\MetadataStrippers;
use App\Adapters\MetadataStripper\OfficeMetadataStripper;
use App\Domain\Evidence\EvidenceType;
use App\Ports\MetadataStripper;

/*
| DOCX and XLSX safe copies without their properties or authors (issue
| #697; threat model TM-6.2; ADR-0011 step 4; Q194). Synthetic files only.
*/

const OMD_NAMES = ['Abebe Kebede', 'abebe.k', 'A.K.', 'Harar Synthetic Trading', 'Synthetic Manager', 'S-1-5-21-1111', 'Kebede Personal Tag'];

/**
 * A zip of $entries, each written with $mtime.
 *
 * @param  array<string, string>  $entries
 */
function omdZip(array $entries, int $mtime = 1765000000): string
{
    $path = tempnam(sys_get_temp_dir(), 'gms-omd');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $body) {
        $zip->addFromString($name, $body);
        $zip->setMtimeName($name, $mtime);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/**
 * @return array<string, array{body: string, mtime: int}>
 */
function omdEntries(string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'gms-omd');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::RDONLY))->toBeTrue();
    $entries = [];
    for ($i = 0; $i < $zip->count(); $i++) {
        $stat = (array) $zip->statIndex($i);
        $entries[(string) $stat['name']] = ['body' => (string) $zip->getFromIndex($i), 'mtime' => (int) $stat['mtime']];
    }
    $zip->close();
    unlink($path);

    return $entries;
}

/** Properties the way Word writes them, at a name the relationships give. */
function omdProperties(string $core = 'docProps/core.xml'): array
{
    return [
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="'.$core.'"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/custom-properties" Target="docProps/custom.xml"/>'
            .'</Relationships>',
        $core => '<?xml version="1.0" encoding="UTF-8"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:creator>Abebe Kebede</dc:creator><cp:lastModifiedBy>abebe.k</cp:lastModifiedBy><dc:title>Kebede Personal Tag</dc:title>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">2026-11-02T08:15:00Z</dcterms:created></cp:coreProperties>',
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            .'<Company>Harar Synthetic Trading</Company><Manager>Synthetic Manager</Manager><Template>C:\Users\abebe.k\Templates\Normal.dotm</Template></Properties>',
        'docProps/custom.xml' => '<?xml version="1.0" encoding="UTF-8"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            .'<property fmtid="{D5CDD505-2E9C-101B-9397-08002B2CF9AE}" pid="2" name="Owner"><vt:lpwstr>S-1-5-21-1111</vt:lpwstr></property></Properties>',
    ];
}

function omdDocx(string $core = 'docProps/core.xml'): string
{
    return omdZip([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
        ...omdProperties($core),
        'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:ins w:id="1" w:author="Abebe Kebede" w:date="2026-11-02T08:20:00Z"><w:r><w:t>The synthetic road was never repaired.</w:t></w:r></w:ins></w:p></w:body></w:document>',
        'word/comments.xml' => '<w:comments xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:comment w:id="0" w:author="Abebe Kebede" w:initials="A.K."><w:p><w:r><w:t>See the photo.</w:t></w:r></w:p></w:comment></w:comments>',
        'word/people.xml' => '<w15:people xmlns:w15="http://schemas.microsoft.com/office/word/2012/wordml"><w15:person w15:author="Abebe Kebede"><w15:presenceInfo w15:providerId="AD" w15:userId="S-1-5-21-1111"/></w15:person></w15:people>',
    ]);
}

function omdXlsx(): string
{
    return omdZip([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
        ...omdProperties(),
        'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Payments" sheetId="1"/></sheets></workbook>',
        'xl/sharedStrings.xml' => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Synthetic fee paid twice</t></si></sst>',
        'xl/comments1.xml' => '<comments xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><authors><author>Abebe Kebede</author></authors><commentList/></comments>',
        'xl/persons/person.xml' => '<personList xmlns="http://schemas.microsoft.com/office/spreadsheetml/2018/threadedcomments"><person displayName="Abebe Kebede" id="{00000000-0000-0000-0000-000000000001}" userId="abebe.k" providerId="AD"/></personList>',
        'xl/tables/table1.xml' => '<table xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" id="1" name="Fees" displayName="Fees" ref="A1:B2"/>',
    ]);
}

it('empties the properties and blanks the authors of a DOCX, and keeps every part and the text', function () {
    $original = omdDocx();
    $copy = (new OfficeMetadataStripper)->safeCopy($original, EvidenceType::DOCX);

    expect($copy)->not->toBeNull()
        ->and($copy->mimeType)->toBe(EvidenceType::DOCX);

    $before = omdEntries($original);
    $after = omdEntries($copy->bytes);
    expect(array_keys($after))->toBe(array_keys($before))
        ->and($after['word/document.xml']['body'])->toContain('<w:t>The synthetic road was never repaired.</w:t>', 'w:author=""', 'w:date="2026-11-02T08:20:00Z"')
        ->and($after['word/comments.xml']['body'])->toContain('w:author="" w:initials=""', '<w:t>See the photo.</w:t>')
        ->and($after['word/people.xml']['body'])->toContain('w15:author=""', 'w15:providerId=""', 'w15:userId=""')
        ->and($after['docProps/core.xml']['body'])->toEndWith('<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"/>')
        ->and($after['_rels/.rels']['body'])->toBe($before['_rels/.rels']['body']);

    foreach ($after as $name => $entry) {
        expect($entry['mtime'])->toBe(OfficeMetadataStripper::FIXED_MTIME, $name);
        foreach (OMD_NAMES as $mark) {
            expect($entry['body'])->not->toContain($mark);
        }
    }
    // The marks were there to find.
    foreach (OMD_NAMES as $mark) {
        expect(implode('', array_column($before, 'body')))->toContain($mark);
    }
});

it('finds the properties where the relationships put them', function () {
    $copy = (new OfficeMetadataStripper)->safeCopy(omdDocx('meta/props-core.xml'), EvidenceType::DOCX);

    expect($copy)->not->toBeNull();
    $after = omdEntries($copy->bytes);
    expect($after)->toHaveKey('meta/props-core.xml')
        ->and($after['meta/props-core.xml']['body'])->not->toContain('Abebe', 'abebe.k', 'Kebede Personal Tag', '2026-11-02');
});

it('blanks a workbook\'s comment authors and people, and keeps its tables\' names', function () {
    $copy = (new OfficeMetadataStripper)->safeCopy(omdXlsx(), EvidenceType::XLSX);

    expect($copy)->not->toBeNull()
        ->and($copy->mimeType)->toBe(EvidenceType::XLSX);
    $after = omdEntries($copy->bytes);
    expect($after['xl/comments1.xml']['body'])->toContain('<authors><author></author></authors>')
        ->and($after['xl/persons/person.xml']['body'])->toContain('displayName=""', 'userId=""', 'providerId=""', 'id="{00000000-0000-0000-0000-000000000001}"')
        ->and($after['xl/tables/table1.xml']['body'])->toContain('name="Fees" displayName="Fees"')
        ->and($after['xl/sharedStrings.xml']['body'])->toContain('Synthetic fee paid twice');
    foreach ($after as $entry) {
        foreach (OMD_NAMES as $mark) {
            expect($entry['body'])->not->toContain($mark);
        }
    }
});

it('makes no copy of what is not an Office package it can read, or one too large unpacked', function () {
    $stripper = new OfficeMetadataStripper;
    $bomb = omdZip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => str_repeat('0', OfficeMetadataStripper::MAX_UNPACKED_BYTES + 1)]);
    $many = omdZip(array_fill_keys(array_map(fn (int $i): string => "word/part{$i}.xml", range(1, OfficeMetadataStripper::MAX_ENTRIES + 1)), '<x/>'));

    expect(strlen($bomb))->toBeLessThan(1024 * 1024)
        ->and($stripper->safeCopy($bomb, EvidenceType::DOCX))->toBeNull()
        ->and($stripper->safeCopy($many, EvidenceType::DOCX))->toBeNull()
        ->and($stripper->safeCopy('not a zip at all', EvidenceType::DOCX))->toBeNull()
        ->and($stripper->safeCopy(omdDocx(), 'application/pdf'))->toBeNull()
        ->and($stripper->safeCopy(omdDocx(), 'image/png'))->toBeNull()
        ->and(glob(sys_get_temp_dir().'/gms-office-*') ?: [])->toBe([]);
});

it('is what the worker uses, after the image stripper', function () {
    $stripper = app(MetadataStripper::class);

    expect($stripper)->toBeInstanceOf(MetadataStrippers::class)
        ->and($stripper->safeCopy(omdXlsx(), EvidenceType::XLSX)?->mimeType)->toBe(EvidenceType::XLSX)
        ->and($stripper->safeCopy(omdDocx(), 'application/pdf'))->toBeNull()
        ->and((new MetadataStrippers(new GdMetadataStripper))->safeCopy(omdDocx(), EvidenceType::DOCX))->toBeNull();
});
