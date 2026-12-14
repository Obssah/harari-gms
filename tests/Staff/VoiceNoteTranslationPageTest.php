<?php

use App\Actions\Cases\SubmitTranslation;
use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\TranslationRequestsPage;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;

/*
| Voice notes in the translator queue on the staff site (ADR-0038 part
| c2; issue #973; Q287). The officer names the language spoken when
| asking; the translator listens to the safe copy on the translation
| requests page, each listen recorded as a view, and writes what it says.
| Synthetic sounds made with FFmpeg; synthetic staff only.
*/

const VTP_TRANSLATION = 'Synthetic Amharic: the speaker says the water point has been closed for a month.';

/** A staff member who can sign in, with no role yet. */
function vtpStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-vtp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

function vtpTranslator(string $email, string $locale): StaffUser
{
    $user = vtpStaff($email);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', ?, ?, ?)",
        [$user->id, $locale, test()->granter, test()->approver],
    );

    return $user;
}

/** Two seconds of tone in WebM/Opus, added as a voice note and scanned, which makes the safe copy. */
function vtpVoiceNote(): string
{
    $file = sys_get_temp_dir().'/gms-vtp-'.bin2hex(random_bytes(6)).'.webm';
    (new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=330:duration=2', '-c:a', 'libopus', '-b:a', '16k', $file]))->mustRun();
    $bytes = (string) file_get_contents($file);
    unlink($file);

    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, 'voice-note.webm', $bytes, EvidenceKind::VoiceNote);
    app(ScanEvidence::class)->handle($id);

    return $id;
}

/** @return list<array{source_language: string, target_locale: string}> */
function vtpRequests(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT source_language, target_locale FROM cases.translation_requests WHERE source_kind = 'voice_note' ORDER BY requested_at, id",
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array{event: string, reason: ?string}> */
function vtpCustody(string $item): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT event, reason FROM evidence.custody_events WHERE evidence_id = ? AND event IN ('viewed', 'downloaded') ORDER BY id", [$item],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The sound the page handed to the player, or ''. */
function vtpSound(Testable $page): string
{
    $sound = '';
    foreach ($page->effects['dispatches'] ?? [] as $event) {
        if ($event['name'] === CasePage::LISTEN_EVENT) {
            $sound = (string) base64_decode($event['params']['sound'], true);
        }
    }

    return $sound;
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-vtp-store-'.bin2hex(random_bytes(6));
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
        [$this->staff('Administrator Vtp')],
    );

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic test complaint told in a voice note.', descriptionLanguage: 'en',
    ), '731905');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Vtp');
    $this->approver = $this->staff('Approver Vtp');
    $this->officer = vtpStaff('officer.vtp@gms.invalid');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'case_officer', 'region', ?, ?)",
        [$this->officer->id, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$this->officer->id]);
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-VTP-A', 'Synthetic Office Vtp') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);
    $this->harari = vtpTranslator('harari.vtp@gms.invalid', 'har');
    $this->harari2 = vtpTranslator('harari2.vtp@gms.invalid', 'har');
    $this->item = vtpVoiceNote();

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('asks for a voice note\'s translation in the language the officer names', function () {
    $this->actingAs($this->officer);
    $call = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('request_translation', data: $data);

    $call(['text' => $this->item, 'target' => 'am'])->assertHasActionErrors(['spoken' => 'required']);
    expect(vtpRequests())->toBe([]);

    $call(['text' => $this->item, 'spoken' => 'har', 'target' => 'am'])->assertHasNoActionErrors();
    expect(vtpRequests())->toBe([['source_language' => 'har', 'target_locale' => 'am']]);
});

it('lets the translator listen to the safe copy on the page, then write what it says', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('request_translation', data: ['text' => $this->item, 'spoken' => 'har', 'target' => 'am'])
        ->assertHasNoActionErrors();
    DB::statement('RESET ROLE');
    $request = (string) DB::scalar("SELECT id FROM cases.translation_requests WHERE source_kind = 'voice_note'");
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->harari);
    $page = Livewire::test(TranslationRequestsPage::class)
        ->assertSee('A voice note: listen to it, then write what it says.')
        ->assertSeeHtml('data-evidence="player"')
        ->assertTableActionVisible('listen', $request)
        ->callTableAction('listen', $request)
        ->assertNoFileDownloaded()
        ->assertDispatched(CasePage::LISTEN_EVENT, type: CasePage::SOUND_COPY);

    expect(substr(vtpSound($page), 0, 4))->toBe('OggS')
        ->and(vtpCustody($this->item))->toBe([['event' => 'viewed', 'reason' => 'translation']]);

    Livewire::test(TranslationRequestsPage::class)
        ->callTableAction('translate', $request, ['text' => VTP_TRANSLATION])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSee('No text waits for a translation in your languages');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertSee(VTP_TRANSLATION);
});

it('opens nothing once another translator has written the translation', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('request_translation', data: ['text' => $this->item, 'spoken' => 'har', 'target' => 'en']);
    DB::statement('RESET ROLE');
    $request = (string) DB::scalar("SELECT id FROM cases.translation_requests WHERE source_kind = 'voice_note'");
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->harari);
    $page = Livewire::test(TranslationRequestsPage::class)->assertTableActionVisible('listen', $request);
    app(SubmitTranslation::class)->handle($this->harari2, $request, 'Synthetic English: the water point is closed.');

    // The rows are read afresh, so the request is gone and nothing plays.
    $page->callTableAction('listen', $request)
        ->assertNotDispatched(CasePage::LISTEN_EVENT)
        ->assertSee('No text waits for a translation in your languages');
    expect(vtpCustody($this->item))->toBe([]);
});
