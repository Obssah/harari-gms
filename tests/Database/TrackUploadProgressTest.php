<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/*
| A file sent from the case page with its progress shown (screen A12;
| ADR-0021; issue #912). The page's script says so in a header and gets
| the redirect's address back, so the message the redirect leaves is
| still there when the browser opens it. Synthetic files only; the PNG
| comes from TrackEvidenceTest's tevPng().
*/

const UPG_PIN = '583016';

/** Sends a file as the page's script does, or as the page itself. */
function upgSend(UploadedFile $file, bool $script = true): TestResponse
{
    return test()->call('POST', '/en/track/case/'.test()->case.'/evidence', [], [], ['file' => $file], $script ? ['HTTP_X_UPLOAD_PROGRESS' => '1'] : []);
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-track-upload-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => UPG_PIN,
    ])->assertCreated();
    $this->flushHeaders();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => UPG_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
    File::deleteDirectory($this->root);
});

it('marks the file form for the script', function () {
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())
        ->toContain('data-files="add" data-upload data-resumable="'.url('/en/track/case/'.$this->case.'/uploads').'" data-waiting="'.e(__('site.outbox.file_waiting', [], 'en')).'">');
});

it('answers the script with the address, and keeps the message for the page', function () {
    $sent = upgSend(UploadedFile::fake()->createWithContent('photo.png', tevPng()));
    expect((string) $sent->headers->get('Cache-Control'))->toContain('no-store');
    $sent->assertOk()
        ->assertExactJson(['location' => url('/en/track/case').'#files-'.$this->case]);

    $this->get('/en/track/case')->assertOk()
        ->assertSee('<p class="notice notice-ok" role="status" data-files="added">', escape: false);
});

it('keeps a refusal for the page too', function () {
    upgSend(UploadedFile::fake()->createWithContent('notes.exe', "MZ\x90\x00synthetic"))
        ->assertOk()
        ->assertExactJson(['location' => url('/en/track/case').'#files-'.$this->case]);

    $this->get('/en/track/case')->assertOk()
        ->assertSee(__('api.evidence.type', [], 'en'));
});

it('redirects as before when the page sends the form itself', function () {
    upgSend(UploadedFile::fake()->createWithContent('photo.png', tevPng()), script: false)
        ->assertRedirect(url('/en/track/case').'#files-'.$this->case);
});
