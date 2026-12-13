<?php

use App\Actions\Evidence\UploadEvidence;
use App\Actions\Intake\RegisterAssistedCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
| The paper form's scan, added at the desk by the clerk who filed the case
| (screen C14 part d; issue #574; Q176). Synthetic offices, staff, files and
| complaints only.
*/

const DSC_PDF = "%PDF-1.4\n% Synthetic scanned intake form\n%%EOF\n";

function dscStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function dscFile(StaffUser $clerk): string
{
    return app(RegisterAssistedCase::class)->handle(
        $clerk,
        new Submission(channel: 'paper', locale: 'am', description: 'Synthetic paper form handed in at the desk: no answer from the land office.',
            descriptionLanguage: 'am', atDesk: true),
        '492107', test()->office, true, null, '192.0.2.121', null,
    )->caseId;
}

function dscAdd(?StaffUser $clerk = null, ?string $case = null, EvidenceKind $kind = EvidenceKind::PaperScan): string
{
    return app(UploadEvidence::class)->atDesk($clerk ?? test()->clerk, $case ?? test()->case, 'intake form.pdf', DSC_PDF, $kind, '192.0.2.122');
}

/** intake.add_desk_evidence as gms_staff for $user; the SQLSTATE, or '' when it passes. */
function dscCall(StaffUser $user, ?string $kind = 'paper_scan'): string
{
    try {
        test()->asRole('gms_staff', $user->id, fn () => DB::select(
            "SELECT intake.add_desk_evidence(?::uuid, ?, encode(sha256(gen_random_uuid()::text::bytea), 'hex'), 'p2v1.x', 'application/pdf', 1, sha256(gen_random_uuid()::text::bytea), 'x', NULL)",
            [test()->case, $kind],
        ));

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

/** Moves the desk record of the case back by $interval, past its guard. */
function dscBackdate(string $interval): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE intake.assisted_intakes SET recorded_at = clock_timestamp() - ?::interval WHERE case_id = ?', [$interval, test()->case]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

/** Files already on the case, as if uploaded by $staff. */
function dscExisting(int $count, StaffUser $staff): void
{
    for ($i = 0; $i < $count; $i++) {
        $item = (string) DB::scalar(
            "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
             VALUES (?, 'paper_scan', encode(sha256(gen_random_uuid()::text::bytea), 'hex'), 'p2v1.synthetic', 'application/pdf', 1, sha256(gen_random_uuid()::text::bytea), 'evidence-kek', 'synthetic')
             RETURNING id",
            [test()->case],
        );
        DB::insert("INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (?, 'uploaded', 'staff', ?)", [$item, $staff->id]);
    }
}

/** @return list<string> the objects in quarantine */
function dscQuarantine(): array
{
    return is_dir(test()->root.'/quarantine') ? glob(test()->root.'/quarantine/*/*/*') : [];
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-desk-evidence-test-'.bin2hex(random_bytes(6));
    $this->store = new FilesystemEvidenceStore($this->root);
    app()->instance(EvidenceStore::class, $this->store);
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });

    $this->granter = $this->staff('Granter Dsc');
    $this->approver = $this->staff('Approver Dsc');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DSC-A', 'Synthetic office A') RETURNING id");
    $this->clerk = dscStaff('Clerk Dsc', 'intake_clerk', $this->office);
    $this->otherClerk = dscStaff('Other Clerk Dsc', 'intake_clerk', $this->office);
    $this->supervisor = dscStaff('Supervisor Dsc', 'supervisor', null);
    $this->case = dscFile($this->clerk);
});

afterEach(function () {
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('lets the filing clerk add the scan, sealed in quarantine, with custody and audit saying it was at the desk', function () {
    $id = dscAdd();
    $row = DB::selectOne("SELECT case_id, kind, object_key, mime_type, size_bytes, encode(sha256, 'hex') AS sha256, scan_status, filename_enc FROM evidence.evidence_items WHERE id = ?", [$id]);
    $audit = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'evidence.uploaded' AND case_id = ?", [$this->case]);

    expect($row)
        ->case_id->toBe($this->case)
        ->kind->toBe('paper_scan')
        ->mime_type->toBe('application/pdf')
        ->size_bytes->toBe(strlen(DSC_PDF))
        ->sha256->toBe(hash('sha256', DSC_PDF))
        ->scan_status->toBe('pending')
        ->and($row->filename_enc)->toStartWith('p2v1.')->not->toContain('intake')
        ->and($this->store->has(StorageArea::Quarantine, $row->object_key))->toBeTrue()
        ->and(DB::select('SELECT event, actor_kind, actor_staff_id FROM evidence.custody_events WHERE evidence_id = ?', [$id]))
        ->toEqual([(object) ['event' => 'uploaded', 'actor_kind' => 'staff', 'actor_staff_id' => $this->clerk->id]])
        ->and($audit)->toEqual((object) [
            'actor_kind' => 'staff', 'actor_ref' => $this->clerk->id, 'actor_role' => 'intake_clerk', 'subject' => 'evidence.evidence_items:'.$id,
            'data' => '{"at": "desk", "kind": "paper_scan", "mime_type": "application/pdf", "size_bytes": '.strlen(DSC_PDF).'}', 'ip' => '192.0.2.122',
        ]);
    Bus::assertDispatched(ScanEvidenceJob::class, fn (ScanEvidenceJob $job): bool => $job->evidenceId === $id);

    expect(DB::scalar('SELECT kind FROM evidence.evidence_items WHERE id = ?', [dscAdd(kind: EvidenceKind::File)]))->toBe('file')
        ->and(DB::scalar('SELECT kind FROM evidence.evidence_items WHERE id = ?', [app(UploadEvidence::class)->atDesk($this->clerk, $this->case, 'form.pdf', DSC_PDF.'%2')]))->toBe('paper_scan');
});

it('refuses another clerk, a supervisor, a disabled clerk and a case not filed at the desk, and keeps nothing', function () {
    $error = 'Only the clerk who filed the case adds its scan, within 30 minutes.';

    expect(fn () => dscAdd($this->otherClerk))->toThrow(TransitionRefused::class, $error)
        ->and(fn () => dscAdd($this->supervisor))->toThrow(TransitionRefused::class, $error)
        ->and(fn () => dscAdd(case: '00000000-0000-7000-8000-000000000999'))->toThrow(TransitionRefused::class, $error);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->clerk->id]);
    expect(fn () => dscAdd())->toThrow(TransitionRefused::class, $error)
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items'))->toBe(0)
        ->and(dscQuarantine())->toBe([]);
});

it('closes the window 30 minutes after filing', function () {
    dscBackdate('29 minutes');
    dscAdd();

    dscBackdate('31 minutes');
    expect(fn () => dscAdd())->toThrow(TransitionRefused::class)
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items'))->toBe(1);
});

it('takes no new evidence on a closed case', function () {
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = clock_timestamp() WHERE id = ?", [$this->case]);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(fn () => dscAdd())->toThrow(TransitionNotAllowed::class, 'A closed case takes no new evidence.')
        ->and(dscQuarantine())->toBe([]);
});

it('takes a file or a paper scan, never a voice note or an unknown kind', function () {
    expect(fn () => dscAdd(kind: EvidenceKind::VoiceNote))->toThrow(EvidenceRefused::class)
        ->and(dscCall($this->clerk, 'voice_note'))->toBe('22023')
        ->and(dscCall($this->clerk, null))->toBe('22023')
        ->and(dscCall($this->clerk, 'file'))->toBe('')
        ->and(dscCall($this->otherClerk))->toBe('42501');
});

it('caps the clerk at 10 files on the filing', function () {
    dscExisting(9, $this->clerk);
    dscExisting(5, $this->supervisor);

    dscAdd();
    expect(fn () => dscAdd())->toThrow(EvidenceRefused::class, 'This filing already holds the most files the desk can add.')
        ->and(DB::scalar('SELECT intake.desk_file_cap()'))->toBe(10);
});

it('counts the clerk\'s files towards the 50 staff may add to a case', function () {
    dscExisting(49, $this->supervisor);

    dscAdd();
    expect(fn () => dscAdd())->toThrow(EvidenceRefused::class, 'most files the desk can add');
});

it('lets only staff call it', function () {
    foreach (['intake.add_desk_evidence(uuid, text, text, text, text, bigint, bytea, text, inet)', 'intake.desk_file_cap()'] as $function) {
        $callers = array_column(DB::select(
            "SELECT r.rolname FROM pg_roles r
             WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
               AND has_function_privilege(r.rolname, ?, 'EXECUTE')
             ORDER BY r.rolname",
            [$function],
        ), 'rolname');

        expect($callers)->toBe(['gms_staff']);
    }
});
