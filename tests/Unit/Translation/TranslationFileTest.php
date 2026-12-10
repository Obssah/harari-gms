<?php

use App\Support\Translation\TranslationFile;
use App\Support\Translation\TranslationFileException;

/*
| The translator kit on disk (issue #94; i18n.md §4.2). Ported cases from
| harari-pp-portal@6af9413 tests/Feature/Localization/TranslationImportTest.php
| (round trips, non-UTF-8, missing columns), plus XLIFF, formula escaping
| and the size limits.
*/

function kitRows(): array
{
    return [
        ['id' => 'test.greeting', 'en' => 'Hello', 'reference' => 'ሰላም', 'text' => 'ሰላም ናሙና', 'state' => 'needs-review-translation', 'note' => ''],
        ['id' => 'test.days#one', 'en' => ':count day left', 'reference' => '', 'text' => '', 'state' => 'new', 'note' => ''],
        ['id' => 'test.days#other', 'en' => ':count days left', 'reference' => '', 'text' => "two\nlines & <markup>", 'state' => 'final', 'note' => 'The English changed after this was translated.'],
        ['id' => 'test.formula', 'en' => '=1+1', 'reference' => '', 'text' => '-1 :count', 'state' => 'translated', 'note' => ''],
    ];
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/gms-kit-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function () {
    array_map('unlink', glob("{$this->dir}/*") ?: []);
    rmdir($this->dir);
});

it('round-trips every format without losing or changing a text', function (string $format) {
    $path = "{$this->dir}/kit.".TranslationFile::FORMATS[$format];
    $file = new TranslationFile;
    $file->write($path, $format, 'har', kitRows());

    expect($file->read($path, $format, 'har'))->toBe(array_column(kitRows(), 'text', 'id'));
})->with(['xliff', 'xlsx', 'csv', 'json']);

it('writes XLIFF 1.2 in the layout of the Gate D kit', function () {
    $path = "{$this->dir}/har.xlf";
    (new TranslationFile)->write($path, 'xliff', 'har', kitRows());
    $xml = (string) file_get_contents($path);

    expect($xml)->toContain('<xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">')
        ->toContain('<file source-language="en" target-language="har" datatype="plaintext" original="gms-ui">')
        ->toContain('<trans-unit id="test.greeting">')
        ->toContain('<target state="needs-review-translation">ሰላም ናሙና</target>')
        ->toContain('<note from="reference-am">ሰላም</note>')
        ->toContain('two'."\n".'lines &amp; &lt;markup&gt;');
});

it('reads the Gate D kit itself', function () {
    $values = (new TranslationFile)->read(base_path('docs/13-ux-design/translations/har.xlf'), 'xliff', 'har');

    expect($values)->toHaveKey('brand.system')
        ->and($values['brand.region'])->toBe('ሐረሪ ክልል');
});

it('escapes formula prefixes in csv and xlsx, and reads them back as written', function () {
    $file = new TranslationFile;
    $file->write("{$this->dir}/kit.csv", 'csv', 'am', kitRows());
    $csv = (string) file_get_contents("{$this->dir}/kit.csv");

    expect($csv)->toStartWith("\u{FEFF}key,en,reference_am,am,state,note\n")
        ->toContain("test.formula,'=1+1,,\"'-1 :count\",translated,")
        ->and(TranslationFile::escapeCell('@SUM(A1)'))->toBe("'@SUM(A1)")
        ->and(TranslationFile::escapeCell('ሰላም'))->toBe('ሰላም')
        ->and(TranslationFile::unescapeCell("'=1"))->toBe('=1')
        ->and(TranslationFile::unescapeCell("'quoted'"))->toBe("'quoted'");
});

it('refuses XLIFF with a DOCTYPE or entities, so nothing external is read', function () {
    $path = "{$this->dir}/evil.xlf";
    file_put_contents($path, '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2"><file><body><trans-unit id="a"><source>A</source><target>&e;</target></trans-unit></body></file></xliff>');

    expect(fn () => (new TranslationFile)->read($path, 'xliff', 'har'))->toThrow(TranslationFileException::class, 'unreadable');
});

it('refuses broken files, files that are not UTF-8, and sheets without the locale column', function () {
    $file = new TranslationFile;

    file_put_contents("{$this->dir}/broken.xlf", '<xliff><unclosed>');
    file_put_contents("{$this->dir}/legacy.csv", "key,am\ntest.greeting,".mb_convert_encoding('Café', 'Windows-1252', 'UTF-8')."\n");
    file_put_contents("{$this->dir}/other.csv", "key,om\ntest.greeting,Akkam\n");
    file_put_contents("{$this->dir}/list.json", '["a", "b"]');

    expect(fn () => $file->read("{$this->dir}/broken.xlf", 'xliff', 'am'))->toThrow(TranslationFileException::class, 'unreadable')
        ->and(fn () => $file->read("{$this->dir}/legacy.csv", 'csv', 'am'))->toThrow(TranslationFileException::class, 'encoding')
        ->and(fn () => $file->read("{$this->dir}/other.csv", 'csv', 'am'))->toThrow(TranslationFileException::class, 'columns')
        ->and($file->read("{$this->dir}/list.json", 'json', 'am'))->toBe([])
        ->and(fn () => $file->read("{$this->dir}/legacy.csv", 'pdf', 'am'))->toThrow(TranslationFileException::class, 'format');
});

it('refuses a file over the size limit and an xlsx that unpacks too large', function () {
    $file = new TranslationFile;

    $big = "{$this->dir}/big.json";
    file_put_contents($big, str_repeat(' ', TranslationFile::MAX_BYTES + 1));
    expect(fn () => $file->read($big, 'json', 'am'))->toThrow(TranslationFileException::class, 'size');

    $bomb = "{$this->dir}/bomb.xlsx";
    $zip = new ZipArchive;
    $zip->open($bomb, ZipArchive::CREATE);
    $zip->addFromString('xl/padding.bin', str_repeat("\0", TranslationFile::MAX_UNPACKED_BYTES + 1));
    $zip->close();
    expect(filesize($bomb))->toBeLessThan(TranslationFile::MAX_BYTES)
        ->and(fn () => $file->read($bomb, 'xlsx', 'am'))->toThrow(TranslationFileException::class, 'size');
});

it('knows a format by its file name', function () {
    expect(TranslationFile::formatOf('har.xlf'))->toBe('xliff')
        ->and(TranslationFile::formatOf('HAR.XLIFF'))->toBe('xliff')
        ->and(TranslationFile::formatOf('kit.xlsx'))->toBe('xlsx')
        ->and(TranslationFile::formatOf('kit.csv'))->toBe('csv')
        ->and(TranslationFile::formatOf('kit.json'))->toBe('json')
        ->and(TranslationFile::formatOf('kit.pdf'))->toBeNull()
        ->and(TranslationFile::formatOf('kit'))->toBeNull();
});
