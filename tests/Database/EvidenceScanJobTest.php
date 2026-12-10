<?php

use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Evidence\SweepPendingScans;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\EvidenceNotFound;
use App\Domain\Evidence\ScannerUnavailable;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
| The queued scan, its dispatch after an upload, and the sweep (issue #78;
| ADR-0011 step 3). Synthetic files only.
*/

function sjPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');
}

function sjUpload(string $name = 'notice-photo.png'): string
{
    return app(AddEvidence::class)->handle(test()->case, test()->proof, $name, sjPng());
}

function sjStatus(string $id): string
{
    return (string) DB::scalar('SELECT scan_status FROM evidence.evidence_items WHERE id = ?', [$id]);
}

/** Moves an item's upload time back, as the superuser with triggers off. */
function sjAge(string $id, int $minutes): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE evidence.evidence_items SET created_at = now() - make_interval(mins => ?) WHERE id = ?', [$minutes, $id]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/gms-scan-job-test-'.bin2hex(random_bytes(6));
    app()->instance(EvidenceStore::class, new FilesystemEvidenceStore($this->root));

    $this->scanner = new class implements MalwareScanner
    {
        public bool $down = false;

        public int $calls = 0;

        public function scan(string $bytes): ScanVerdict
        {
            $this->calls++;

            if ($this->down) {
                throw new ScannerUnavailable('clamd is down (test).');
            }

            return ScanVerdict::clean();
        }
    };
    app()->instance(MalwareScanner::class, $this->scanner);

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic complaint with a photo.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->root));
});

it('queues one scan per upload, with the item id and nothing else', function () {
    Bus::fake();
    $id = sjUpload('synthetic-private-name.png');

    Bus::assertDispatchedTimes(ScanEvidenceJob::class, 1);
    Bus::assertDispatched(ScanEvidenceJob::class, function (ScanEvidenceJob $job) use ($id): bool {
        $payload = serialize($job);

        return $job->evidenceId === $id
            && $job->queue === ScanEvidenceJob::QUEUE
            && $job->afterCommit === true
            && ! str_contains($payload, 'synthetic-private-name')
            && ! str_contains($payload, $this->case)
            && ! str_contains($payload, base64_encode(sjPng()));
    });
});

it('queues nothing for a refused upload', function () {
    Bus::fake();

    expect(fn () => app(AddEvidence::class)->handle($this->case, $this->proof, 'empty.png', ''))->toThrow(Exception::class);

    Bus::assertNotDispatched(ScanEvidenceJob::class);
});

it('scans the upload once it commits, when the queue runs it', function () {
    $id = sjUpload();

    expect(sjStatus($id))->toBe('clean')
        ->and($this->scanner->calls)->toBe(1);
});

it('keeps the upload when the queue is down, for the sweep to find', function () {
    Exceptions::fake();
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down (test)')));

    $id = sjUpload();

    expect(sjStatus($id))->toBe('pending')
        ->and(app(EvidenceStore::class)->has(StorageArea::Quarantine, (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$id])))->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
});

it('retries while the scanner is down, and leaves the item pending', function () {
    Bus::fake();
    $id = sjUpload();
    $this->scanner->down = true;
    $job = (new ScanEvidenceJob($id))->withFakeQueueInteractions();

    expect(fn () => $job->handle(app(ScanEvidence::class)))->toThrow(ScannerUnavailable::class)
        ->and(sjStatus($id))->toBe('pending');
    $job->assertNotFailed();

    $this->scanner->down = false;
    $job = (new ScanEvidenceJob($id))->withFakeQueueInteractions();
    $job->handle(app(ScanEvidence::class));

    expect(sjStatus($id))->toBe('clean');
    $job->assertNotFailed();
});

it('does nothing for an item already scanned', function () {
    $id = sjUpload();
    $job = (new ScanEvidenceJob($id))->withFakeQueueInteractions();
    $job->handle(app(ScanEvidence::class));

    $job->assertNotFailed();
    expect($this->scanner->calls)->toBe(1);
});

it('fails at once for an unknown item or a lost object', function () {
    $job = (new ScanEvidenceJob('00000000-0000-4000-8000-000000000000'))->withFakeQueueInteractions();
    $job->handle(app(ScanEvidence::class));
    $job->assertFailedWith(EvidenceNotFound::class);

    Bus::fake();
    $id = sjUpload();
    app(EvidenceStore::class)->delete(StorageArea::Quarantine, (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$id]));
    $job = (new ScanEvidenceJob($id))->withFakeQueueInteractions();
    $job->handle(app(ScanEvidence::class));
    $job->assertFailedWith(EvidenceMissing::class);
});

it('retries with backoff for a day, one job per item', function () {
    $job = new ScanEvidenceJob('00000000-0000-4000-8000-000000000001');

    expect($job->uniqueId())->toBe('00000000-0000-4000-8000-000000000001')
        ->and($job->backoff())->toBe([30, 120, 600, 1800])
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addHours(23)->getTimestamp())
        ->and($job->retryUntil()->getTimestamp())->toBeLessThanOrEqual(now()->addDay()->getTimestamp() + 1);
});

it('sweeps only items pending for a while', function () {
    Bus::fake();
    $old = sjUpload();
    $fresh = sjUpload();
    $done = sjUpload();
    sjAge($old, 30);
    sjAge($done, 30);
    DB::select('SELECT evidence.record_scan(?::uuid, true, NULL, NULL, NULL, NULL, NULL, NULL)', [$done]);
    Bus::fake();

    expect(app(SweepPendingScans::class)->handle())->toBe(1);
    Bus::assertDispatchedTimes(ScanEvidenceJob::class, 1);
    Bus::assertDispatched(ScanEvidenceJob::class, fn (ScanEvidenceJob $job): bool => $job->evidenceId === $old);

    expect(app(SweepPendingScans::class)->handle(0))->toBe(2)
        ->and(Artisan::call('gms:evidence-sweep', ['--older-than' => 20]))->toBe(0)
        ->and(Artisan::output())->toContain('Queued 1 pending item(s)')
        ->and($fresh)->not->toBe($old);
});

it('lists pending items for the worker only', function () {
    Bus::fake();
    $id = sjUpload();

    expect($this->asRole('gms_worker', null, fn () => DB::select("SELECT * FROM evidence.pending_scans(interval '0', 10)")))->toHaveCount(1)
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar("SELECT evidence.pending_scans(interval '0', 10)")))->toBe($id)
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->staff('Officer Sj'), fn () => DB::select("SELECT * FROM evidence.pending_scans(interval '0', 10)"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM evidence.pending_scans(interval '0', 10)"))))->toBeTrue();
});
