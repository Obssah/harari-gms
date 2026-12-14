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
| Recording a voice note on the case page (screen A16; ADR-0038 part b;
| issue #971; Q286). The form shows only while the D13 flag
| intake.voice_notes is on; it warns that a voice can identify the filer
| and takes nothing without the tick. A11 only says where to add one.
| Synthetic audio only: an Ogg page with an Opus header.
*/

const VRC_PIN = '640318';

function vrcOgg(): string
{
    return (string) base64_decode('T2dnUwACAAAAAAAAAAABAAAAAAAAAAAAAAABE09wdXNIZWFkAQE4AYC7AAAAAAA=', true);
}

/** Turns intake.voice_notes on as an administrator would, then goes back to gms_citizen. */
function vrcFlagOn(): void
{
    DB::statement('RESET ROLE');
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'intake.voice_notes'",
        [test()->staff('Administrator Vrc')],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');
}

/** Sends the voice note form from the case page. */
function vrcSend(array $fields): TestResponse
{
    return test()->call('POST', '/en/track/case/'.test()->case.'/evidence', ['kind' => 'voice_note'] + $fields, [], [
        'file' => UploadedFile::fake()->createWithContent('voice-note.ogg', vrcOgg()),
    ]);
}

/** The kinds of the items stored for the case, read as the owner. */
function vrcKinds(): array
{
    DB::statement('RESET ROLE');
    $kinds = DB::table('evidence.evidence_items')->where('case_id', test()->case)->pluck('kind')->all();
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $kinds;
}

function vrcPage(): string
{
    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-voice-recorder-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a clinic closed on a weekday.',
        'description_language' => 'en',
        'pin' => VRC_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => VRC_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
    File::deleteDirectory($this->root);
});

it('offers no voice note while the flag is off, on the case page or at A11', function () {
    expect(vrcPage())->not->toContain('data-files="voice"')
        ->and(vrcPage())->not->toContain('data-recorder');

    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    expect((string) $this->get('/en/file/online/what')->assertOk()->getContent())->not->toContain('data-filing="voice-later"');
});

it('offers the form with the warning, the tick and a hidden recorder once the flag is on', function () {
    vrcFlagOn();
    $html = vrcPage();

    expect($html)->toContain('data-files="voice"')
        ->and($html)->toContain('<input type="hidden" name="kind" value="voice_note">')
        ->and($html)->toContain('<p class="notice notice-warn" data-voice="warning">'.e(__('track.voice.warning', [], 'en')).'</p>')
        ->and($html)->toContain('<input type="checkbox" name="understood" value="1" required data-voice="understood">')
        ->and($html)->toContain('<div class="recorder" hidden data-recorder data-seconds="300"')
        ->and($html)->toContain('<input id="voice-'.$this->case.'-file" type="file" name="file" accept="audio/*" required')
        ->and($html)->toContain(e(__('track.voice.hint', ['minutes' => 5, 'mb' => 5], 'en')));
});

it('says at A11 where a voice note goes once the flag is on', function () {
    vrcFlagOn();
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');

    expect((string) $this->get('/en/file/online/what')->assertOk()->getContent())
        ->toContain('<p class="hint" data-filing="voice-later">'.e(__('filing.what.voice_later', ['minutes' => 5], 'en')).'</p>');
});

it('takes no voice note without the tick, and says so under its own form', function () {
    vrcFlagOn();
    vrcSend([])->assertRedirect(url('/en/track/case').'#files-'.$this->case);

    expect(vrcPage())->toContain('<p class="error" id="voice-'.$this->case.'-error" role="alert">'.e(__('track.voice.understood_needed', [], 'en')).'</p>')
        ->and(vrcKinds())->toBe([]);
});

it('keeps a ticked voice note as a voice note, in quarantine for its scan', function () {
    vrcFlagOn();
    vrcSend(['understood' => '1'])->assertRedirect(url('/en/track/case').'#files-'.$this->case);

    expect(vrcKinds())->toBe(['voice_note']);
    Bus::assertDispatched(ScanEvidenceJob::class);
});

it('refuses a voice note sent while the flag is off, as a type it does not take', function () {
    vrcSend(['understood' => '1'])->assertRedirect(url('/en/track/case').'#files-'.$this->case);

    expect(vrcPage())->toContain('<p class="notice notice-warn" role="alert" data-voice="error">'.e(__('api.evidence.type', [], 'en')).'</p>')
        ->and(vrcKinds())->toBe([]);
});

it('still takes the same sound as an ordinary file, with no tick', function () {
    $this->call('POST', '/en/track/case/'.$this->case.'/evidence', [], [], [
        'file' => UploadedFile::fake()->createWithContent('sound.ogg', vrcOgg()),
    ])->assertRedirect(url('/en/track/case').'#files-'.$this->case);

    expect(vrcKinds())->toBe(['file']);
});
