<?php

use App\Actions\Audit\ApplyRetention;
use App\Actions\Audit\DeletionCertificates;
use App\Actions\Audit\LegalHolds;
use App\Actions\Citizen\AddEvidence;
use App\Actions\Evidence\ScanEvidence;
use App\Actions\Intake\RegisterCase;
use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Domain\Audit\LegalHoldReason;
use App\Domain\Audit\LegalHoldScope;
use App\Domain\Evidence\ScanVerdict;
use App\Domain\Evidence\StorageArea;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Jobs\ScanEvidenceJob;
use App\Models\StaffUser;
use App\Ports\EvidenceStore;
use App\Ports\MalwareScanner;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
| Retention and deletion (issue #84; data-model.md §9; Q11, working value).
| Synthetic cases only. Cases are closed in the past directly, as the
| superuser, since the transition function stamps the current time.
*/

const RT_NAME = 'Synthetic Filer Name';

function rtPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');
}

/** A confidential case with a contact. @return array{id: string, proof: string} */
function rtCase(): array
{
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'am', description: 'Synthetic complaint kept until its time.', descriptionLanguage: 'en',
    ), '492107', new ConfidentialIdentity(name: RT_NAME, contactChannel: 'sms', contact: '0911 22 33 44'));

    return ['id' => $registered->caseId, 'proof' => $registered->proof];
}

/** Closes $case as if $ago (an SQL interval) had passed since. */
function rtClose(string $case, string $ago): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() - ?::interval, state_changed_at = now() - ?::interval WHERE id = ?",
        [$ago, $ago, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return list<string> */
function rtDue(): array
{
    return array_map(fn (object $r): string => $r->id, DB::select('SELECT id FROM audit.retention_due(100) AS id'));
}

function rtState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();

    try {
        DB::select($sql, $bindings);
        DB::commit();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    Bus::fake([ScanEvidenceJob::class]);
    $this->root = sys_get_temp_dir().'/gms-retention-test-'.bin2hex(random_bytes(6));
    $this->store = new FilesystemEvidenceStore($this->root);
    app()->instance(EvidenceStore::class, $this->store);
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan(string $bytes): ScanVerdict
        {
            return ScanVerdict::clean();
        }
    });
    $this->granter = $this->staff('Granter Rt');
    $this->approver = $this->staff('Approver Rt');
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->root));
});

it('finds closed cases past their period only', function () {
    $old = rtCase()['id'];
    $recent = rtCase()['id'];
    $open = rtCase()['id'];
    $short = rtCase()['id'];
    rtClose($old, '5 years 1 day');
    rtClose($recent, '4 years 11 months');
    rtClose($short, '2 years');
    DB::insert("INSERT INTO config.retention_policies (retention_class, keep_for, then_do) VALUES ('short', interval '1 year', 'anonymise')");
    DB::update("UPDATE cases.cases SET retention_class = 'short' WHERE id = ?", [$short]);

    expect(rtDue())->toEqualCanonicalizing([$old, $short])
        ->and(rtDue())->not->toContain($open);
});

it('reduces a case to a tombstone and shreds what it held', function () {
    ['id' => $case, 'proof' => $proof] = rtCase();
    $scanned = app(AddEvidence::class)->handle($case, $proof, 'photo-of-notice.png', rtPng());
    $pending = app(AddEvidence::class)->handle($case, $proof, 'second-photo.png', rtPng());
    app(ScanEvidence::class)->handle($scanned);
    $keys = DB::selectOne('SELECT object_key, safe_object_key FROM evidence.evidence_items WHERE id = ?', [$scanned]);
    $pendingKey = (string) DB::scalar('SELECT object_key FROM evidence.evidence_items WHERE id = ?', [$pending]);
    DB::insert("INSERT INTO cases.case_answers (case_id, question_key, value, language) VALUES (?, 'what.happened', '\"Synthetic answer\"', 'en')", [$case]);
    DB::insert("INSERT INTO cases.ratings (case_id, score, comment, comment_language) VALUES (?, 2, 'Synthetic comment', 'en')", [$case]);
    DB::insert("INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language) VALUES (?, 'unfair', 'Synthetic grounds', 'en')", [$case]);
    DB::insert(
        "INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis) VALUES (?, ?, 'investigation', 'Synthetic reason for an unseal.', 'Synthetic basis')",
        [$case, $this->granter],
    );
    $reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$case]);
    rtClose($case, '6 years');

    $result = app(ApplyRetention::class)->handle();

    $row = DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$case]);
    $cert = DB::selectOne("SELECT id, case_reference, retention_class, closed_month, items, encode(hash, 'hex') AS hash FROM audit.deletion_certificates");
    $items = json_decode($cert->items, true);
    $rehash = (string) DB::scalar("SELECT encode(sha256(convert_to(jsonb_build_object('id', id, 'case_reference', case_reference, 'retention_class', retention_class, 'closed_month', closed_month, 'items', items)::text, 'UTF8')), 'hex') FROM audit.deletion_certificates");

    // The contact went first, by the 90-day rule; the certificate counts the rest.
    expect($result)->toBe(['contacts' => 1, 'cases' => 1, 'objects' => 3, 'object_failures' => 0, 'sender_notices' => 0, 'sender_attempts' => 0, 'sender_reads' => 0, 'staff_alerts' => 0, 'staff_alert_choices' => 0])
        ->and($row)->reference->toBe($reference)->state->toBe('closed')->closure_reason->toBe('resolved')
        ->description->toBeNull()->filer_ref->toBeNull()->notice_tag->toBeNull()->retention_class->toBe('standard')
        ->and($row->tombstoned_at)->not->toBeNull()
        ->and($items)->toBe([
            'answers' => 1, 'receipts' => 1, 'appeal_texts' => 1, 'vault_entries' => 1, 'vault_contacts' => 0,
            'rating_comments' => 1, 'unseal_requests' => 1, 'evidence_shredded' => 2,
        ])
        ->and($cert)->case_reference->toBe($reference)->retention_class->toBe('standard')
        ->and($cert->closed_month)->toEndWith('-01')
        ->and($cert->hash)->toBe($rehash)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE case_id = ?', [$case]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts WHERE case_id = ?', [$case]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM identity.receipt_cases WHERE case_id = ?', [$case]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM cases.case_answers WHERE case_id = ?', [$case]))->toBe(0)
        ->and(DB::selectOne('SELECT score, comment FROM cases.ratings WHERE case_id = ?', [$case]))->score->toBe(2)->comment->toBeNull()
        ->and(DB::scalar('SELECT grounds FROM cases.appeals WHERE case_id = ?', [$case]))->toBeNull()
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items WHERE case_id = ? AND wrapped_dek IS NULL AND filename_enc IS NULL AND shredded_at IS NOT NULL', [$case]))->toBe(2)
        ->and(DB::scalar("SELECT count(*) FROM evidence.custody_events c JOIN evidence.evidence_items e ON e.id = c.evidence_id WHERE e.case_id = ? AND c.event = 'shredded' AND c.reason = 'retention'", [$case]))->toBe(2)
        ->and(DB::scalar('SELECT scan_finding FROM evidence.evidence_items WHERE id = ?', [$pending]))->toBe('GMS.Retention.Shredded')
        ->and($this->store->has(StorageArea::Evidence, $keys->object_key))->toBeFalse()
        ->and($this->store->has(StorageArea::Evidence, $keys->safe_object_key))->toBeFalse()
        ->and($this->store->has(StorageArea::Quarantine, $pendingKey))->toBeFalse()
        ->and(DB::selectOne("SELECT actor_kind, case_id, subject FROM audit.events WHERE action = 'retention.case_deleted'"))
        ->actor_kind->toBe('system')->case_id->toBe($case)->subject->toBe("audit.deletion_certificates:{$cert->id}")
        ->and(json_encode(DB::select("SELECT data FROM audit.events WHERE action = 'retention.case_deleted'")))->not->toContain($reference)
        ->and(rtDue())->toBe([]);
});

it('never opens destroyed evidence again', function () {
    ['id' => $case, 'proof' => $proof] = rtCase();
    $item = app(AddEvidence::class)->handle($case, $proof, 'photo.png', rtPng());
    app(ScanEvidence::class)->handle($item);
    rtClose($case, '6 years');
    app(ApplyRetention::class)->handle();

    expect(rtState("INSERT INTO evidence.custody_events (evidence_id, event, actor_kind) VALUES (?, 'viewed', 'system')", [$item]))->toBe('55000')
        ->and(rtState('SELECT * FROM evidence.scan_input(?::uuid)', [$item]))->toBe('55000')
        ->and(rtState("UPDATE evidence.evidence_items SET wrapped_dek = 'x' WHERE id = ?", [$item]))->toBe('23514');
});

it('refuses a case that is not due, is on hold, or was already reduced', function () {
    $case = rtCase()['id'];

    expect(rtState('SELECT * FROM audit.purge_case(?::uuid)', [$case]))->toBe('55000')
        ->and(rtState("SELECT * FROM audit.purge_case('00000000-0000-4000-8000-000000000000')"))->toBe('P0002');

    rtClose($case, '6 years');
    $dpo = $this->staff('Dpo Rt');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'dpo', 'region', ?, ?)", [$dpo, $this->granter, $this->approver]);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$dpo]);
    StaffContext::run($dpo, fn () => DB::select("SELECT access.record_step_up('legal_hold.place', ?::uuid)", [$case]));
    app(LegalHolds::class)->place(StaffUser::query()->findOrFail($dpo), LegalHoldScope::Case, $case, LegalHoldReason::Litigation, 'Synthetic: a court asked to keep it.');

    expect(rtDue())->toBe([])
        ->and(rtState('SELECT * FROM audit.purge_case(?::uuid)', [$case]))->toBe('55000')
        ->and(app(ApplyRetention::class)->handle()['cases'])->toBe(0)
        ->and(DB::scalar('SELECT description FROM cases.cases WHERE id = ?', [$case]))->not->toBeNull();

    $other = rtCase()['id'];
    rtClose($other, '6 years');
    DB::select('SELECT * FROM audit.purge_case(?::uuid)', [$other]);

    expect(rtState('SELECT * FROM audit.purge_case(?::uuid)', [$other]))->toBe('55000')
        ->and(DB::scalar('SELECT count(*) FROM audit.deletion_certificates'))->toBe(1);
});

it('deletes vault contacts 90 days after closure, unless held, and keeps the name', function () {
    $closedLong = rtCase()['id'];
    $closedRecently = rtCase()['id'];
    $open = rtCase()['id'];
    $held = rtCase()['id'];
    rtClose($closedLong, '91 days');
    rtClose($closedRecently, '30 days');
    rtClose($held, '91 days');
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, case_id, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('case', ?, 'litigation', 'Synthetic: kept for a court.', ?, gen_random_uuid())",
        [$held, $this->granter],
    );

    $result = app(ApplyRetention::class)->handle();

    expect($result['contacts'])->toBe(1)
        ->and($result['cases'])->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts WHERE case_id = ?', [$closedLong]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE case_id = ?', [$closedLong]))->toBe(1)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts WHERE case_id IN (?, ?, ?)', [$closedRecently, $open, $held]))->toBe(3)
        ->and(DB::selectOne("SELECT case_id, data->>'count' AS n FROM audit.events WHERE action = 'retention.contacts_deleted'"))
        ->case_id->toBe($closedLong)->n->toBe('1');
});

it('lets only the worker run it, and only reviewers read certificates, which never change', function () {
    $case = rtCase()['id'];
    rtClose($case, '6 years');
    DB::select('SELECT * FROM audit.purge_case(?::uuid)', [$case]);
    $auditor = $this->staff('Auditor Rt');
    $officer = $this->staff('Officer Rt');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'auditor', 'region', ?, ?)", [$auditor, $this->granter, $this->approver]);
    $other = rtCase()['id'];
    rtClose($other, '6 years');

    expect($this->asRole('gms_worker', null, fn () => DB::select('SELECT * FROM audit.retention_due(10)')))->toHaveCount(1)
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar('SELECT audit.purge_expired_contacts()')))->toBe(1)
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $auditor, fn () => DB::select('SELECT * FROM audit.purge_case(?::uuid)', [$other]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $auditor, fn () => DB::select('SELECT * FROM audit.retention_due(10)'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT audit.purge_expired_contacts()'))))->toBeTrue()
        ->and($this->asRole('gms_staff', $auditor, fn () => DB::scalar('SELECT count(*) FROM audit.deletion_certificates')))->toBe(1)
        ->and($this->asRole('gms_staff', $officer, fn () => DB::scalar('SELECT count(*) FROM audit.deletion_certificates')))->toBe(0)
        ->and(rtState("UPDATE audit.deletion_certificates SET items = '{}'"))->toBe('42501')
        ->and(rtState('DELETE FROM audit.deletion_certificates'))->toBe('42501')
        ->and(rtState("UPDATE cases.cases SET description = 'Synthetic text back.', description_language = 'en' WHERE id = ?", [$case]))->toBe('23514');
});

it('runs as a daily command, which fails when an object cannot be deleted', function () {
    ['id' => $case, 'proof' => $proof] = rtCase();
    app(AddEvidence::class)->handle($case, $proof, 'photo.png', rtPng());
    rtClose($case, '6 years');
    app()->instance(EvidenceStore::class, new class($this->store) implements EvidenceStore
    {
        public function __construct(private readonly EvidenceStore $inner) {}

        public function put(StorageArea $area, string $key, string $ciphertext): void
        {
            $this->inner->put($area, $key, $ciphertext);
        }

        public function get(StorageArea $area, string $key): string
        {
            return $this->inner->get($area, $key);
        }

        public function has(StorageArea $area, string $key): bool
        {
            return $this->inner->has($area, $key);
        }

        public function move(StorageArea $from, StorageArea $to, string $key): void
        {
            $this->inner->move($from, $to, $key);
        }

        public function delete(StorageArea $area, string $key): void
        {
            throw new RuntimeException('storage is down (test)');
        }
    });

    expect(Artisan::call('gms:retention'))->toBe(1)
        ->and(Artisan::output())->toContain('reduced 1 case(s)')->toContain('1 object(s) could not be deleted')
        ->and(DB::scalar('SELECT count(*) FROM evidence.evidence_items WHERE case_id = ? AND wrapped_dek IS NULL', [$case]))->toBe(1);

    app()->instance(EvidenceStore::class, $this->store);
    expect(Artisan::call('gms:retention'))->toBe(0)
        ->and(Artisan::output())->toContain('reduced 0 case(s)');
});

it('reads back the certificate the run wrote, its hash still matching (#564)', function () {
    $auditor = StaffUser::query()->findOrFail($this->staff('Auditor Rt'));
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'auditor', 'region', ?, ?)", [$auditor->id, $this->granter, $this->approver]);
    $case = rtCase()['id'];
    $reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$case]);
    rtClose($case, '6 years');
    app(ApplyRetention::class)->handle();

    $certificates = $this->asRole('gms_staff', $auditor->id, fn (): array => app(DeletionCertificates::class)->list($auditor));
    $stored = DB::selectOne("SELECT id, encode(hash, 'hex') AS hash FROM audit.deletion_certificates");

    expect($certificates)->toHaveCount(1)
        ->and($certificates[0])->toMatchArray([
            'id' => $stored->id, 'case_reference' => $reference, 'retention_class' => 'standard', 'hash' => $stored->hash, 'intact' => true,
        ])
        ->and($certificates[0]['items'])->toMatchArray(['vault_entries' => 1, 'receipts' => 1])
        ->and(hash('sha256', $certificates[0]['canonical']))->toBe($stored->hash);
});
