<?php

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Filament\Pages\DeskFilingPage;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C14 desk filing page, part d: "Add the scan" (issue #574; Q176), over
| UploadEvidence::atDesk and intake.add_desk_evidence, with the upload in a
| Livewire temporary file that is deleted once sealed (ADR-0028). Fixtures
| by the test superuser, with a throwaway evidence store; the site itself
| as gms_staff. Synthetic staff, offices, complaints and files.
*/

const DSU_PDF = "%PDF-1.4\n% Synthetic scanned intake form\n%%EOF\n";

/** An intake clerk at $office who can sign in, in force since 2020. */
function dsuClerk(string $email, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dsu';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, 'intake_clerk', 'office', ?, ?, ?, ?)",
        [$user->id, $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** @return list<string> the notices sent since the last call, title and body */
function dsuNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @return array<string, mixed> a paper form handed in, without a phone */
function dsuForm(): array
{
    return [
        'office_id' => test()->office,
        'channel' => 'paper',
        'free_notice' => true,
        'locale' => 'am',
        'description' => 'Synthetic paper form handed in at the desk: the land office has not answered.',
        'description_language' => 'am',
        'identity' => 'anonymous',
        'pin' => '492107',
        'pin_again' => '492107',
    ];
}

/** @return list<string> the temporary uploads waiting on this host */
function dsuWaiting(): array
{
    return FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::directory());
}

function dsuTemporary(string $name): TemporaryUploadedFile
{
    return TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile(
        UploadedFile::fake()->createWithContent($name, DSU_PDF), FileUploadConfiguration::disk(),
    )));
}

/** @return list<object> the evidence on any case, as the superuser reads it */
function dsuEvidence(): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::select(
            "SELECT e.case_id::text AS case_id, e.kind, e.mime_type, e.size_bytes, e.scan_status, k.actor_staff_id::text AS by
             FROM evidence.evidence_items e JOIN evidence.custody_events k ON k.evidence_id = e.id AND k.event = 'uploaded'
             ORDER BY e.created_at, e.id",
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-desk-scan-test-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));
    foreach (dsuWaiting() as $path) {
        FileUploadConfiguration::storage()->delete($path);
    }

    $this->granter = $this->staff('Granter Dsu');
    $this->approver = $this->staff('Approver Dsu');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DSU-A', 'Synthetic Office Dsu A') RETURNING id");
    $this->clerk = dsuClerk('clerk.dsu@gms.invalid', $this->office);
    $this->otherClerk = dsuClerk('other-clerk.dsu@gms.invalid', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('offers the scan only after a filing, and seals it onto that case with no copy kept here', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->assertActionHidden('add_scan')
        ->callAction('file', data: dsuForm())->assertHasNoActionErrors()
        ->assertActionVisible('add_scan');
    $case = (string) $page->get('filedCaseId');
    $reference = (string) $page->get('filedReference');
    dsuNotices();

    $page->mountAction('add_scan')
        ->assertFormFieldExists('kind', fn (Radio $field): bool => $field->getDefaultState() === 'paper_scan' && $field->isRequired())
        ->assertFormFieldExists('file', fn (FileUpload $field): bool => $field->isRequired() && $field->getMaxSize() === 5120 && ! $field->shouldStoreFiles() && ! $field->isPreviewable())
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('Paper form Abebe.pdf', DSU_PDF)]);
    expect(dsuWaiting())->toHaveCount(2);

    $page->callMountedAction()->assertHasNoActionErrors()->assertDontSee('Paper form Abebe');

    expect(dsuNotices())->toBe(["Added The file is on case {$reference}. It waits for the malware scan."])
        ->and(dsuWaiting())->toBe([])
        ->and(dsuEvidence())->toEqual([(object) [
            'case_id' => $case, 'kind' => 'paper_scan', 'mime_type' => 'application/pdf', 'size_bytes' => strlen(DSU_PDF),
            'scan_status' => 'pending', 'by' => $this->clerk->id,
        ]]);
    Bus::assertDispatched(ScanEvidenceJob::class);
    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT host(source_ip) FROM audit.events WHERE action = 'evidence.uploaded' AND case_id = ?", [$case]))->toBe('127.0.0.1');
    DB::statement('SET ROLE gms_staff');

    $page->callAction('add_scan', data: ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('id card.pdf', DSU_PDF.'%2')])
        ->assertHasNoActionErrors();
    expect(array_map(fn (object $e): string => $e->kind, dsuEvidence()))->toBe(['paper_scan', 'file'])
        ->and(dsuWaiting())->toBe([]);
});

it('checks the form', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);
    $file = fn () => Livewire::test(DeskFilingPage::class)->callAction('file', data: dsuForm())->assertHasNoActionErrors();

    $file()->callAction('add_scan', data: ['kind' => 'paper_scan'])->assertHasActionErrors(['file' => 'required']);
    $file()->callAction('add_scan', data: ['kind' => 'voice_note', 'file' => UploadedFile::fake()->createWithContent('a.pdf', DSU_PDF)])
        ->assertHasActionErrors(['kind' => 'in']);
    $file()->callAction('add_scan', data: ['kind' => 'paper_scan', 'file' => UploadedFile::fake()->create('large.pdf', 5 * 1024 + 1, 'application/pdf')])
        ->assertHasActionErrors(['file']);

    expect(dsuEvidence())->toBe([]);
});

it('says why the database refused, and deletes the file all the same', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);
    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dsuForm())->assertHasNoActionErrors();
    $case = (string) $page->get('filedCaseId');

    DB::statement('RESET ROLE');
    DB::statement('SET session_replication_role = replica');
    DB::update("UPDATE intake.assisted_intakes SET recorded_at = clock_timestamp() - interval '31 minutes' WHERE case_id = ?", [$case]);
    DB::statement('SET session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');
    dsuNotices();

    $page->callAction('add_scan', data: ['kind' => 'paper_scan', 'file' => UploadedFile::fake()->createWithContent('late.pdf', DSU_PDF)])
        ->assertActionMounted('add_scan');
    expect(dsuNotices())->toBe(['Not added Only the clerk who filed the case adds its scan, within 30 minutes.'])
        ->and(dsuWaiting())->toBe([])
        ->and(dsuEvidence())->toBe([]);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dsuForm());
    dsuNotices();
    $page->callAction('add_scan', data: ['kind' => 'paper_scan', 'file' => UploadedFile::fake()->createWithContent('bad.pdf', "MZ\x90\x00synthetic")])
        ->assertActionMounted('add_scan');
    expect(dsuNotices())->toBe(['Not added This type of file is not accepted.'])
        ->and(dsuWaiting())->toBe([]);
});

it('never adds to a case the browser names, nor takes a path for a file', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);
    $theirs = (string) Livewire::test(DeskFilingPage::class)->callAction('file', data: dsuForm())->get('filedCaseId');
    $this->actingAs($this->otherClerk);
    dsuNotices();

    // a case id the browser sets on the page is refused at the door: the property is locked (issue #1050)
    expect(fn () => Livewire::test(DeskFilingPage::class)->set('filedCaseId', $theirs))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(dsuEvidence())->toBe([]);

    $page = new DeskFilingPage;
    $add = fn (mixed $file) => (fn () => $this->addScan(Action::make('add_scan'), ['kind' => 'paper_scan', 'file' => $file]))->call($page);

    $none = dsuTemporary('none.pdf');
    expect(fn () => $add($none))->toThrow(Halt::class)
        ->and(dsuNotices())->toBe(['Not added File the case first.'])
        ->and(dsuWaiting())->toBe([]);

    // and were it set on the server, the database still adds only to the filing clerk's own case
    $page->filedCaseId = $theirs;
    expect(fn () => $add(dsuTemporary('theirs.pdf')))->toThrow(Halt::class)
        ->and(dsuNotices())->toBe(['Not added Only the clerk who filed the case adds its scan, within 30 minutes.'])
        ->and(dsuEvidence())->toBe([]);

    $waiting = FileUploadConfiguration::storage()->putFile(FileUploadConfiguration::directory(), UploadedFile::fake()->createWithContent('kept.pdf', DSU_PDF));
    $gone = dsuTemporary('gone.pdf');
    $gone->delete();
    foreach ([$waiting, [$waiting], 'livewire-tmp/../../.env', null, $gone] as $state) {
        expect(fn () => $add($state))->toThrow(Halt::class);
    }
    expect(dsuNotices())->toBe(array_fill(0, 5, 'Not added The file is no longer here. Choose it again.'))
        ->and(dsuWaiting())->toBe([$waiting])
        ->and(dsuEvidence())->toBe([]);
});
