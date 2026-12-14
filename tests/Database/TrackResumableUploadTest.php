<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/*
| A file sent from the case page in parts (screen A12; ADR-0021; issue
| #926; Q269), by the tus 1.0.0 core protocol and its creation extension,
| then added to the case by the form with the upload's id. Synthetic files
| only; the PNG comes from TrackEvidenceTest's tevPng().
*/

const RSU_PIN = '640275';

/** @param array<string, string> $headers */
function rsuCall(string $method, string $uri, array $headers = [], ?string $body = null): TestResponse
{
    $server = ['HTTP_TUS_RESUMABLE' => '1.0.0'];
    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
    }

    return test()->call($method, $uri, [], [], [], $server, $body);
}

function rsuStart(int $length, string $name = 'photo.png'): TestResponse
{
    return rsuCall('POST', '/en/track/case/'.test()->case.'/uploads', ['Upload-Length' => (string) $length, 'Upload-Metadata' => 'filename '.base64_encode($name)]);
}

function rsuPart(string $address, int $at, string $bytes): TestResponse
{
    return rsuCall('PATCH', $address, ['Content-Type' => 'application/offset+octet-stream', 'Upload-Offset' => (string) $at], $bytes);
}

/** The form, as the page's script sends it once every part is in. */
function rsuFinish(string $address): TestResponse
{
    return test()->call('POST', '/en/track/case/'.test()->case.'/evidence', ['upload' => basename($address)], [], [], ['HTTP_X_UPLOAD_PROGRESS' => '1']);
}

/** @return array{uploads: int, parts: int, items: int} */
function rsuCounts(): array
{
    DB::statement('RESET ROLE');
    $counts = [
        'uploads' => (int) DB::scalar('SELECT count(*) FROM evidence.partial_uploads'),
        'parts' => (int) DB::scalar('SELECT count(*) FROM evidence.partial_upload_parts'),
        'items' => (int) DB::scalar('SELECT count(*) FROM evidence.evidence_items WHERE case_id = ?', [test()->case]),
    ];
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $counts;
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-track-resumable-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => RSU_PIN,
    ])->assertCreated();
    $this->flushHeaders();

    $this->case = (string) $filed->json('case_id');
    $this->receipt = (string) $filed->json('receipt');
    $this->post('/en/track', ['receipt' => $this->receipt, 'pin' => RSU_PIN])->assertRedirect('/en/track/case');
    $this->png = tevPng();
});

afterEach(function () {
    DB::rollBack();
    File::deleteDirectory($this->root);
});

it('names the address for a file in parts on the case page', function () {
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())
        ->toContain('data-resumable="'.url('/en/track/case/'.$this->case.'/uploads').'"');
});

it('takes a file in parts and adds it to the case with the form', function () {
    $started = rsuStart(strlen($this->png))->assertCreated()
        ->assertHeader('Tus-Resumable', '1.0.0');
    $address = (string) $started->headers->get('Location');
    expect($address)->toStartWith(url('/en/track/case/'.$this->case.'/uploads/'))
        ->and((string) $started->headers->get('Cache-Control'))->toContain('no-store');

    rsuCall('HEAD', $address)->assertOk()->assertHeader('Upload-Offset', '0')->assertHeader('Upload-Length', (string) strlen($this->png));
    rsuPart($address, 0, substr($this->png, 0, 20))->assertNoContent()->assertHeader('Upload-Offset', '20');
    rsuCall('HEAD', $address)->assertOk()->assertHeader('Upload-Offset', '20');
    rsuPart($address, 20, substr($this->png, 20))->assertNoContent()->assertHeader('Upload-Offset', (string) strlen($this->png));

    rsuFinish($address)->assertOk()
        ->assertExactJson(['location' => url('/en/track/case').'#files-'.$this->case]);
    $this->get('/en/track/case')->assertOk()
        ->assertSee('<p class="notice notice-ok" role="status" data-files="added">', escape: false);

    expect(rsuCounts())->toBe(['uploads' => 0, 'parts' => 0, 'items' => 1]);
    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT encode(sha256, 'hex') FROM evidence.evidence_items WHERE case_id = ?", [$this->case]))
        ->toBe(hash('sha256', $this->png));
    DB::statement('SET LOCAL ROLE gms_citizen');

    // Once taken, the upload is gone.
    rsuCall('HEAD', $address)->assertNotFound();
});

it('keeps each part sealed, never the bytes or the name in the clear', function () {
    $address = (string) rsuStart(strlen($this->png), 'secret-name.png')->assertCreated()->headers->get('Location');
    rsuPart($address, 0, $this->png)->assertNoContent();

    DB::statement('RESET ROLE');
    $sealed = (string) DB::scalar('SELECT sealed FROM evidence.partial_upload_parts');
    $name = (string) DB::scalar('SELECT filename_enc FROM evidence.partial_uploads');
    DB::statement('SET LOCAL ROLE gms_citizen');

    expect($sealed)->toStartWith('p2v1.')->not->toContain(base64_encode($this->png))
        ->and($name)->toStartWith('p2v1.')->not->toContain('secret-name');
});

it('takes a part only where the upload has reached, and never past its end', function () {
    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');

    rsuPart($address, 5, substr($this->png, 5, 10))->assertStatus(409);
    rsuPart($address, 0, $this->png.'extra')->assertStatus(400);
    rsuPart($address, 0, substr($this->png, 0, 10))->assertNoContent();
    rsuPart($address, 0, substr($this->png, 0, 10))->assertStatus(409);
    rsuCall('HEAD', $address)->assertHeader('Upload-Offset', '10');
});

it('answers only requests in the protocol', function () {
    $this->call('POST', '/en/track/case/'.$this->case.'/uploads', [], [], [], ['HTTP_UPLOAD_LENGTH' => '10'])->assertStatus(412);
    rsuCall('POST', '/en/track/case/'.$this->case.'/uploads', ['Upload-Length' => '10'])->assertStatus(400);
    rsuCall('POST', '/en/track/case/'.$this->case.'/uploads', ['Upload-Length' => '-1', 'Upload-Metadata' => 'filename '.base64_encode('a.png')])->assertStatus(400);
    rsuStart(5 * 1024 * 1024 + 1)->assertStatus(413);

    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    rsuCall('PATCH', $address, ['Content-Type' => 'application/octet-stream', 'Upload-Offset' => '0'], $this->png)->assertStatus(415);
    rsuCall('PATCH', $address, ['Content-Type' => 'application/offset+octet-stream'], $this->png)->assertStatus(400);
    expect(rsuCounts()['parts'])->toBe(0);
});

it('lets no other proof see or finish an upload', function () {
    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    rsuPart($address, 0, $this->png)->assertNoContent();

    // As if another proof had started it.
    DB::statement('RESET ROLE');
    DB::update("UPDATE evidence.partial_uploads SET proof_sha256 = sha256('another proof'::bytea)");
    DB::statement('SET LOCAL ROLE gms_citizen');

    rsuCall('HEAD', $address)->assertNotFound();
    rsuPart($address, strlen($this->png), 'x')->assertNotFound();
    rsuFinish($address)->assertOk();
    $this->get('/en/track/case')->assertOk()->assertSee(__('track.files.failed', [], 'en'));
    expect(rsuCounts())->toBe(['uploads' => 1, 'parts' => 1, 'items' => 0]);

    expect(fn () => DB::transaction(fn () => DB::select('SELECT * FROM citizen.upload_received(?::uuid, ?::uuid, ?)', [basename($address), $this->case, 'not-the-proof'])))
        ->toThrow(QueryException::class, 'P0002');
});

it('does not add a file before every part is in', function () {
    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    rsuPart($address, 0, substr($this->png, 0, 10))->assertNoContent();

    rsuFinish($address)->assertOk();
    $this->get('/en/track/case')->assertOk()->assertSee(__('track.files.failed', [], 'en'));
    expect(rsuCounts())->toBe(['uploads' => 1, 'parts' => 1, 'items' => 0]);
});

it('keeps an upload no longer than a proof lives', function () {
    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    rsuPart($address, 0, $this->png)->assertNoContent();

    DB::statement('RESET ROLE');
    DB::update("UPDATE evidence.partial_uploads SET started_at = started_at - interval '16 minutes'");
    DB::statement('SET LOCAL ROLE gms_citizen');

    rsuCall('HEAD', $address)->assertNotFound();
    rsuFinish($address)->assertOk();
    expect(rsuCounts()['items'])->toBe(0);

    // The next start drops it.
    rsuStart(strlen($this->png))->assertCreated();
    expect(rsuCounts())->toBe(['uploads' => 1, 'parts' => 0, 'items' => 0]);
});

it('keeps at most three uploads for one proof, the newest', function () {
    $first = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    foreach (range(1, 3) as $ignored) {
        rsuStart(strlen($this->png))->assertCreated();
    }

    expect(rsuCounts()['uploads'])->toBe(3);
    rsuCall('HEAD', $first)->assertNotFound();
});

it('starts no upload for a case that holds the most files a filer may add', function () {
    foreach (range(1, 3) as $ignored) {
        $this->call('POST', '/en/track/case/'.$this->case.'/evidence', [], [], ['file' => UploadedFile::fake()->createWithContent('photo.png', $this->png)])
            ->assertRedirect();
    }

    rsuStart(strlen($this->png))->assertStatus(409);
    expect(rsuCounts()['uploads'])->toBe(0);
});

it('answers nothing without the case proof in the session', function () {
    $address = (string) rsuStart(strlen($this->png))->assertCreated()->headers->get('Location');
    $this->post('/en/track/leave')->assertRedirect();

    rsuStart(strlen($this->png))->assertNotFound();
    rsuCall('HEAD', $address)->assertNotFound();
    rsuPart($address, 0, $this->png)->assertNotFound();
});

it('lets only the citizen role use the upload functions', function () {
    DB::statement('RESET ROLE');
    $privileges = [];
    foreach (['citizen.start_upload(uuid, text, text, integer)', 'citizen.upload_received(uuid, uuid, text)', 'citizen.add_upload_part(uuid, uuid, text, integer, integer, text)', 'citizen.take_upload(uuid, uuid, text)', 'citizen.own_upload(uuid, uuid, text, boolean)'] as $function) {
        $privileges[$function] = array_map(
            fn (string $role): bool => (bool) DB::scalar('SELECT has_function_privilege(?, ?, \'EXECUTE\')', [$role, $function]),
            ['public', 'gms_staff', 'gms_worker', 'gms_citizen'],
        );
    }
    $tables = array_map(
        fn (string $table): array => [
            (bool) DB::scalar('SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]),
            (bool) DB::scalar("SELECT has_table_privilege('gms_citizen', ?, 'SELECT')", [$table]),
        ],
        ['evidence.partial_uploads', 'evidence.partial_upload_parts'],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');

    expect($privileges)->toBe([
        'citizen.start_upload(uuid, text, text, integer)' => [false, false, false, true],
        'citizen.upload_received(uuid, uuid, text)' => [false, false, false, true],
        'citizen.add_upload_part(uuid, uuid, text, integer, integer, text)' => [false, false, false, true],
        'citizen.take_upload(uuid, uuid, text)' => [false, false, false, true],
        'citizen.own_upload(uuid, uuid, text, boolean)' => [false, false, false, false],
    ])->and($tables)->toBe([[true, false], [true, false]]);
});
