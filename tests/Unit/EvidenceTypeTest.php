<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Adapters\KeyManager\LocalKeyManager;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\StorageArea;
use App\Support\Crypto\ObjectCipher;

/*
| The evidence allow-list, the object cipher and the filesystem store
| (issue #70). Synthetic bytes only.
*/

/** @param  array<string, string>  $entries */
function evZip(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'gms-zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

it('accepts the allow-listed types by their bytes', function (string $bytes, string $type) {
    expect(EvidenceType::detect($bytes))->toBe($type);
})->with([
    'png' => [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='), 'image/png'],
    'jpeg' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9", 'image/jpeg'],
    'pdf' => ["%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'application/pdf'],
    'm4a' => ["\x00\x00\x00\x18ftypM4A \x00\x00\x02\x00M4A isom".str_repeat("\0", 16), 'audio/mp4'],
    'docx' => [evZip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']), EvidenceType::DOCX],
    'xlsx' => [evZip(['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>']), EvidenceType::XLSX],
]);

it('refuses other ZIPs, macro documents and broken archives', function (string $bytes) {
    expect(EvidenceType::detect($bytes))->toBeNull();
})->with([
    'plain zip' => evZip(['notes.txt' => 'synthetic']),
    'docm' => evZip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>', 'word/vbaProject.bin' => 'x']),
    'truncated' => substr(evZip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']), 0, -30),
]);

it('lists exactly the types the database accepts', function () {
    expect(EvidenceType::allowed())->toHaveCount(11);
});

it('cleans file names', function (string $given, string $kept) {
    expect(EvidenceLimits::cleanFilename($given))->toBe($kept);
})->with([
    ['C:\\Users\\x\\photo.jpg', 'photo.jpg'],
    ['../../etc/passwd', 'passwd'],
    ["inv\u{202E}fdp.exe", 'invfdp.exe'],
    ["a\x00b\nc.png", 'abc.png'],
    ['..', 'file'],
    ['', 'file'],
    ['ሐረሪ ፎቶ.png', 'ሐረሪ ፎቶ.png'],
]);

it('binds each object to its key and data key', function () {
    $cipher = new ObjectCipher(new LocalKeyManager(str_repeat('k', 32)));
    $key = str_repeat('a', 64);
    $sealed = $cipher->encrypt('synthetic evidence', $key);

    expect($cipher->decrypt($sealed['ciphertext'], $sealed['wrapped_dek'], $key))->toBe('synthetic evidence')
        ->and($sealed['ciphertext'])->toStartWith('gev1')->not->toContain('synthetic')
        ->and(fn () => $cipher->decrypt($sealed['ciphertext'], $sealed['wrapped_dek'], str_repeat('b', 64)))->toThrow(EvidenceTampered::class)
        ->and(fn () => $cipher->decrypt($sealed['ciphertext'], $cipher->encrypt('x', $key)['wrapped_dek'], $key))->toThrow(EvidenceTampered::class)
        ->and(fn () => $cipher->decrypt($sealed['ciphertext'], 'local:v1:AAAA', $key))->toThrow(EvidenceTampered::class)
        ->and(fn () => $cipher->decrypt('gev1', $sealed['wrapped_dek'], $key))->toThrow(EvidenceTampered::class);
});

it('stores, moves and deletes objects by key only', function () {
    $root = sys_get_temp_dir().'/gms-store-'.bin2hex(random_bytes(6));
    $store = new FilesystemEvidenceStore($root);
    $key = bin2hex(random_bytes(32));

    $store->put(StorageArea::Quarantine, $key, 'ciphertext');
    $store->move(StorageArea::Quarantine, StorageArea::Evidence, $key);
    $store->move(StorageArea::Quarantine, StorageArea::Evidence, $key);

    expect($store->get(StorageArea::Evidence, $key))->toBe('ciphertext')
        ->and(fileperms("{$root}/evidence/".substr($key, 0, 2).'/'.substr($key, 2, 2)."/{$key}") & 0777)->toBe(0600)
        ->and(fn () => $store->get(StorageArea::Quarantine, $key))->toThrow(EvidenceMissing::class)
        ->and(fn () => $store->put(StorageArea::Evidence, '../../x', 'y'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->move(StorageArea::Quarantine, StorageArea::Evidence, str_repeat('c', 64)))->toThrow(EvidenceMissing::class);

    $store->delete(StorageArea::Evidence, $key);
    expect($store->has(StorageArea::Evidence, $key))->toBeFalse();
    exec('rm -rf '.escapeshellarg($root));
});
