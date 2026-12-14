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
| Adding a file to the case on the citizen site (screen A12; issue #868;
| Q249), with the proof the session holds. The rules are the API's; the
| page shows only how many files the filer added. Synthetic files only.
*/

const TEV_PIN = '492107';

/** A 2×2 PNG, drawn here rather than kept as an encoded string. */
function tevPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** Sends a file from the case page. */
function tevSend(?UploadedFile $file, ?string $case = null): TestResponse
{
    return test()->call('POST', '/en/track/case/'.($case ?? test()->case).'/evidence', [], [], $file === null ? [] : ['file' => $file]);
}

/** The case page, once the redirect back from the form lands on it. */
function tevPage(TestResponse $sent): string
{
    $sent->assertRedirect(url('/en/track/case').'#files-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

/** The files stored for the case, read as the owner. */
function tevStored(): int
{
    DB::statement('RESET ROLE');
    $count = (int) DB::scalar('SELECT count(*) FROM evidence.evidence_items WHERE case_id = ?', [test()->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $count;
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-track-evidence-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TEV_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TEV_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
    File::deleteDirectory($this->root);
});

it('offers a file form with the limits and how many files were added', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<div class="files" id="files-'.$this->case.'" data-case="files">')
        ->and($html)->toContain('<p data-files="count">'.e(__('track.files.count', ['added' => 0, 'cap' => 3], 'en')).'</p>')
        ->and($html)->toContain('enctype="multipart/form-data" action="'.url('/en/track/case/'.$this->case.'/evidence').'"')
        ->and($html)->toContain('<input id="file-'.$this->case.'" type="file" name="file" required')
        ->and($html)->toContain(e(__('track.files.hint', ['mb' => 5, 'cap' => 3], 'en')))
        ->and($html)->toContain('data-files="photos"');
});

it('adds a file into quarantine, queues its scan and counts it', function () {
    $html = tevPage(tevSend(UploadedFile::fake()->createWithContent('notice.png', tevPng())));

    expect($html)->toContain('data-files="added"')
        ->and($html)->toContain(e(__('track.files.count', ['added' => 1, 'cap' => 3], 'en')))
        ->and(tevStored())->toBe(1);
    Bus::assertDispatched(ScanEvidenceJob::class);
});

it('never shows the name or type of a file it took', function () {
    $html = tevPage(tevSend(UploadedFile::fake()->createWithContent('Synthetic Abebe notice.png', tevPng())));

    expect($html)->not->toContain('Synthetic Abebe')
        ->and($html)->not->toContain('image/png');
});

it('refuses a file and says why next to the field', function (Closure $file, string $key) {
    $html = tevPage(tevSend($file()));

    expect($html)->toContain('<p class="error" id="file-'.$this->case.'-error" role="alert">'.e(__($key, [], 'en')).'</p>')
        ->and($html)->toContain('aria-invalid="true"')
        ->and(tevStored())->toBe(0);
})->with([
    'none chosen' => [fn () => null, 'track.files.choose'],
    'over 5 MB' => [fn () => UploadedFile::fake()->create('large.pdf', 5 * 1024 + 1), 'api.evidence.too_large'],
    'over what PHP takes' => [fn () => new UploadedFile(__FILE__, 'large.pdf', null, UPLOAD_ERR_INI_SIZE, true), 'api.evidence.too_large'],
    'cut off' => [fn () => new UploadedFile(__FILE__, 'notice.pdf', null, UPLOAD_ERR_PARTIAL, true), 'track.files.failed'],
    'a type it does not take' => [fn () => UploadedFile::fake()->createWithContent('run.exe', "MZ\x90\x00synthetic"), 'api.evidence.type'],
    'a page dressed as a photo' => [fn () => UploadedFile::fake()->createWithContent('photo.png', '<html><script>alert(1)</script></html>'), 'api.evidence.type'],
]);

it('stops offering the form once the case holds the most files', function () {
    for ($i = 0; $i < 3; $i++) {
        tevSend(UploadedFile::fake()->createWithContent("notice-{$i}.png", tevPng()));
    }
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain(e(__('track.files.count', ['added' => 3, 'cap' => 3], 'en')))
        ->and($html)->toContain('<p class="hint" data-files="full">'.e(__('api.evidence.too_many', [], 'en')).'</p>')
        ->and($html)->not->toContain('data-files="add"')
        ->and(tevStored())->toBe(3);
});

it('says so when the case is full though the form was still open', function () {
    for ($i = 0; $i < 3; $i++) {
        tevSend(UploadedFile::fake()->createWithContent("notice-{$i}.png", tevPng()));
    }
    // A form from an older page, sent after the third file.
    DB::beginTransaction();
    $html = tevPage(tevSend(UploadedFile::fake()->createWithContent('notice-4.png', tevPng())));
    DB::rollBack();

    expect($html)->toContain('<p class="notice notice-warn" role="alert" data-files="error">'.e(__('api.evidence.too_many', [], 'en')).'</p>');
});

it('takes no file for a closed case, and says so', function () {
    $this->post('/en/track/case/'.$this->case.'/withdraw', ['confirm' => '1']);
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain('<p class="hint" data-files="closed">'.e(__('track.files.closed', [], 'en')).'</p>')
        ->and($html)->not->toContain('data-files="add"');

    DB::beginTransaction();
    $html = tevPage(tevSend(UploadedFile::fake()->createWithContent('notice.png', tevPng())));
    DB::rollBack();

    expect($html)->toContain('data-files="error">'.e(__('track.files.closed', [], 'en')).'</p>')
        ->and(tevStored())->toBe(0);
});

it('says when today\'s files for all citizens are in', function () {
    DB::statement('RESET ROLE');
    DB::unprepared('CREATE OR REPLACE FUNCTION evidence.citizen_daily_bytes() RETURNS bigint LANGUAGE sql IMMUTABLE AS $$ SELECT 10::bigint $$');
    DB::statement('SET LOCAL ROLE gms_citizen');

    DB::beginTransaction();
    $html = tevPage(tevSend(UploadedFile::fake()->createWithContent('notice.png', tevPng())));
    DB::rollBack();

    expect($html)->toContain(e(__('api.evidence.quota', [], 'en')));
});

it('takes nothing for a case this session has not opened', function () {
    $other = '00000000-0000-7000-8000-00000000f0f0';

    tevSend(UploadedFile::fake()->createWithContent('notice.png', tevPng()), $other)
        ->assertRedirect(url('/en/track/case'));
    expect(tevStored())->toBe(0);
});

it('counts only with the case\'s proof, and only the citizen role may ask', function () {
    expect(fn () => DB::transaction(fn () => DB::select('SELECT * FROM citizen.case_files(?::uuid, ?)', [$this->case, 'not-the-proof'])))
        ->toThrow(QueryException::class, 'P0002');

    DB::statement('RESET ROLE');
    $privileges = array_map(
        fn (string $role): bool => (bool) DB::scalar("SELECT has_function_privilege(?, 'citizen.case_files(uuid, text)', 'EXECUTE')", [$role]),
        ['public', 'gms_staff', 'gms_worker', 'gms_citizen'],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');

    expect($privileges)->toBe([false, false, false, true]);
});
