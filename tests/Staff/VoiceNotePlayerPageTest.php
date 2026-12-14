<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;

/*
| The C05 case page plays a sound's safe copy (ADR-0038 part c; issue
| #972): opening the safe copy of a voice note, or of any sound, hands
| the cleaned Opus copy to the player on the page instead of a download,
| recorded once as a view. The original still downloads with a code.
| Synthetic sounds made with FFmpeg; synthetic staff only.
*/

/** A region-wide staff member who can sign in, with one role in force. */
function vplStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-vpl';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user;
}

/** Two seconds of tone in WebM/Opus, as a browser records it. */
function vplWebm(): string
{
    $file = sys_get_temp_dir().'/gms-vpl-'.bin2hex(random_bytes(6)).'.webm';
    (new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-c:a', 'libopus', '-b:a', '16k', $file]))->mustRun();
    $bytes = (string) file_get_contents($file);
    unlink($file);

    return $bytes;
}

/** Adds the sound to the case as $kind and scans it, which makes the safe copy. */
function vplSound(EvidenceKind $kind): string
{
    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, 'note.webm', vplWebm(), $kind);
    app(ScanEvidence::class)->handle($id);

    return $id;
}

/** @return list<string> the item's view and download events */
function vplCustody(string $item): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::table('evidence.custody_events')->where('evidence_id', $item)->whereIn('event', ['viewed', 'downloaded'])->orderBy('id')->pluck('event')->all();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-vpl-store-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'intake.voice_notes'",
        [$this->staff('Administrator Vpl')],
    );

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic test complaint told in a voice note.', descriptionLanguage: 'en',
    ), '731904');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Vpl');
    $this->approver = $this->staff('Approver Vpl');
    $this->officer = vplStaff('officer.vpl@gms.invalid', 'case_officer');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-VPL-A', 'Synthetic Office Vpl') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('plays a voice note\'s safe copy on the page, recorded once as a view', function () {
    $item = vplSound(EvidenceKind::VoiceNote);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee(__('Voice note'))
        ->assertSeeHtml('data-evidence="player"')
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'safe'])
        ->assertHasNoActionErrors()
        ->assertNoFileDownloaded()
        ->assertDispatched(CasePage::LISTEN_EVENT, type: CasePage::SOUND_COPY);

    $sound = '';
    foreach ($page->effects['dispatches'] ?? [] as $event) {
        if ($event['name'] === CasePage::LISTEN_EVENT) {
            $sound = (string) base64_decode($event['params']['sound'], true);
        }
    }

    expect(substr($sound, 0, 4))->toBe('OggS')
        ->and($sound)->toContain('OpusHead')
        ->and(vplCustody($item))->toBe(['viewed']);
});

it('plays the safe copy of a sound sent as an ordinary file too', function () {
    $item = vplSound(EvidenceKind::File);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'safe'])
        ->assertNoFileDownloaded()
        ->assertDispatched(CasePage::LISTEN_EVENT);
});

it('still downloads the original as it was sent, with a code', function () {
    $item = vplSound(EvidenceKind::VoiceNote);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'original', 'step_up_code' => (new Google2FA)->getCurrentOtp((string) $this->officer->getAppAuthenticationSecret())])
        ->assertHasNoActionErrors()
        ->assertNotDispatched(CasePage::LISTEN_EVENT)
        ->assertFileDownloaded('note.webm', contentType: 'audio/webm');

    expect(vplCustody($item))->toBe(['downloaded']);
});
