<?php

use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\FileNotPreviewableException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part dd: "Add evidence" (issue #572; C05d), over
| UploadEvidence (#214, Q75), with the upload in a Livewire temporary file
| that is deleted once sealed (ADR-0028, Q175). Fixtures by the test
| superuser, with a throwaway evidence store; the site itself as gms_staff,
| so RLS and evidence.staff_add_evidence apply. Synthetic staff and files.
*/

const CAE_PDF = "%PDF-1.4\n% Synthetic scanned intake form\n%%EOF\n";

/** A region-wide staff member who can sign in, with one role in force. */
function caeStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cae';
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

/** @return list<string> the notifications sent so far, "title body" */
function caeNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @return list<string> the temporary uploads waiting on this host */
function caeWaiting(): array
{
    return FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::directory());
}

/** @return list<object> the case's evidence as the superuser reads it */
function caeEvidence(): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::select(
            "SELECT e.kind, e.mime_type, e.size_bytes, encode(e.sha256, 'hex') AS sha256, e.scan_status, k.actor_staff_id::text AS by
             FROM evidence.evidence_items e JOIN evidence.custody_events k ON k.evidence_id = e.id AND k.event = 'uploaded'
             WHERE e.case_id = ? ORDER BY e.created_at",
            [test()->case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-add-evidence-test-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));
    foreach (caeWaiting() as $path) {
        FileUploadConfiguration::storage()->delete($path);
    }

    $this->case = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a closed water point.', descriptionLanguage: 'en',
    ), '492207')->caseId;

    $this->granter = $this->staff('Granter Cae');
    $this->approver = $this->staff('Approver Cae');
    $this->officer = caeStaff('officer.cae@gms.invalid', 'case_officer');
    $this->other = caeStaff('other.cae@gms.invalid', 'case_officer');
    $this->supervisor = caeStaff('supervisor.cae@gms.invalid', 'supervisor');
    $this->head = caeStaff('head.cae@gms.invalid', 'office_head');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAE-A', 'Synthetic Office Cae') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('offers the action to the assigned officer and a supervisor, on an open case only', function () {
    DB::statement('SET ROLE gms_staff');
    foreach ([[$this->officer, true], [$this->supervisor, true], [$this->other, false], [$this->head, false]] as [$user, $offered]) {
        $this->actingAs($user);
        $page = Livewire::test(CasePage::class, ['case' => $this->case]);
        $offered ? $page->assertActionVisible('add_evidence') : $page->assertActionHidden('add_evidence');
    }

    DB::statement('RESET ROLE');
    DB::statement('SET session_replication_role = replica');
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = clock_timestamp() WHERE id = ?", [$this->case]);
    DB::statement('SET session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('add_evidence');

    // and the database refuses it past the page
    $page = new CasePage;
    $page->case = $this->case;
    $temporary = TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile(
        UploadedFile::fake()->createWithContent('closed.pdf', CAE_PDF), FileUploadConfiguration::disk(),
    )));
    caeNotices();
    expect(fn () => (fn () => $this->addEvidence(Action::make('add_evidence'), ['kind' => 'file', 'file' => $temporary]))->call($page))->toThrow(Halt::class)
        ->and(caeNotices())->toBe(['Not changed A closed case takes no new evidence.'])
        ->and(caeWaiting())->toBe([])
        ->and(caeEvidence())->toBe([]);
});

it('seals a scanned paper form onto the case, and keeps no copy of it here', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    caeNotices();

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('add_evidence')
        ->fillForm(['kind' => 'paper_scan', 'file' => UploadedFile::fake()->createWithContent('Intake form Abebe.pdf', CAE_PDF)]);
    // the file, and beside it Livewire's meta file with the name it was sent with
    expect(caeWaiting())->toHaveCount(2)
        ->and(FileUploadConfiguration::storage()->get(collect(caeWaiting())->first(fn (string $p): bool => str_ends_with($p, '.json'))))->toContain('Intake form Abebe');

    $page->callMountedAction()->assertHasNoActionErrors()
        ->assertDontSee('Intake form Abebe');

    expect(caeNotices())->toBe(['Saved'])
        ->and(caeWaiting())->toBe([])
        ->and(caeEvidence())->toEqual([(object) [
            'kind' => 'paper_scan', 'mime_type' => 'application/pdf', 'size_bytes' => strlen(CAE_PDF),
            'sha256' => hash('sha256', CAE_PDF), 'scan_status' => 'pending', 'by' => $this->officer->id,
        ]]);
    Bus::assertDispatched(ScanEvidenceJob::class);

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_evidence', data: ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('second.pdf', CAE_PDF.'%2')])
        ->assertHasNoActionErrors();
    expect(array_map(fn (object $e): array => [$e->kind, $e->by], caeEvidence()))->toBe([
        ['paper_scan', $this->officer->id], ['file', $this->supervisor->id],
    ])->and(caeWaiting())->toBe([]);
});

it('checks the form, and deletes a refused file all the same', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_evidence', data: ['kind' => 'file'])
        ->assertHasActionErrors(['file' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_evidence', data: ['kind' => 'voice_note', 'file' => UploadedFile::fake()->createWithContent('a.pdf', CAE_PDF)])
        ->assertHasActionErrors(['kind' => 'in']);
    foreach (caeWaiting() as $path) {
        FileUploadConfiguration::storage()->delete($path);
    }
    caeNotices();

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_evidence', data: ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('run.pdf', "MZ\x90\x00synthetic")])
        ->assertActionMounted('add_evidence');
    expect(caeNotices())->toBe(['Not changed This type of file is not accepted.'])
        ->and(caeWaiting())->toBe([])
        ->and(caeEvidence())->toBe([]);

    // the database refuses an officer whose assignment has ended
    DB::statement('RESET ROLE');
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ?', [$this->case]);
    DB::statement('SET ROLE gms_staff');
    $page = new CasePage;
    $page->case = $this->case;
    $file = UploadedFile::fake()->createWithContent('late.pdf', CAE_PDF);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('add_evidence');
    $temporary = TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile($file, FileUploadConfiguration::disk())));
    expect(caeWaiting())->toHaveCount(2)
        ->and(fn () => (fn () => $this->addEvidence(Action::make('add_evidence'), ['kind' => 'file', 'file' => $temporary]))->call($page))->toThrow(Halt::class)
        ->and(caeNotices())->toBe(['Not changed Only the assigned officer or a supervisor adds evidence.'])
        ->and(caeWaiting())->toBe([])
        ->and(caeEvidence())->toBe([]);
});

it('never takes a path the browser sends for a file', function () {
    $waiting = FileUploadConfiguration::storage()->putFile(FileUploadConfiguration::directory(), UploadedFile::fake()->createWithContent('kept.pdf', CAE_PDF));
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    caeNotices();

    $page = new CasePage;
    $page->case = $this->case;
    foreach ([$waiting, [$waiting], 'livewire-tmp/../../.env', null] as $state) {
        expect(fn () => (fn () => $this->addEvidence(Action::make('add_evidence'), ['kind' => 'file', 'file' => $state]))->call($page))->toThrow(Halt::class);
    }

    // a real upload that is gone already: another VM, or swept
    $gone = TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile(
        UploadedFile::fake()->createWithContent('gone.pdf', CAE_PDF), FileUploadConfiguration::disk(),
    )));
    $gone->delete();
    expect(fn () => (fn () => $this->addEvidence(Action::make('add_evidence'), ['kind' => 'file', 'file' => $gone]))->call($page))->toThrow(Halt::class);

    expect(caeNotices())->toBe(array_fill(0, 5, 'Not changed The file is no longer here. Choose it again.'))
        ->and(caeWaiting())->toBe([$waiting])
        ->and(caeEvidence())->toBe([]);

    // the field's state as an array holding the one upload
    $one = TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile(
        UploadedFile::fake()->createWithContent('one.pdf', CAE_PDF), FileUploadConfiguration::disk(),
    )));
    (fn () => $this->addEvidence(Action::make('add_evidence'), ['kind' => 'paper_scan', 'file' => ['upload-key' => $one]]))->call($page);
    expect(caeNotices())->toBe(['Saved'])
        ->and(caeWaiting())->toBe([$waiting])
        ->and(array_map(fn (object $e): string => $e->kind, caeEvidence()))->toBe(['paper_scan']);
});

it('sweeps the temporary uploads a closed dialog left behind', function () {
    $disk = FileUploadConfiguration::storage();
    $old = $disk->putFile(FileUploadConfiguration::directory(), UploadedFile::fake()->createWithContent('old.pdf', CAE_PDF));
    $edge = $disk->putFile(FileUploadConfiguration::directory(), UploadedFile::fake()->createWithContent('edge.pdf', CAE_PDF));
    $new = $disk->putFile(FileUploadConfiguration::directory(), UploadedFile::fake()->createWithContent('new.pdf', CAE_PDF));
    touch($disk->path($old), time() - 16 * 60);
    touch($disk->path($edge), time() - 14 * 60);

    $this->artisan('gms:upload-temp-sweep')->expectsOutput('Deleted 1 temporary uploads older than 15 minutes.')->assertSuccessful();

    expect(caeWaiting())->toEqualCanonicalizing([$edge, $new]);
});

it('refuses a file over 5 MB, and never serves a waiting file back', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_evidence', data: ['kind' => 'file', 'file' => UploadedFile::fake()->create('large.pdf', 5 * 1024 + 1, 'application/pdf')])
        ->assertHasActionErrors(['file']);
    expect(caeEvidence())->toBe([]);

    // both the field and Livewire's own upload check hold the limit
    Livewire::test(CasePage::class, ['case' => $this->case])->mountAction('add_evidence')
        ->assertFormFieldExists('file', fn (FileUpload $field): bool => $field->getMaxSize() === 5120 && ! $field->shouldStoreFiles() && ! $field->isPreviewable());
    expect(FileUploadConfiguration::rules())->toBe(['required', 'file', 'max:5120']);

    $photo = TemporaryUploadedFile::createFromLivewire(basename(FileUploadConfiguration::storeTemporaryFile(
        UploadedFile::fake()->image('notice.png'), FileUploadConfiguration::disk(),
    )));
    expect($photo->isPreviewable())->toBeFalse()
        ->and(fn () => $photo->temporaryUrl())->toThrow(FileNotPreviewableException::class);
});
