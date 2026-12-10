<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\OpenEvidence;
use App\Actions\Evidence\RecordScanResult;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Evidence records, encrypted storage and the chain of custody (issue #70;
| ADR-0011; data-model.md §3.5). Synthetic files only.
*/

const EV_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

function evPng(): string
{
    return base64_decode(EV_PNG);
}

function evStaff(string $name, string $role = 'case_officer'): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** @return list<string> */
function evCustody(string $evidenceId): array
{
    return array_map(
        fn (object $e): string => trim("{$e->event} {$e->actor_kind} {$e->reason}"),
        DB::select('SELECT event, actor_kind, reason FROM evidence.custody_events WHERE evidence_id = ? ORDER BY id', [$evidenceId]),
    );
}

/** The message of the error $callback raises, in its own savepoint; '' if none. */
function evError(Closure $callback): string
{
    DB::beginTransaction();

    try {
        $callback();
        DB::commit();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return $e->getMessage();
    }
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/gms-evidence-test-'.bin2hex(random_bytes(6));
    $this->store = new FilesystemEvidenceStore($this->root);
    app()->instance(EvidenceStore::class, $this->store);

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint with a photo of the notice.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Ev');
    $this->approver = $this->staff('Approver Ev');
    $this->officer = evStaff('Officer Ev');
});

afterEach(function () {
    if (is_dir($this->root)) {
        exec('rm -rf '.escapeshellarg($this->root));
    }
});

it('stores only ciphertext, in quarantine, with the plaintext hash and an encrypted name', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, '../../notice photo.png', evPng());
    $row = DB::selectOne("SELECT object_key, mime_type, size_bytes, encode(sha256, 'hex') AS sha256, scan_status, filename_enc, key_id FROM evidence.evidence_items WHERE id = ?", [$id]);

    expect($row)
        ->mime_type->toBe('image/png')
        ->size_bytes->toBe(strlen(evPng()))
        ->sha256->toBe(hash('sha256', evPng()))
        ->scan_status->toBe('pending')
        ->key_id->toBe('evidence-kek')
        ->and($row->filename_enc)->toStartWith('p2v1.')->not->toContain('notice')
        ->and($this->store->has(StorageArea::Quarantine, $row->object_key))->toBeTrue()
        ->and($this->store->has(StorageArea::Evidence, $row->object_key))->toBeFalse()
        ->and($this->store->get(StorageArea::Quarantine, $row->object_key))->not->toContain(substr(evPng(), 8, 16))
        ->and(evCustody($id))->toBe(['uploaded citizen'])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'evidence.uploaded' AND case_id = ? AND actor_ref IS NULL AND source_ip IS NULL", [$this->case]))->toBe(1);
});

it('decides the type from the bytes and refuses anything off the allow-list', function (string $bytes) {
    expect(fn () => app(AddEvidence::class)->handle($this->case, $this->proof, 'photo.png', $bytes))->toThrow(EvidenceRefused::class)
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items'))->toBe(0)
        ->and(is_dir($this->root.'/quarantine') ? glob($this->root.'/quarantine/*/*/*') : [])->toBe([]);
})->with([
    'html' => '<html><script>alert(1)</script></html>',
    'svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
    'exe' => "MZ\x90\x00".str_repeat("\0", 60),
    'plain text' => 'Synthetic note.',
    'empty' => '',
    'too large' => "%PDF-1.4\n".str_repeat('0', 5 * 1024 * 1024),
]);

it('takes evidence only with the proof, on an open case, up to three files (Q45)', function () {
    $add = fn () => app(AddEvidence::class)->handle($this->case, $this->proof, 'p.png', evPng());

    expect(fn () => app(AddEvidence::class)->handle($this->case, 'r.1.x', 'p.png', evPng()))->toThrow(CaseNotFound::class);

    $add();
    $add();
    $add();
    expect($add)->toThrow(EvidenceRefused::class);

    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect($add)->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items'))->toBe(3)
        ->and(count(glob($this->root.'/quarantine/*/*/*')))->toBe(3);
});

it('moves a clean item out of quarantine, once; a failed one stays there', function () {
    $clean = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $bad = app(AddEvidence::class)->handle($this->case, $this->proof, 'b.png', evPng());
    $keys = fn (string $id): string => (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$id]);

    app(RecordScanResult::class)->handle($clean, true, true);
    app(RecordScanResult::class)->handle($bad, false, true);

    expect($this->store->has(StorageArea::Evidence, $keys($clean)))->toBeTrue()
        ->and($this->store->has(StorageArea::Quarantine, $keys($clean)))->toBeFalse()
        ->and($this->store->has(StorageArea::Quarantine, $keys($bad)))->toBeTrue()
        ->and(DB::selectOne('SELECT scan_status, metadata_stripped FROM evidence.evidence_items WHERE id = ?', [$bad]))
        ->scan_status->toBe('quarantined')->metadata_stripped->toBeFalse()
        ->and(evCustody($clean))->toBe(['uploaded citizen', 'scanned system clean'])
        ->and(evCustody($bad))->toBe(['uploaded citizen', 'scanned system quarantined'])
        ->and(fn () => app(RecordScanResult::class)->handle($clean, true))->toThrow(EvidenceNotReady::class)
        ->and(fn () => app(RecordScanResult::class)->handle('00000000-0000-7000-8000-00000000e999', true))->toThrow(EvidenceNotFound::class);
});

it('lets staff view a clean item and checks it against the upload hash', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, "notice\u{202E}gnp.exe", evPng());

    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View))->toThrow(EvidenceNotReady::class);

    app(RecordScanResult::class)->handle($id, true);
    $opened = app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View, 'review', '10.20.0.7');

    expect($opened)
        ->bytes->toBe(evPng())
        ->mimeType->toBe('image/png')
        ->filename->toBe('noticegnp.exe')
        ->sha256->toBe(hash('sha256', evPng()))
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean', 'viewed staff review'])
        ->and(DB::selectOne("SELECT actor_ref, host(source_ip) AS ip FROM audit.events WHERE action = 'evidence.viewed'"))
        ->actor_ref->toBe($this->officer->id)->ip->toBe('10.20.0.7');
});

it('needs a step-up grant for this case to download, and spends it', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    app(RecordScanResult::class)->handle($id, true);
    $download = fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::Download, 'court_request');

    expect($download)->toThrow(StepUpRequired::class);

    StaffContext::run($this->officer->id, fn () => DB::select("SELECT access.record_step_up('evidence.download', ?::uuid)", [$this->case]));

    expect($download()->bytes)->toBe(evPng())
        ->and($download)->toThrow(StepUpRequired::class)
        ->and(DB::scalar("SELECT count(*) FROM evidence.custody_events WHERE evidence_id = ? AND event = 'downloaded' AND step_up_grant_id IS NOT NULL", [$id]))->toBe(1);
});

it('hides items on cases the person cannot see', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    app(RecordScanResult::class)->handle($id, true);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View))->toThrow(EvidenceNotFound::class)
        ->and(fn () => app(OpenEvidence::class)->handle($this->officer, '00000000-0000-7000-8000-00000000e999', EvidenceAccess::View))->toThrow(EvidenceNotFound::class)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM evidence.evidence_items')))->toBe(0)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM evidence.custody_events')))->toBe(0)
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean']);
});

it('opens nothing for a session with no signed-in member of staff', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    app(RecordScanResult::class)->handle($id, true);

    expect(evError(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT * FROM evidence.record_access(?::uuid, 'viewed', NULL, NULL)", [$id]))))
        ->toContain('no such evidence');
});

it('notices an object that was swapped or altered in the store', function () {
    $a = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $b = app(AddEvidence::class)->handle($this->case, $this->proof, 'b.png', evPng());
    app(RecordScanResult::class)->handle($a, true);
    app(RecordScanResult::class)->handle($b, true);
    [$keyA, $keyB] = array_map(fn (string $id): string => (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$id]), [$a, $b]);

    $this->store->put(StorageArea::Evidence, $keyA, $this->store->get(StorageArea::Evidence, $keyB));
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $a, EvidenceAccess::View))->toThrow(EvidenceTampered::class);

    $object = $this->store->get(StorageArea::Evidence, $keyB);
    $object[20] = chr(ord($object[20]) ^ 1);
    $this->store->put(StorageArea::Evidence, $keyB, $object);
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $b, EvidenceAccess::View))->toThrow(EvidenceTampered::class);

    $c = app(AddEvidence::class)->handle($this->case, $this->proof, 'c.png', evPng());
    app(RecordScanResult::class)->handle($c, true);
    DB::update("UPDATE evidence.evidence_items SET sha256 = decode(repeat('00', 32), 'hex') WHERE id = ?", [$c]);
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $c, EvidenceAccess::View))->toThrow(EvidenceTampered::class);
});

it('keeps custody events append-only and the tables closed to direct writes', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());

    expect(evError(fn () => DB::update("UPDATE evidence.custody_events SET event = 'viewed' WHERE evidence_id = ?", [$id])))->toContain('append-only')
        ->and(evError(fn () => DB::delete('DELETE FROM evidence.custody_events WHERE evidence_id = ?', [$id])))->toContain('append-only')
        ->and(evError(fn () => DB::insert("INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (?, 'downloaded', 'staff', ?)", [$id, $this->officer->id])))->toContain('custody_download_needs_step_up')
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::update("UPDATE evidence.evidence_items SET scan_status = 'clean'"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT evidence.record_scan(?::uuid, true, true)', [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::scalar('SELECT evidence.record_scan(?::uuid, true, true)', [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select("SELECT * FROM evidence.record_access(?::uuid, 'viewed', NULL, NULL)", [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM evidence.evidence_items'))))->toBeTrue();
});

it('lets the worker record a scan as gms_worker', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());

    expect($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT evidence.record_scan(?::uuid, true, false)', [$id])))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('turns a bad SQL state into the plain query exception', function () {
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, 'not-a-uuid', EvidenceAccess::View))->toThrow(QueryException::class);
});
