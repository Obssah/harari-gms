<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\OpenEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Evidence\UploadEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
| Evidence added by staff (issue #214; staff-console-map.md §3.2
| UploadEvidence; ADR-0011; Q75). Synthetic files only.
*/

const SEU_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

const SEU_PDF = "%PDF-1.4\n% Synthetic scanned intake form\n%%EOF\n";

function seuPng(): string
{
    return base64_decode(SEU_PNG);
}

/** A member of staff with $role, scoped to the region, or to an office the case is not in. */
function seuStaff(string $name, string $role, bool $region = true): StaffUser
{
    $id = test()->staff($name);
    $office = $region ? null : '00000000-0000-7000-8000-000000000ee2';
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $region ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function seuUpload(StaffUser $user, string $bytes = '', EvidenceKind $kind = EvidenceKind::File, ?string $case = null): string
{
    return app(UploadEvidence::class)->handle($user, $case ?? test()->case, 'site visit.png', $bytes === '' ? seuPng() : $bytes, $kind, '192.0.2.80');
}

/** Files already on the case, as if uploaded by $actor ('staff' or 'citizen'). */
function seuExisting(int $count, string $actor): void
{
    for ($i = 0; $i < $count; $i++) {
        $item = (string) DB::scalar(
            "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
             VALUES (?, 'file', encode(sha256(gen_random_uuid()::text::bytea), 'hex'), 'p2v1.synthetic', 'image/png', 1, sha256(gen_random_uuid()::text::bytea), 'evidence-kek', 'synthetic')
             RETURNING id",
            [test()->case],
        );
        DB::insert(
            "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (?, 'uploaded', ?, ?)",
            [$item, $actor, $actor === 'staff' ? test()->officer->id : null],
        );
    }
}

/** @return list<string> the objects in quarantine */
function seuQuarantine(): array
{
    return is_dir(test()->root.'/quarantine') ? glob(test()->root.'/quarantine/*/*/*') : [];
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-staff-evidence-test-'.bin2hex(random_bytes(6));
    $this->store = new FilesystemEvidenceStore($this->root);
    app()->instance(EvidenceStore::class, $this->store);
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a closed clinic.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Seu');
    $this->approver = $this->staff('Approver Seu');
    $this->officer = seuStaff('Officer Seu', 'case_officer');
    $this->supervisor = seuStaff('Supervisor Seu', 'supervisor');
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$this->case, '00000000-0000-7000-8000-000000000ee1', $this->officer->id],
    );
});

afterEach(function () {
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('lets the assigned officer add a file, encrypted, in quarantine, with custody and audit naming them', function () {
    $id = seuUpload($this->officer);
    $row = DB::selectOne("SELECT kind, object_key, mime_type, size_bytes, encode(sha256, 'hex') AS sha256, scan_status, filename_enc FROM evidence.evidence_items WHERE id = ?", [$id]);
    $audit = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, data, host(source_ip) AS ip FROM audit.events WHERE action = 'evidence.uploaded' AND case_id = ?", [$this->case]);

    expect($row)
        ->kind->toBe('file')
        ->mime_type->toBe('image/png')
        ->size_bytes->toBe(strlen(seuPng()))
        ->sha256->toBe(hash('sha256', seuPng()))
        ->scan_status->toBe('pending')
        ->and($row->filename_enc)->toStartWith('p2v1.')->not->toContain('visit')
        ->and($this->store->has(StorageArea::Quarantine, $row->object_key))->toBeTrue()
        ->and(DB::select('SELECT event, actor_kind, actor_staff_id FROM evidence.custody_events WHERE evidence_id = ?', [$id]))
        ->toEqual([(object) ['event' => 'uploaded', 'actor_kind' => 'staff', 'actor_staff_id' => $this->officer->id]])
        ->and($audit)->toEqual((object) [
            'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer',
            'data' => '{"kind": "file", "mime_type": "image/png", "size_bytes": '.strlen(seuPng()).'}', 'ip' => '192.0.2.80',
        ]);
    Bus::assertDispatched(ScanEvidenceJob::class, fn (ScanEvidenceJob $job): bool => $job->evidenceId === $id);
});

it('lets a supervisor add a scanned paper form, and the scan then opens it to staff', function () {
    $id = seuUpload($this->supervisor, SEU_PDF, EvidenceKind::PaperScan);

    expect(DB::scalar('SELECT kind FROM evidence.evidence_items WHERE id = ?', [$id]))->toBe('paper_scan')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'evidence.uploaded' AND case_id = ?", [$this->case]))->toBe('supervisor')
        ->and(app(ScanEvidence::class)->handle($id)->clean)->toBeTrue();

    StaffContext::run($this->officer->id, fn () => DB::select("SELECT access.record_step_up('evidence.download', ?::uuid)", [$this->case]));
    expect(app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::Download, 'court_request'))
        ->bytes->toBe(SEU_PDF)->isOriginal->toBeTrue()->mimeType->toBe('application/pdf');
});

it('refuses anyone else who can see the case, and hides it from those who cannot', function () {
    $other = seuStaff('Other Officer Seu', 'case_officer');
    $head = seuStaff('Office Head Seu', 'office_head');
    $elsewhere = seuStaff('Elsewhere Supervisor Seu', 'supervisor', region: false);
    $excluded = seuStaff('Excluded Supervisor Seu', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    // The other officer holds a case of their own, which is not this one.
    $theirs = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a broken water point.', descriptionLanguage: 'en',
    ), '492108')->caseId;
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$theirs, '00000000-0000-7000-8000-000000000ee1', $other->id],
    );

    expect(fn () => seuUpload($other))->toThrow(TransitionRefused::class)
        ->and(fn () => seuUpload($head))->toThrow(TransitionRefused::class)
        ->and(fn () => seuUpload($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => seuUpload($excluded))->toThrow(CaseNotFound::class)
        ->and(fn () => seuUpload($this->officer, case: '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items'))->toBe(0)
        ->and(seuQuarantine())->toBe([]);
});

it('refuses an officer whose assignment ended or whose account is disabled', function () {
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ?', [$this->case]);
    expect(fn () => seuUpload($this->officer))->toThrow(TransitionRefused::class);

    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$this->case, '00000000-0000-7000-8000-000000000ee1', $this->officer->id],
    );
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->officer->id]);
    expect(fn () => seuUpload($this->officer))->toThrow(TransitionRefused::class);
});

it('takes no new evidence on a closed case', function () {
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(fn () => seuUpload($this->supervisor))->toThrow(TransitionNotAllowed::class)
        ->and(seuQuarantine())->toBe([]);
});

it('takes a file or a paper scan, never a voice note or an unknown kind', function () {
    $call = fn (?string $kind): string => (string) test()->asRole('gms_staff', $this->officer->id, function () use ($kind): string {
        try {
            DB::scalar(
                "SELECT evidence.staff_add_evidence(?::uuid, ?, encode(sha256(gen_random_uuid()::text::bytea), 'hex'), 'p2v1.x', 'image/png', 1, sha256(gen_random_uuid()::text::bytea), 'x', NULL)",
                [$this->case, $kind],
            );

            return 'ok';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });

    expect(fn () => seuUpload($this->officer, kind: EvidenceKind::VoiceNote))->toThrow(EvidenceRefused::class)
        ->and(seuQuarantine())->toBe([])
        ->and($call('voice_note'))->toBe('22023')
        ->and($call(null))->toBe('22023')
        ->and($call('paper_scan'))->toBe('ok');
});

it('caps staff files at 50 per case, apart from the citizen\'s three', function () {
    seuExisting(49, 'staff');
    seuExisting(3, 'citizen');

    seuUpload($this->officer);
    expect(fn () => seuUpload($this->officer))->toThrow(EvidenceRefused::class, 'most files staff can add')
        ->and(DB::scalar("SELECT count(*) FROM evidence.custody_events WHERE event = 'uploaded' AND actor_kind = 'staff'"))->toBe(50);
});

it('leaves the citizen\'s own three files free', function () {
    seuUpload($this->officer);
    seuUpload($this->supervisor);

    foreach ([1, 2, 3] as $n) {
        app(AddEvidence::class)->handle($this->case, $this->proof, "photo {$n}.png", seuPng());
    }
    expect(fn () => app(AddEvidence::class)->handle($this->case, $this->proof, 'photo 4.png', seuPng()))->toThrow(EvidenceRefused::class);
});

it('lets only staff call it', function () {
    $callers = array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_function_privilege(r.rolname, 'evidence.staff_add_evidence(uuid, text, text, text, text, bigint, bytea, text, inet)', 'EXECUTE')
         ORDER BY r.rolname",
    ), 'rolname');

    expect($callers)->toBe(['gms_staff']);
});
