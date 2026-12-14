<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/*
| Voice notes only while the D13 flag intake.voice_notes is on (ADR-0038
| point 1; issue #963; Q284). The flag is off at launch (Q93), and
| citizen.add_evidence refuses kind 'voice_note' while it is; an audio
| file sent as kind 'file' is still evidence. Synthetic audio only: an
| Ogg page with an Opus header, which is all the type check reads.
*/

function vnfOgg(): string
{
    return (string) base64_decode('T2dnUwACAAAAAAAAAAABAAAAAAAAAAAAAAABE09wdXNIZWFkAQE4AYC7AAAAAAA=', true);
}

/** A filed case: [case id, proof]. */
function vnfCase(): array
{
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic test complaint about a water point left broken.', descriptionLanguage: 'en',
    ), '583016');

    return [$registered->caseId, $registered->proof];
}

/** Turns intake.voice_notes on, as an administrator would through D13. */
function vnfTurnOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'intake.voice_notes'",
        [test()->staff('Administrator Vnf')],
    );
}

/** Calls citizen.add_evidence with $kind in its own savepoint; the error's SQLSTATE, or '' if none. */
function vnfAdd(string $case, string $proof, string $kind): string
{
    DB::beginTransaction();
    try {
        DB::scalar(
            "SELECT citizen.add_evidence(?::uuid, ?, ?, ?, 'p2v1.synthetic', 'audio/ogg', 47::bigint, decode(repeat('cd', 32), 'hex'), 'synthetic')",
            [$case, $proof, $kind, bin2hex(random_bytes(32))],
        );
        DB::commit();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->vnfRoot = sys_get_temp_dir().'/gms-vnf-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->vnfRoot));
});

afterEach(function () {
    File::deleteDirectory($this->vnfRoot);
});

it('is off at launch, and then refuses a voice note but takes an audio file', function () {
    [$case, $proof] = vnfCase();

    expect(DB::scalar("SELECT enabled FROM config.feature_flags WHERE key = 'intake.voice_notes'"))->toBeFalse()
        ->and(vnfAdd($case, $proof, 'voice_note'))->toBe('0A000')
        ->and(vnfAdd($case, $proof, 'file'))->toBe('')
        ->and(DB::scalar("SELECT count(*) FROM evidence.evidence_items WHERE case_id = ? AND kind = 'voice_note'", [$case]))->toBe(0);
});

it('takes a voice note once the flag is on, and refuses it again once it is off', function () {
    [$case, $proof] = vnfCase();

    vnfTurnOn();
    expect(vnfAdd($case, $proof, 'voice_note'))->toBe('');

    DB::update("UPDATE config.feature_flags SET enabled = false WHERE key = 'intake.voice_notes'");
    expect(vnfAdd($case, $proof, 'voice_note'))->toBe('0A000')
        ->and(DB::scalar("SELECT count(*) FROM evidence.evidence_items WHERE case_id = ? AND kind = 'voice_note'", [$case]))->toBe(1);
});

it('still answers "no such case" first, so a wrong proof learns nothing more', function () {
    [$case] = vnfCase();

    expect(vnfAdd($case, 'not-the-proof', 'voice_note'))->toBe('P0002')
        ->and(vnfAdd((string) DB::scalar('SELECT gen_random_uuid()'), 'not-the-proof', 'voice_note'))->toBe('P0002');
});

it('refuses through AddEvidence as a type not taken, and drops the object it had stored', function () {
    [$case, $proof] = vnfCase();

    try {
        app(AddEvidence::class)->handle($case, $proof, 'note.ogg', vnfOgg(), EvidenceKind::VoiceNote);
        $thrown = null;
    } catch (EvidenceRefused $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(EvidenceRefused::class)
        ->and($thrown?->getPrevious())->toBeNull()
        ->and(File::allFiles($this->vnfRoot))->toBe([])
        ->and(app(AddEvidence::class)->handle($case, $proof, 'note.ogg', vnfOgg()))->toBeString();
});

describe('on /api/v1', function () {
    /** Posts the synthetic voice note to the case, as gms_citizen. */
    function vnfUpload(string $case, string $proof, string $kind): TestResponse
    {
        return test()->call('POST', '/api/v1/cases/'.$case.'/evidence', ['kind' => $kind], [], [
            'file' => UploadedFile::fake()->createWithContent('note.ogg', vnfOgg()),
        ], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$proof,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    it('answers 422 for a voice note while the flag is off, and 201 once it is on', function () {
        [$case, $proof] = vnfCase();

        DB::beginTransaction();
        DB::statement('SET LOCAL ROLE gms_citizen');
        vnfUpload($case, $proof, 'voice_note')
            ->assertUnprocessable()
            ->assertJsonPath('message', __('api.evidence.type', [], 'en'))
            ->assertJsonValidationErrors('file');
        vnfUpload($case, $proof, 'file')->assertCreated();

        DB::statement('RESET ROLE');
        vnfTurnOn();
        DB::statement('SET LOCAL ROLE gms_citizen');
        $id = vnfUpload($case, $proof, 'voice_note')->assertCreated()->json('evidence_id');

        DB::statement('RESET ROLE');
        expect(DB::scalar('SELECT kind FROM evidence.evidence_items WHERE id = ?', [$id]))->toBe('voice_note');
        DB::rollBack();
    });
});
