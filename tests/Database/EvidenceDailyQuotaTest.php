<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\EvidenceQuotaReached;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
| The per-day quota on the files citizens add (issue #695; threat model
| TM-6.4; ADR-0011 step 1; Q193). All citizens together take at most
| evidence.citizen_daily_bytes() an Addis Ababa day; staff uploads do not
| count. Synthetic files only.
*/

const EDQ_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

/** A filed case: [case id, proof]. */
function edqCase(): array
{
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic test complaint about a road that was never repaired.', descriptionLanguage: 'en',
    ), '583016');

    return [$registered->caseId, $registered->proof];
}

/** Plants an uploaded item of $bytes on $case, by $actor, at $at (SQL). */
function edqPlant(string $case, int $bytes, string $actor = 'citizen', string $at = 'clock_timestamp()'): void
{
    $item = (string) DB::scalar(
        "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
         VALUES (?, 'file', ?, 'p2v1.synthetic', 'application/pdf', ?, decode(repeat('ab', 32), 'hex'), 'evidence-kek', 'synthetic') RETURNING id",
        [$case, bin2hex(random_bytes(32)), $bytes],
    );
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, occurred_at) VALUES (?, 'uploaded', ?, ?, {$at})",
        [$item, $actor, $actor === 'staff' ? test()->staff('Uploader Edq') : null],
    );
}

/** Adds $bytes through citizen.add_evidence in its own savepoint; the error's SQLSTATE, or '' if none. */
function edqAdd(string $case, string $proof, int $bytes): string
{
    DB::beginTransaction();
    try {
        DB::scalar(
            "SELECT citizen.add_evidence(?::uuid, ?, 'file', ?, 'p2v1.synthetic', 'application/pdf', ?::bigint, decode(repeat('cd', 32), 'hex'), 'synthetic')",
            [$case, $proof, bin2hex(random_bytes(32)), $bytes],
        );
        DB::commit();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

/** Fills today's quota up to $left bytes, with three citizen cases of planted files. */
function edqFillTo(int $left): void
{
    $quota = (int) DB::scalar('SELECT evidence.citizen_daily_bytes()');
    $max = 104857600;
    $used = $quota - $left;
    [$case] = edqCase();
    while ($used > 0) {
        edqPlant($case, min($max, $used));
        $used -= min($max, $used);
    }
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->edqRoot = sys_get_temp_dir().'/gms-edq-'.bin2hex(random_bytes(6));
    $this->edqStore = new FilesystemEvidenceStore($this->edqRoot);
    app()->instance(EvidenceStore::class, $this->edqStore);
});

afterEach(function () {
    if (is_dir($this->edqRoot)) {
        exec('rm -rf '.escapeshellarg($this->edqRoot));
    }
});

it('takes at most 2 GiB of citizen files an Addis Ababa day, across all cases (threat model TM-6.4; Q193)', function () {
    expect((int) DB::scalar('SELECT evidence.citizen_daily_bytes()'))->toBe(2147483648);

    // Yesterday's files and staff files do not count.
    [$old] = edqCase();
    $midnight = "date_trunc('day', clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa'";
    edqPlant($old, 104857600, 'citizen', "{$midnight} - interval '1 second'");
    edqPlant($old, 104857600, 'staff');
    // One planted exactly at midnight counts.
    edqPlant($old, 100, 'citizen', $midnight);
    edqFillTo(300);
    // 200 bytes are left.

    [$a, $proofA] = edqCase();
    [$b, $proofB] = edqCase();
    expect(edqAdd($a, $proofA, 201))->toBe('53000')
        ->and(edqAdd($a, $proofA, 150))->toBe('')
        ->and(edqAdd($b, $proofB, 51))->toBe('53000')
        ->and(edqAdd($b, $proofB, 50))->toBe('')
        ->and(edqAdd($b, $proofB, 1))->toBe('53000');

    expect((int) DB::scalar("SELECT count(*) FROM evidence.custody_events k JOIN evidence.evidence_items e ON e.id = k.evidence_id WHERE e.case_id IN (?, ?) AND k.event = 'uploaded'", [$a, $b]))->toBe(2)
        ->and((int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'evidence.uploaded' AND case_id IN (?, ?)", [$a, $b]))->toBe(2);
});

it('refuses through AddEvidence and drops the object it had stored', function () {
    $png = base64_decode(EDQ_PNG);
    edqFillTo(strlen($png) + 10);
    [$case, $proof] = edqCase();

    $first = app(AddEvidence::class)->handle($case, $proof, 'notice.png', $png);
    expect($first)->toBeString();

    expect(fn () => app(AddEvidence::class)->handle($case, $proof, 'notice-2.png', $png))
        ->toThrow(EvidenceQuotaReached::class, 'Citizen files have reached today\'s quota.');
    expect($this->edqStore->has(StorageArea::Quarantine, (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$first])))->toBeTrue()
        ->and(iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->edqRoot, FilesystemIterator::SKIP_DOTS))))->toBe(1);
});

it('answers 503 with the seconds to midnight in Addis Ababa on /api/v1', function () {
    edqFillTo(10);
    [$case, $proof] = edqCase();

    $response = $this->withHeader('Authorization', 'Bearer '.$proof)
        ->post("/api/v1/cases/{$case}/evidence?lang=en", ['file' => UploadedFile::fake()->createWithContent('notice.png', base64_decode(EDQ_PNG))]);

    $now = CarbonImmutable::now('Africa/Addis_Ababa');
    $wait = (int) $response->headers->get('Retry-After');
    $response->assertStatus(503)
        ->assertExactJson(['message' => 'No more files can be received today. Send the file again tomorrow; your case is not affected.']);
    expect($wait)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(86400)
        ->and(abs($wait - (int) $now->diffInSeconds($now->addDay()->startOfDay())))->toBeLessThanOrEqual(5)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});
