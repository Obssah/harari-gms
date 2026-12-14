<?php

use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Filament\Pages\CasePage;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The system actor (staff-console-map.md §8 item 9; issue #598). The one
| job a staff page starts is the evidence scan: adding a file on C05 (or
| a paper scan on the C14 desk, through the same UploadEvidence) queues
| ScanEvidenceJob. The job carries the item's id and nothing of the person
| or their session. It runs on the worker as gms_worker, the system actor,
| and cannot run as the person. The audit log records both: the upload by
| the person, with their role and address, and the scan by the system,
| with neither, on the same item. Synthetic files only.
*/

const PJS_PDF = "%PDF-1.4\n% Synthetic scanned site visit\n%%EOF\n";

/** A staff member who can sign in, with $role across the region. */
function pjsStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-pjs';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

/** The officer adds a file on C05, as the site does; returns the job it queued. */
function pjsAddOnThePage(): ScanEvidenceJob
{
    DB::statement('SET ROLE gms_staff');
    test()->actingAs(test()->officer);
    Livewire::test(CasePage::class, ['case' => test()->case])
        ->callAction('add_evidence', data: ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('Site visit Abebe.pdf', PJS_PDF)])
        ->assertHasNoActionErrors();
    DB::statement('RESET ROLE');

    $jobs = Bus::dispatched(ScanEvidenceJob::class);
    expect($jobs)->toHaveCount(1);

    return $jobs->first();
}

/** Runs $job on a connection with no person signed in, as $role. */
function pjsRun(ScanEvidenceJob $job, string $role, ?string $staffId = null): void
{
    DB::transaction(function () use ($job, $role, $staffId): void {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        try {
            $job->handle(app(ScanEvidence::class));
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

/** @return list<object> the audit events about item $id, oldest first */
function pjsAudit(string $id): array
{
    return DB::select(
        'SELECT action, actor_kind, actor_ref::text AS actor_ref, actor_role, host(source_ip) AS ip FROM audit.events WHERE subject = ? ORDER BY id',
        ['evidence.evidence_items:'.$id],
    );
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-page-job-test-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });

    $this->case = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a closed health post.', descriptionLanguage: 'en',
    ), '492307')->caseId;

    $this->granter = $this->staff('Granter Pjs');
    $this->approver = $this->staff('Approver Pjs');
    $this->officer = pjsStaff('officer.pjs@gms.invalid', 'case_officer');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-PJS-A', 'Synthetic Office Pjs') RETURNING id");
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $office, $this->officer->id]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('queues a job that carries the item and nothing of the person', function () {
    $job = pjsAddOnThePage();
    $id = (string) DB::scalar('SELECT id FROM evidence.evidence_items WHERE case_id = ?', [$this->case]);
    $payload = serialize($job);

    expect($job->evidenceId)->toBe($id)
        ->and($job->queue)->toBe(ScanEvidenceJob::QUEUE)
        ->and($payload)->toContain($id)
        ->not->toContain($this->officer->id)
        ->not->toContain('officer.pjs')
        ->not->toContain($this->case)
        ->not->toContain('Site visit')
        ->not->toContain('Abebe');
});

it('runs the job as the system actor, and the audit log records the person and the system', function () {
    $job = pjsAddOnThePage();
    pjsRun($job, 'gms_worker');

    expect(DB::scalar('SELECT scan_status FROM evidence.evidence_items WHERE id = ?', [$job->evidenceId]))->toBe('clean')
        ->and(pjsAudit($job->evidenceId))->toEqual([
            (object) ['action' => 'evidence.uploaded', 'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'ip' => '127.0.0.1'],
            (object) ['action' => 'evidence.scanned', 'actor_kind' => 'system', 'actor_ref' => null, 'actor_role' => null, 'ip' => null],
        ])
        ->and(DB::select('SELECT event, actor_kind, actor_staff_id::text AS staff FROM evidence.custody_events WHERE evidence_id = ? ORDER BY occurred_at, event', [$job->evidenceId]))->toEqual([
            (object) ['event' => 'uploaded', 'actor_kind' => 'staff', 'staff' => $this->officer->id],
            (object) ['event' => 'scanned', 'actor_kind' => 'system', 'staff' => null],
        ]);
});

it('cannot run the job as the person who started it', function () {
    $job = pjsAddOnThePage();

    expect(fn () => pjsRun($job, 'gms_staff', $this->officer->id))->toThrow(QueryException::class, 'permission denied')
        ->and(DB::scalar('SELECT scan_status FROM evidence.evidence_items WHERE id = ?', [$job->evidenceId]))->toBe('pending')
        ->and(array_column(pjsAudit($job->evidenceId), 'action'))->toBe(['evidence.uploaded']);
});

it('lets only the worker role read an item for scanning and record the scan', function () {
    $runners = DB::select(<<<'SQL'
        SELECT p.proname AS function, string_agg(r.rolname, ',' ORDER BY r.rolname) AS roles
        FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        CROSS JOIN pg_roles r
        WHERE n.nspname = 'evidence' AND p.proname IN ('record_scan', 'scan_input')
          AND NOT r.rolsuper AND r.oid <> p.proowner AND r.rolname NOT LIKE 'pg\_%'
          AND has_function_privilege(r.oid, p.oid, 'EXECUTE')
        GROUP BY p.proname
        ORDER BY p.proname
        SQL);

    expect($runners)->toEqual([
        (object) ['function' => 'record_scan', 'roles' => 'gms_worker'],
        (object) ['function' => 'scan_input', 'roles' => 'gms_worker'],
    ]);
});

it('has no other job a staff page could start', function () {
    $jobs = array_map('basename', glob(base_path('app/Jobs/*.php')) ?: []);

    $dispatchers = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        // $this->dispatch() on a page is a Livewire browser event (the sound player, ADR-0038), not a job.
        $code = str_replace('$this->dispatch(', '', (string) file_get_contents($file->getPathname()));
        if ($file->getExtension() === 'php' && preg_match('/\bBus::dispatch|::dispatch\(|\bdispatch\(/', $code) === 1) {
            $dispatchers[] = substr($file->getPathname(), strlen(base_path()) + 1);
        }
    }
    sort($dispatchers);

    expect($jobs)->toBe(['ScanEvidenceJob.php'])
        ->and($dispatchers)->toBe([
            'app/Actions/Citizen/AddEvidence.php',
            'app/Actions/Evidence/SweepPendingScans.php',
            'app/Actions/Evidence/UploadEvidence.php',
        ]);
});
