<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\OpenEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Evidence\EvidenceAccess;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\EvidenceNotReady;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Evidence\EvidenceTampered;
use App\Domain\Evidence\EvidenceType;
use App\Domain\Evidence\ScannerUnavailable;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
| Evidence records, encrypted storage and the chain of custody (issue #70;
| ADR-0011; data-model.md §3.5). Synthetic files only.
*/

const EV_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

const EV_MARKER = 'GMS-SYNTHETIC-MALWARE-MARKER';

function evPng(): string
{
    return base64_decode(EV_PNG);
}

/** A PDF the fake scanner flags. */
function evBadPdf(): string
{
    return "%PDF-1.4\n% ".EV_MARKER."\n%%EOF\n";
}

function evScan(string $evidenceId): ScanVerdict
{
    return app(ScanEvidence::class)->handle($evidenceId);
}

function evKey(string $evidenceId, string $column = 'object_key'): string
{
    return (string) DB::scalar("SELECT {$column} FROM evidence.evidence_items WHERE id = ?", [$evidenceId]);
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
    // These tests run the scan themselves; the queued scan is EvidenceScanJobTest's.
    Bus::fake([ScanEvidenceJob::class]);

    $this->root = sys_get_temp_dir().'/gms-evidence-test-'.bin2hex(random_bytes(6));
    $this->store = new FilesystemEvidenceStore($this->root);
    app()->instance(EvidenceStore::class, $this->store);

    // Flags the synthetic marker; with $down set, gives no verdict.
    $this->scanner = new class implements MalwareScanner
    {
        public bool $down = false;

        public function scan(string $bytes): ScanVerdict
        {
            if ($this->down) {
                throw new ScannerUnavailable('clamd is down (test).');
            }

            return str_contains($bytes, EV_MARKER) ? ScanVerdict::infected('Synthetic.Marker') : ScanVerdict::clean();
        }
    };
    app()->instance(MalwareScanner::class, $this->scanner);

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint with a photo of the notice.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    $this->granter = $this->staff('Granter Ev');
    $this->approver = $this->staff('Approver Ev');
    $this->officer = evStaff('Officer Ev');
    // Only the assigned officer or a supervisor opens evidence (Q76).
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

it('scans an item once: a clean image gets a safe copy, a flagged file stays in quarantine', function () {
    $clean = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $bad = app(AddEvidence::class)->handle($this->case, $this->proof, 'b.pdf', evBadPdf());

    expect(evScan($clean)->clean)->toBeTrue()
        ->and(evScan($bad)->finding)->toBe('Synthetic.Marker');

    expect($this->store->has(StorageArea::Evidence, evKey($clean)))->toBeTrue()
        ->and($this->store->has(StorageArea::Quarantine, evKey($clean)))->toBeFalse()
        ->and($this->store->has(StorageArea::Evidence, evKey($clean, 'safe_object_key')))->toBeTrue()
        ->and($this->store->has(StorageArea::Quarantine, evKey($bad)))->toBeTrue()
        ->and(DB::selectOne('SELECT scan_status, metadata_stripped, safe_mime_type FROM evidence.evidence_items WHERE id = ?', [$clean]))
        ->scan_status->toBe('clean')->metadata_stripped->toBeTrue()->safe_mime_type->toBe('image/png')
        ->and(DB::selectOne('SELECT scan_status, scan_finding, safe_object_key FROM evidence.evidence_items WHERE id = ?', [$bad]))
        ->scan_status->toBe('quarantined')->scan_finding->toBe('Synthetic.Marker')->safe_object_key->toBeNull()
        ->and(evCustody($clean))->toBe(['uploaded citizen', 'scanned system clean_safe_copy'])
        ->and(evCustody($bad))->toBe(['uploaded citizen', 'scanned system quarantined'])
        ->and(DB::scalar("SELECT data->>'finding' FROM audit.events WHERE action = 'evidence.scanned' AND subject = ?", ['evidence.evidence_items:'.$bad]))->toBe('Synthetic.Marker')
        ->and(fn () => evScan($clean))->toThrow(EvidenceNotReady::class)
        ->and(fn () => evScan('00000000-0000-7000-8000-00000000e999'))->toThrow(EvidenceNotFound::class);
});

it('leaves the item pending when the scanner gives no verdict', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $this->scanner->down = true;

    expect(fn () => evScan($id))->toThrow(ScannerUnavailable::class)
        ->and(evKey($id, 'scan_status'))->toBe('pending')
        ->and($this->store->has(StorageArea::Quarantine, evKey($id)))->toBeTrue()
        ->and(is_dir($this->root.'/evidence') ? glob($this->root.'/evidence/*/*/*') : [])->toBe([]);

    $this->scanner->down = false;
    expect(evScan($id)->clean)->toBeTrue();
});

it('quarantines an object that is not what the filer sent', function () {
    $swapped = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $other = app(AddEvidence::class)->handle($this->case, $this->proof, 'b.png', evPng());
    $this->store->put(StorageArea::Quarantine, evKey($swapped), $this->store->get(StorageArea::Quarantine, evKey($other)));
    DB::update("UPDATE evidence.evidence_items SET sha256 = decode(repeat('00', 32), 'hex') WHERE id = ?", [$other]);

    expect(evScan($swapped)->finding)->toBe(ScanEvidence::FINDING_UNDECRYPTABLE)
        ->and(evScan($other)->finding)->toBe(ScanEvidence::FINDING_HASH_MISMATCH)
        ->and(evKey($swapped, 'scan_status'))->toBe('quarantined')
        ->and(evKey($other, 'scan_status'))->toBe('quarantined');
});

it('lets staff view the safe copy, never the original', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, "notice\u{202E}gnp.exe", evPng());

    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View))->toThrow(EvidenceNotReady::class);

    evScan($id);
    $opened = app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View, 'review', '10.20.0.7');

    expect($opened)
        ->isOriginal->toBeFalse()
        ->mimeType->toBe('image/png')
        ->filename->toBe('noticegnp.exe')
        ->sha256->toBe(hash('sha256', $opened->bytes))
        ->and($opened->bytes)->toStartWith("\x89PNG")
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean_safe_copy', 'viewed staff review'])
        ->and(DB::selectOne("SELECT actor_ref, host(source_ip) AS ip, data->>'copy' AS copy FROM audit.events WHERE action = 'evidence.viewed'"))
        ->actor_ref->toBe($this->officer->id)->ip->toBe('10.20.0.7')->copy->toBe('safe');
});

it('opens items without a safe copy only by download', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'letter.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    evScan($id);

    expect(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean'])
        ->and(fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View))
        ->toThrow(EvidenceNotReady::class, 'download the original');
});

it('needs a step-up grant for this case to download the original, and spends it', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    evScan($id);
    $download = fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::Download, 'court_request');

    expect($download)->toThrow(StepUpRequired::class);

    StaffContext::run($this->officer->id, fn () => DB::select("SELECT access.record_step_up('evidence.download', ?::uuid)", [$this->case]));

    expect($download())->bytes->toBe(evPng())->isOriginal->toBeTrue()
        ->and($download)->toThrow(StepUpRequired::class)
        ->and(DB::scalar("SELECT count(*) FROM evidence.custody_events WHERE evidence_id = ? AND event = 'downloaded' AND step_up_grant_id IS NOT NULL", [$id]))->toBe(1);
});

it('hides items on cases the person cannot see', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    evScan($id);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View))->toThrow(EvidenceNotFound::class)
        ->and(fn () => app(OpenEvidence::class)->handle($this->officer, '00000000-0000-7000-8000-00000000e999', EvidenceAccess::View))->toThrow(EvidenceNotFound::class)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM evidence.evidence_items')))->toBe(0)
        ->and($this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM evidence.custody_events')))->toBe(0)
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean_safe_copy']);
});

it('opens nothing for a session with no signed-in member of staff', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    evScan($id);

    expect(evError(fn () => $this->asRole('gms_staff', null, fn () => DB::select("SELECT * FROM evidence.record_access(?::uuid, 'viewed', NULL, NULL)", [$id]))))
        ->toContain('no such evidence');
});

it('notices a safe copy that was swapped or altered in the store', function () {
    $a = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $b = app(AddEvidence::class)->handle($this->case, $this->proof, 'b.png', evPng());
    evScan($a);
    evScan($b);
    [$keyA, $keyB] = [evKey($a, 'safe_object_key'), evKey($b, 'safe_object_key')];

    $this->store->put(StorageArea::Evidence, $keyA, $this->store->get(StorageArea::Evidence, $keyB));
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $a, EvidenceAccess::View))->toThrow(EvidenceTampered::class);

    $object = $this->store->get(StorageArea::Evidence, $keyB);
    $object[20] = chr(ord($object[20]) ^ 1);
    $this->store->put(StorageArea::Evidence, $keyB, $object);
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $b, EvidenceAccess::View))->toThrow(EvidenceTampered::class);

    $c = app(AddEvidence::class)->handle($this->case, $this->proof, 'c.png', evPng());
    evScan($c);
    DB::update("UPDATE evidence.evidence_items SET safe_sha256 = decode(repeat('00', 32), 'hex') WHERE id = ?", [$c]);
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, $c, EvidenceAccess::View))->toThrow(EvidenceTampered::class);
});

it('records a scan only in a consistent shape', function (string $args, string $state) {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $error = evError(fn () => DB::select("SELECT evidence.record_scan(?::uuid, {$args})", [$id]));

    expect($error)->toContain($state)
        ->and(evKey($id, 'scan_status'))->toBe('pending');
})->with([
    'clean with a finding' => ["true, 'X', NULL, NULL, NULL, NULL, NULL", '22023'],
    'quarantined without a finding' => ['false, NULL, NULL, NULL, NULL, NULL, NULL', '22023'],
    'quarantined with a safe copy' => ["false, 'X', repeat('a', 64), 'image/png', 10, decode(repeat('00', 32), 'hex'), 'k'", '22023'],
    'half a safe copy' => ["true, NULL, repeat('a', 64), 'image/png', NULL, NULL, NULL", 'evidence_safe_copy_whole'],
    'a safe copy of an audio type' => ["true, NULL, repeat('a', 64), 'audio/mpeg', 10, decode(repeat('00', 32), 'hex'), 'k'", 'safe_mime_type'],
]);

it('keeps custody events append-only and the tables closed to direct writes', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());
    $scan = 'SELECT evidence.record_scan(?::uuid, true, NULL, NULL, NULL, NULL, NULL, NULL)';

    expect(evError(fn () => DB::update("UPDATE evidence.custody_events SET event = 'viewed' WHERE evidence_id = ?", [$id])))->toContain('append-only')
        ->and(evError(fn () => DB::delete('DELETE FROM evidence.custody_events WHERE evidence_id = ?', [$id])))->toContain('append-only')
        ->and(evError(fn () => DB::insert("INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id) VALUES (?, 'downloaded', 'staff', ?)", [$id, $this->officer->id])))->toContain('custody_download_needs_step_up')
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::update("UPDATE evidence.evidence_items SET scan_status = 'clean'"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::scalar($scan, [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::scalar($scan, [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => DB::select('SELECT * FROM evidence.scan_input(?::uuid)', [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM evidence.scan_input(?::uuid)', [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select("SELECT * FROM evidence.record_access(?::uuid, 'viewed', NULL, NULL)", [$id]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM evidence.evidence_items'))))->toBeTrue();
});

it('lets the worker read a pending item and record its scan as gms_worker', function () {
    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'a.png', evPng());

    expect($this->asRole('gms_worker', null, fn () => DB::selectOne('SELECT object_key, mime_type FROM evidence.scan_input(?::uuid)', [$id])))
        ->mime_type->toBe('image/png')
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT evidence.record_scan(?::uuid, true, NULL, NULL, NULL, NULL, NULL, NULL)', [$id])))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('turns a bad SQL state into the plain query exception', function () {
    expect(fn () => app(OpenEvidence::class)->handle($this->officer, 'not-a-uuid', EvidenceAccess::View))->toThrow(QueryException::class);
});

it('gives a clean DOCX a safe copy without its properties, which staff view (TM-6.2, #697)', function () {
    $path = sys_get_temp_dir().'/gms-evidence-docx-'.bin2hex(random_bytes(6));
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<Types/>');
    $zip->addFromString('docProps/core.xml', '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Abebe Kebede</dc:creator></cp:coreProperties>');
    $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Synthetic statement</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $docx = (string) file_get_contents($path);
    unlink($path);

    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'statement.docx', $docx);
    evScan($id);
    $opened = app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View, 'review');

    expect(DB::selectOne('SELECT mime_type, metadata_stripped, safe_mime_type FROM evidence.evidence_items WHERE id = ?', [$id]))
        ->mime_type->toBe(EvidenceType::DOCX)->metadata_stripped->toBeTrue()->safe_mime_type->toBe(EvidenceType::DOCX)
        ->and($opened)->isOriginal->toBeFalse()->mimeType->toBe(EvidenceType::DOCX)
        ->and(EvidenceType::detect($opened->bytes))->toBe(EvidenceType::DOCX)
        ->and($opened->bytes)->not->toBe($docx)
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean_safe_copy', 'viewed staff review']);

    $copy = sys_get_temp_dir().'/gms-evidence-docx-'.bin2hex(random_bytes(6));
    file_put_contents($copy, $opened->bytes);
    $zip = new ZipArchive;
    $zip->open($copy, ZipArchive::RDONLY);
    $core = (string) $zip->getFromName('docProps/core.xml');
    $body = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    unlink($copy);

    expect($core)->not->toContain('Abebe')
        ->and($body)->toContain('Synthetic statement');
});

it('gives a clean PDF a safe copy without its metadata, which staff view (TM-6.2, #705)', function () {
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Annots [4 0 R] >>',
        4 => '<< /Type /Annot /Subtype /Text /Rect [72 600 92 620] /Contents (Synthetic statement) /T (Abebe Kebede Note) >>',
        5 => '<< /Author (Abebe Kebede Info) >>',
    ];
    $pdf = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $number => $body) {
        $offsets[] = sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "{$number} 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n".implode('', $offsets)."trailer\n<< /Size 6 /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

    $id = app(AddEvidence::class)->handle($this->case, $this->proof, 'statement.pdf', $pdf);
    evScan($id);
    $opened = app(OpenEvidence::class)->handle($this->officer, $id, EvidenceAccess::View, 'review');

    expect(DB::selectOne('SELECT mime_type, metadata_stripped, safe_mime_type FROM evidence.evidence_items WHERE id = ?', [$id]))
        ->mime_type->toBe('application/pdf')->metadata_stripped->toBeTrue()->safe_mime_type->toBe('application/pdf')
        ->and($opened)->isOriginal->toBeFalse()->mimeType->toBe('application/pdf')
        ->and(EvidenceType::detect($opened->bytes))->toBe('application/pdf')
        ->and(evCustody($id))->toBe(['uploaded citizen', 'scanned system clean_safe_copy', 'viewed staff review']);

    // Uncompressed, so a name cannot hide in a compressed stream.
    $copy = sys_get_temp_dir().'/gms-evidence-pdf-'.bin2hex(random_bytes(6));
    file_put_contents($copy, $opened->bytes);
    $qdf = new Process(['qpdf', '--qdf', '--object-streams=disable', $copy, '-']);
    $qdf->run();
    unlink($copy);

    expect($qdf->getExitCode())->toBe(0)
        ->and($qdf->getOutput())->not->toContain('Abebe')->toContain('Synthetic statement');
});
