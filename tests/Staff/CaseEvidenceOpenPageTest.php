<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part q: opening evidence (issue #490; C05d), over
| OpenEvidence (ADR-0011, #216, Q76). Fixtures by the test superuser,
| with synthetic files in a throwaway store; the site itself as gms_staff,
| so RLS and evidence.record_access apply. Synthetic staff and files only.
*/

const CEO_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

/** A region-wide staff member who can sign in, with one role in force. */
function ceoStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ceo';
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

/** The person's current authenticator code. */
function ceoCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** Adds a citizen's file to the case and, unless $scan is false, scans it clean. */
function ceoFile(string $name, string $bytes, bool $scan = true): string
{
    $id = app(AddEvidence::class)->handle(test()->case, test()->proof, $name, $bytes);
    if ($scan) {
        app(ScanEvidence::class)->handle($id);
    }

    return $id;
}

/** @return list<object{event: string, actor_staff_id: ?string, granted: bool}> the item's custody events after the upload and the scan */
function ceoCustody(string $item): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::select(
            "SELECT event, actor_staff_id::text AS actor_staff_id, step_up_grant_id IS NOT NULL AS granted
             FROM evidence.custody_events WHERE evidence_id = ? AND event IN ('viewed', 'downloaded') ORDER BY id",
            [$item],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-evidence-page-test-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint with a photo of a notice.', descriptionLanguage: 'en',
    ), '492207');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Ceo');
    $this->approver = $this->staff('Approver Ceo');
    $this->officer = ceoStaff('officer.ceo@gms.invalid', 'case_officer');
    $this->head = ceoStaff('head.ceo@gms.invalid', 'office_head');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CEO-A', 'Synthetic Office Ceo') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('offers only clean items, and hides the action while none is', function () {
    ceoFile('pending photo.png', base64_decode(CEO_PNG), scan: false);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('open_evidence');

    DB::statement('RESET ROLE');
    $clean = ceoFile('notice photo.png', base64_decode(CEO_PNG));
    $pending = (string) DB::scalar("SELECT id FROM evidence.evidence_items WHERE case_id = ? AND scan_status = 'pending'", [$this->case]);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('open_evidence')
        ->callAction('open_evidence', data: ['item' => $pending, 'copy' => 'safe'])
        ->assertHasActionErrors(['item' => 'in']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => '', 'copy' => 'safe'])
        ->assertHasActionErrors(['item' => 'required']);

    expect(ceoCustody($clean))->toBe([]);
});

it('lets the assigned officer view the safe copy, recorded in its custody', function () {
    $item = ceoFile('notice photo.png', base64_decode(CEO_PNG));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'safe'])
        ->assertHasNoActionErrors()
        ->assertFileDownloaded('notice photo.png', contentType: 'image/png');

    expect(ceoCustody($item))->toEqual([(object) ['event' => 'viewed', 'actor_staff_id' => $this->officer->id, 'granted' => false]]);
});

it('downloads the original only with a fresh code', function () {
    $item = ceoFile('notice photo.png', base64_decode(CEO_PNG));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'original'])
        ->assertHasActionErrors(['step_up_code' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'original', 'step_up_code' => '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertNoFileDownloaded();
    expect(ceoCustody($item))->toBe([]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $item, 'copy' => 'original', 'step_up_code' => ceoCode($this->officer)])
        ->assertHasNoActionErrors()
        ->assertFileDownloaded('notice photo.png', base64_decode(CEO_PNG), 'image/png');

    expect(ceoCustody($item))->toEqual([(object) ['event' => 'downloaded', 'actor_staff_id' => $this->officer->id, 'granted' => true]]);
});

it('says why an item does not open, and keeps the dialog open', function () {
    $pdf = ceoFile('letter.pdf', "%PDF-1.4\n% synthetic test letter\n%%EOF\n");
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('open_evidence', data: ['item' => $pdf, 'copy' => 'safe'])
        ->assertNotified(Notification::make()->danger()->title('Not opened')->body('This item has no safe copy to view; download the original.'))
        ->assertActionMounted('open_evidence')
        ->assertNoFileDownloaded();

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('open_evidence')
        ->callAction('open_evidence', data: ['item' => $pdf, 'copy' => 'safe'])
        ->assertNotified(Notification::make()->danger()->title('Not opened')->body('Only the assigned officer, a supervisor or the appellate officer opens evidence.'))
        ->assertNoFileDownloaded();

    expect(ceoCustody($pdf))->toBe([]);
});
