<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Adapters\KeyManager\LocalKeyManager;
use App\Adapters\MalwareScanner\ClamdScanner;
use App\Adapters\MetadataStripper\GdMetadataStripper;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\ScannerUnavailable;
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

it('re-encodes images without their metadata', function () {
    $image = imagecreatetruecolor(4, 3);
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = (string) ob_get_clean();
    $marker = 'GPS-SYNTHETIC 9.3125N 42.1199E';
    $exif = "Exif\0\0".$marker;
    $tagged = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

    $copy = (new GdMetadataStripper)->safeCopy($tagged, 'image/jpeg');

    expect($tagged)->toContain($marker)
        ->and($copy)->not->toBeNull()
        ->and($copy->mimeType)->toBe('image/jpeg')
        ->and($copy->bytes)->not->toContain($marker)->not->toContain('Exif')
        ->and(array_slice((array) getimagesizefromstring($copy->bytes), 0, 2))->toBe([4, 3]);
});

it('makes no safe copy of other types, broken images or decompression bombs', function (string $bytes, string $type) {
    expect((new GdMetadataStripper)->safeCopy($bytes, $type))->toBeNull();
})->with([
    'pdf' => ["%PDF-1.4\n%%EOF\n", 'application/pdf'],
    'broken jpeg' => ["\xFF\xD8\xFF\xE0garbage", 'image/jpeg'],
    'bomb' => [base64_decode('iVBORw0KGgoAAAANSUhEUgAAJxAAACcQCAAAAABH1oKKAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='), 'image/png'],
]);

it('speaks clamd INSTREAM', function () {
    $request = ClamdScanner::request(str_repeat('a', 65536 + 3));

    expect(substr($request, 0, 10))->toBe("zINSTREAM\0")
        ->and(unpack('N', substr($request, 10, 4))[1])->toBe(65536)
        ->and(unpack('N', substr($request, 10 + 4 + 65536, 4))[1])->toBe(3)
        ->and(substr($request, -4))->toBe("\0\0\0\0")
        ->and(ClamdScanner::request(''))->toBe("zINSTREAM\0\0\0\0\0")
        ->and(ClamdScanner::verdict("stream: OK\0")->clean)->toBeTrue()
        ->and(ClamdScanner::verdict("stream: Win.Test.EICAR_HDB-1 FOUND\0")->finding)->toBe('Win.Test.EICAR_HDB-1')
        ->and(fn () => ClamdScanner::verdict("INSTREAM size limit exceeded. ERROR\0"))->toThrow(ScannerUnavailable::class)
        ->and(fn () => (new ClamdScanner('unix:///nonexistent/clamd.ctl', 1))->scan('x'))->toThrow(ScannerUnavailable::class);
});

it('talks to a clamd-like server over a socket', function () {
    $dir = sys_get_temp_dir().'/gms-clamd-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $socket = "{$dir}/clamd.ctl";
    $server = <<<'PHP'
        $s = stream_socket_server('unix://'.$argv[1]);
        fwrite(STDOUT, "ready\n");
        $c = stream_socket_accept($s, 10);
        $in = fread($c, 10);
        $body = '';
        while (true) {
            $len = unpack('N', stream_get_contents($c, 4))[1];
            if ($len === 0) break;
            $body .= stream_get_contents($c, $len);
        }
        fwrite($c, str_contains($body, 'MARKER') ? "stream: Synthetic.Marker FOUND\0" : "stream: OK\0");
        fclose($c);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $server, $socket], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);

    expect((new ClamdScanner("unix://{$socket}", 5))->scan(str_repeat('x', 70000).'MARKER'))
        ->finding->toBe('Synthetic.Marker');

    proc_close($process);
    exec('rm -rf '.escapeshellarg($dir));
});
