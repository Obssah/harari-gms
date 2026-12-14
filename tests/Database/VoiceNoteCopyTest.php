<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Adapters\MetadataStripper\FfmpegAudioStripper;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\ScannerUnavailable;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Ports\MetadataStripper;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
| Voice notes part a (issue #968; ADR-0038 points 3 and 4; Q283): audio-only
| WebM with Opus is evidence; every clean sound file gets a cleaned
| Ogg/Opus copy made by FFmpeg, without metadata; and the worker refuses
| a voice note that is not sound or plays for more than 5 minutes. The
| sounds are synthetic tones and silence made by FFmpeg here, as the worker
| host and CI have it.
*/

/**
 * A synthetic sound made by FFmpeg from its own sources.
 *
 * @param  list<string>  $arguments  what comes between the inputs and the output file
 */
function vncSound(string $extension, array $arguments, string $source = 'sine=frequency=440:duration=2'): string
{
    $file = sys_get_temp_dir().'/gms-vnc-'.bin2hex(random_bytes(6)).'.'.$extension;
    $process = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', $source, ...$arguments, $file]);
    $process->mustRun();
    $bytes = (string) file_get_contents($file);
    unlink($file);

    return $bytes;
}

function vncOpusWebm(string $source = 'sine=frequency=440:duration=2'): string
{
    return vncSound('webm', ['-c:a', 'libopus', '-b:a', '16k', '-metadata', 'title=Synthetic Speaker Name', '-metadata', 'artist=Synthetic Phone Model'], $source);
}

function vncScan(string $kind, string $bytes, string $name = 'note.webm'): array
{
    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, $name, $bytes, EvidenceKind::from($kind));
    $verdict = app(ScanEvidence::class)->handle($id);

    return [$verdict, DB::selectOne('SELECT kind, mime_type, scan_status, scan_finding, safe_mime_type, metadata_stripped FROM evidence.evidence_items WHERE id = ?', [$id])];
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->vncRoot = sys_get_temp_dir().'/gms-vnc-store-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->vncRoot));
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });

    // Voice notes are taken only while the flag is on (#963).
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'intake.voice_notes'",
        [test()->staff('Administrator Vnc')],
    );

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic complaint told in a voice note.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
});

afterEach(function () {
    (new Process(['rm', '-rf', $this->vncRoot]))->run();
});

it('takes audio-only WebM with Opus, and only that WebM', function () {
    $video = vncSound('webm', ['-f', 'lavfi', '-i', 'color=c=red:s=32x32:d=2', '-c:a', 'libopus', '-c:v', 'libvpx']);
    $vorbis = vncSound('webm', ['-c:a', 'libvorbis']);
    $opus = vncOpusWebm();

    expect(EvidenceType::detect($opus))->toBe('audio/webm')
        ->and(EvidenceType::allowed())->toContain('audio/webm')
        ->and(EvidenceType::detect($video))->toBeNull()
        ->and(EvidenceType::detect($vorbis))->toBeNull()
        ->and(EvidenceType::detect(substr($opus, 0, 80)))->toBeNull()
        ->and(EvidenceType::detect("\x1A\x45\xDF\xA3\x01\x42\x82\x84webm"))->toBeNull();
});

it('makes a mono 16 kHz Ogg/Opus copy without tags, cover picture or encoder name', function () {
    $mp3WithPicture = vncSound('mp3', [
        '-f', 'lavfi', '-i', 'color=c=blue:s=16x16:r=1:d=1', '-map', '0:a', '-map', '1:v',
        '-c:a', 'libmp3lame', '-c:v', 'png', '-disposition:v', 'attached_pic', '-id3v2_version', '3',
        '-metadata', 'title=Synthetic Speaker Name', '-metadata', 'artist=Synthetic Phone Model',
    ]);
    $stripper = new FfmpegAudioStripper;
    expect($mp3WithPicture)->toContain('PNG')->toContain('Synthetic Speaker Name');

    foreach (['audio/webm' => vncOpusWebm(), 'audio/mpeg' => $mp3WithPicture] as $type => $bytes) {
        $copy = $stripper->safeCopy($bytes, $type);
        $head = (int) strpos((string) $copy?->bytes, 'OpusHead');

        expect($copy)->not->toBeNull()
            ->and($copy->mimeType)->toBe('audio/ogg')
            ->and(EvidenceType::detect($copy->bytes))->toBe('audio/ogg')
            ->and($copy->seconds)->toBeGreaterThan(1.9)->toBeLessThan(2.1)
            ->and(ord($copy->bytes[$head + 9]))->toBe(1)
            ->and(unpack('V', $copy->bytes, $head + 12)[1])->toBe(16000)
            ->and($copy->bytes)->not->toContain('Synthetic')->not->toContain('Lavf')->not->toContain('PNG');
    }
});

it('gives no copy for another type or bytes FFmpeg cannot read, and stops when FFmpeg does not run', function () {
    $stripper = new FfmpegAudioStripper;
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');

    expect($stripper->safeCopy($png, 'image/png'))->toBeNull()
        ->and($stripper->safeCopy(vncOpusWebm(), 'video/mp4'))->toBeNull()
        ->and($stripper->safeCopy('OggS not really a sound', 'audio/ogg'))->toBeNull()
        ->and($stripper->safeCopy(vncOpusWebm(), 'audio/mpeg'))->toBeNull()
        ->and(fn () => (new FfmpegAudioStripper('/nowhere/ffmpeg'))->safeCopy(vncOpusWebm(), 'audio/webm'))
        ->toThrow(ScannerUnavailable::class, 'FFmpeg does not run.')
        ->and(FfmpegAudioStripper::opusSeconds('no pages here'))->toBeNull();
});

it('keeps a clean voice note with its cleaned copy, which staff open', function () {
    [$verdict, $item] = vncScan('voice_note', vncOpusWebm());

    expect($verdict->clean)->toBeTrue()
        ->and($item->kind)->toBe('voice_note')
        ->and($item->mime_type)->toBe('audio/webm')
        ->and($item->scan_status)->toBe('clean')
        ->and($item->safe_mime_type)->toBe('audio/ogg')
        ->and($item->metadata_stripped)->toBeTrue();
});

it('refuses a voice note longer than 5 minutes, but not a long sound file', function () {
    $long = vncSound('ogg', ['-c:a', 'libopus', '-b:a', '6k'], 'anullsrc=r=16000:cl=mono:d='.(EvidenceLimits::MAX_VOICE_NOTE_SECONDS + 2));

    [$note, $noteItem] = vncScan('voice_note', $long, 'note.ogg');
    [$file, $fileItem] = vncScan('file', $long, 'meeting.ogg');

    expect($note->clean)->toBeFalse()
        ->and($noteItem->scan_status)->toBe('quarantined')
        ->and($noteItem->scan_finding)->toBe(ScanEvidence::FINDING_VOICE_TOO_LONG)
        ->and($noteItem->safe_mime_type)->toBeNull()
        ->and($file->clean)->toBeTrue()
        ->and($fileItem->safe_mime_type)->toBe('audio/ogg');
});

it('refuses a voice note that is not sound', function () {
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');

    [$verdict, $item] = vncScan('voice_note', $png, 'note.png');

    expect($verdict->clean)->toBeFalse()
        ->and($item->scan_status)->toBe('quarantined')
        ->and($item->scan_finding)->toBe(ScanEvidence::FINDING_VOICE_NOT_AUDIO);
});

it('leaves a sound item pending while FFmpeg does not run', function () {
    config(['gms.ffmpeg' => '/nowhere/ffmpeg']);
    app()->forgetInstance(MetadataStripper::class);
    app()->forgetInstance(ScanEvidence::class);

    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, 'note.webm', vncOpusWebm(), EvidenceKind::VoiceNote);

    expect(fn () => app(ScanEvidence::class)->handle($id))->toThrow(ScannerUnavailable::class)
        ->and(DB::scalar('SELECT scan_status FROM evidence.evidence_items WHERE id = ?', [$id]))->toBe('pending');
});

it('lets only the worker read the scan input, with the kind', function () {
    foreach (['gms_worker' => true, 'gms_citizen' => false, 'gms_staff' => false, 'public' => false] as $role => $allowed) {
        expect(DB::scalar("SELECT has_function_privilege(?, 'evidence.scan_input(uuid)', 'EXECUTE')", [$role]))->toBe($allowed);
    }

    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, 'note.webm', vncOpusWebm(), EvidenceKind::VoiceNote);

    expect($this->asRole('gms_worker', null, fn () => DB::selectOne('SELECT kind, mime_type FROM evidence.scan_input(?::uuid)', [$id])))
        ->toEqual((object) ['kind' => 'voice_note', 'mime_type' => 'audio/webm']);
});
