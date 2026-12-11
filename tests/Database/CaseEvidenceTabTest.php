<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ListCaseEvidence;
use App\Actions\Evidence\OpenEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Evidence\UploadEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceAccessRefused;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
| The Evidence tab and who opens evidence (issue #216;
| staff-console-map.md §3.2, §6; ADR-0011; Q76). Synthetic files only.
*/

const CET_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

const CET_OFFICE = '00000000-0000-7000-8000-000000000ee1';

function cetPng(): string
{
    return base64_decode(CET_PNG);
}

/** A member of staff with $role, scoped to the region. */
function cetStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function cetCase(string $pin): string
{
    return app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a closed office.', descriptionLanguage: 'en',
    ), $pin)->caseId;
}

function cetAssign(string $case, StaffUser $officer): void
{
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$case, CET_OFFICE, $officer->id],
    );
}

function cetAppeal(string $case, ?StaffUser $holder): void
{
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)",
        [$case, $holder?->id],
    );
}

/**
 * The Evidence tab as $user sees it, under the staff role and its row
 * security.
 *
 * @return list<array<string, mixed>>
 */
function cetList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListCaseEvidence::class)->handle($user, $case ?? test()->case));
}

/** Whether $user may view the case's clean item: 'ok', or the class of what was thrown. */
function cetView(StaffUser $user): string
{
    try {
        app(OpenEvidence::class)->handle($user, test()->item, EvidenceAccess::View);

        return 'ok';
    } catch (Throwable $e) {
        return $e::class;
    }
}

beforeEach(function () {
    Bus::fake();
    $this->root = sys_get_temp_dir().'/gms-evidence-tab-test-'.bin2hex(random_bytes(6));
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
        channel: 'web', locale: 'om', description: 'Synthetic test complaint with a photo of a notice.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;

    $this->granter = $this->staff('Granter Cet');
    $this->approver = $this->staff('Approver Cet');
    $this->officer = cetStaff('Officer Cet', 'case_officer');
    $this->supervisor = cetStaff('Supervisor Cet', 'supervisor');
    cetAssign($this->case, $this->officer);

    $this->item = app(AddEvidence::class)->handle($this->case, $registered->proof, 'notice photo.png', cetPng());
    app(ScanEvidence::class)->handle($this->item);
});

afterEach(function () {
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('lists the items on a case in upload order, with who added them, and never a file name or key', function () {
    $staffItem = app(UploadEvidence::class)->handle($this->supervisor, $this->case, 'site visit.png', cetPng());
    $list = cetList($this->officer);

    expect($list)->toHaveCount(2)
        ->and(array_column($list, 'id'))->toBe([$this->item, $staffItem])
        ->and(array_keys($list[0]))->toBe([
            'id', 'kind', 'mime_type', 'size_bytes', 'sha256', 'scan_status', 'has_safe_copy', 'shredded',
            'uploaded_by', 'uploader_staff_id', 'uploader_name', 'created_at',
        ])
        ->and($list[0])->toMatchArray([
            'kind' => 'file', 'mime_type' => 'image/png', 'size_bytes' => strlen(cetPng()), 'sha256' => hash('sha256', cetPng()),
            'scan_status' => 'clean', 'has_safe_copy' => true, 'shredded' => false,
            'uploaded_by' => 'citizen', 'uploader_staff_id' => null, 'uploader_name' => null,
        ])
        ->and($list[1])->toMatchArray([
            'scan_status' => 'pending', 'has_safe_copy' => false, 'shredded' => false,
            'uploaded_by' => 'staff', 'uploader_staff_id' => $this->supervisor->id, 'uploader_name' => 'Supervisor Cet',
        ])
        ->and(json_encode($list))->not->toContain('notice')->not->toContain('visit')->not->toContain('p2v1.');
});

it('lists the tab to everyone who can see the case, and hides the case from the rest', function () {
    $head = cetStaff('Office Head Cet', 'office_head');
    $excluded = cetStaff('Excluded Officer Cet', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    $other = cetCase('492108');

    expect(cetList($head))->toHaveCount(1)
        ->and(cetList($this->officer, $other))->toBe([])
        ->and(fn () => cetList($excluded))->toThrow(CaseNotFound::class)
        ->and(fn () => cetList($this->officer, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class);
});

it('opens evidence to the assigned officer and a supervisor only', function () {
    $head = cetStaff('Office Head Cet', 'office_head');
    $unassigned = cetStaff('Unassigned Officer Cet', 'case_officer');
    $elsewhere = cetStaff('Elsewhere Officer Cet', 'case_officer');
    cetAssign(cetCase('492108'), $elsewhere);

    expect(cetView($this->officer))->toBe('ok')
        ->and(cetView($this->supervisor))->toBe('ok')
        ->and(cetView($head))->toBe(EvidenceAccessRefused::class)
        ->and(cetView($unassigned))->toBe(EvidenceAccessRefused::class)
        ->and(cetView($elsewhere))->toBe(EvidenceAccessRefused::class);
});

it('refuses an officer whose assignment ended or whose account is disabled, and a supervisor out of office', function () {
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ?', [$this->case]);
    expect(cetView($this->officer))->toBe(EvidenceAccessRefused::class);

    cetAssign($this->case, $this->officer);
    expect(cetView($this->officer))->toBe('ok');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->officer->id]);
    expect(cetView($this->officer))->toBe(EvidenceAccessRefused::class);

    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->supervisor->id]);
    expect(cetView($this->supervisor))->toBe(EvidenceAccessRefused::class);
});

it('opens evidence to the appellate officer who holds the case\'s appeal, while that role is in force', function () {
    $holder = cetStaff('Appellate Holder Cet', 'appellate_officer');
    $colleague = cetStaff('Appellate Colleague Cet', 'appellate_officer');
    $elsewhere = cetStaff('Appellate Elsewhere Cet', 'appellate_officer');
    cetAppeal($this->case, $holder);
    cetAppeal(cetCase('492108'), $elsewhere);

    expect(cetView($holder))->toBe('ok')
        ->and(cetView($colleague))->toBe(EvidenceAccessRefused::class)
        ->and(cetView($elsewhere))->toBe(EvidenceAccessRefused::class);

    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$holder->id]);
    expect(cetView($holder))->toBe(EvidenceAccessRefused::class);
});

it('refuses before any custody, audit or step-up is spent', function () {
    $head = cetStaff('Office Head Cet', 'office_head');
    StaffContext::run($head->id, fn () => DB::select("SELECT access.record_step_up('evidence.download', ?::uuid)", [$this->case]));
    $before = DB::scalar("SELECT count(*) FROM audit.events WHERE action LIKE 'evidence.%'");

    expect(fn () => app(OpenEvidence::class)->handle($head, $this->item, EvidenceAccess::Download, 'court_request'))->toThrow(EvidenceAccessRefused::class)
        ->and(DB::scalar("SELECT count(*) FROM evidence.custody_events WHERE evidence_id = ? AND event IN ('viewed', 'downloaded')", [$this->item]))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action LIKE 'evidence.%'"))->toBe($before)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND used_at IS NULL', [$head->id]))->toBe(1);
});
