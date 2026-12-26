<?php

use App\Actions\Identity\Unseal;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\UnsealNotAllowed;
use App\Domain\Identity\UnsealNotFound;
use App\Domain\Identity\UnsealRefused;
use App\Domain\Identity\UnsealRole;
use App\Domain\Identity\UnsealStatus;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Confidential filing and break-glass unseal (issue #74; domain-model.md
| §4.2; data-model.md §3.2, §5.4; threat-model.md §6.4). Synthetic names
| only.
*/

const VU_NAME = 'Synthetic Filer Abebe-Test';

function vuSubmission(): Submission
{
    return new Submission(channel: 'web', locale: 'am', description: 'Synthetic complaint about a land office.', descriptionLanguage: 'am');
}

/** @param  list<string>  $roles */
function vuStaff(string $name, array $roles): StaffUser
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function vuStepUp(StaffUser $user, string $caseId): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('identity.unseal', ?::uuid)", [$caseId]));
}

/** Asks for an unseal with the step-up the console takes first (issue #1169). */
function vuAsk(StaffUser $user, string $caseId, string $reasonCode, string $reason, string $legalBasis, ?string $sourceIp = null): string
{
    vuStepUp($user, $caseId);

    return app(Unseal::class)->request($user, $caseId, $reasonCode, $reason, $legalBasis, $sourceIp);
}

/** The SQLSTATE of what $sql raises as the superuser, in its own savepoint; '' if nothing. */
function vuState(string $sql, array $bindings = []): string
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
    $this->granter = $this->staff('Granter Vu');
    $this->approver = $this->staff('Approver Vu');
    $this->officer = vuStaff('Officer Vu', ['case_officer']);
    $this->supervisor = vuStaff('Supervisor Vu', ['supervisor']);
    $this->dpo = vuStaff('Dpo Vu', ['dpo']);

    $registered = app(RegisterCase::class)->handle(vuSubmission(), '492107', new ConfidentialIdentity(
        name: VU_NAME, contactChannel: 'sms', contact: '0911 22 33 44',
    ));
    $this->case = $registered->caseId;
    $this->unseal = app(Unseal::class);
});

it('seals a confidential filer in the vault and keeps only a pointer on the case', function () {
    $case = DB::selectOne('SELECT identity_mode, filer_ref, filed_by FROM cases.cases WHERE id = ?', [$this->case]);
    $entry = DB::selectOne('SELECT id, name_enc, represented_person_enc, key_id FROM identity.vault_entries WHERE case_id = ?', [$this->case]);
    $contact = DB::selectOne('SELECT channel, contact_enc, key_id FROM identity.vault_contacts WHERE case_id = ?', [$this->case]);

    expect($case)->identity_mode->toBe('confidential')->filed_by->toBe('self')
        ->and($case->filer_ref)->toBe($entry->id)
        ->and($entry)->key_id->toBe('vault-kek')->represented_person_enc->toBeNull()
        ->and($entry->name_enc)->toStartWith('v1.')
        ->and($contact)->channel->toBe('sms')->key_id->toBe('contact-kek')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND data->>'identity_mode' = 'confidential'", [$this->case]))->toBe(1);

    // The name and the phone number are nowhere in the database as text.
    foreach (['Abebe', '911223344'] as $needle) {
        expect(DB::scalar('SELECT count(*) FROM identity.vault_entries v WHERE v::text LIKE ?', ["%{$needle}%"]))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts v WHERE v::text LIKE ?', ["%{$needle}%"]))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM cases.cases c WHERE c::text LIKE ?', ["%{$needle}%"]))->toBe(0)
            ->and(DB::scalar('SELECT count(*) FROM audit.events e WHERE e::text LIKE ?', ["%{$needle}%"]))->toBe(0);
    }
});

it('records a representative with the person they file for', function () {
    $registered = app(RegisterCase::class)->handle(vuSubmission(), '492107', new ConfidentialIdentity(
        name: 'Synthetic Representative', representedPerson: 'Synthetic Represented Person',
    ));

    expect(DB::scalar('SELECT filed_by FROM cases.cases WHERE id = ?', [$registered->caseId]))->toBe('representative')
        ->and(DB::scalar('SELECT represented_person_enc FROM identity.vault_entries WHERE case_id = ?', [$registered->caseId]))->toStartWith('v1.')
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts WHERE case_id = ?', [$registered->caseId]))->toBe(0);
});

it('refuses vault material in the wrong shape or for the wrong mode', function (string $mode, ?string $vault, string $state, string $filedBy = 'self') {
    $payload = json_encode(['identity_mode' => $mode, 'channel' => 'web', 'locale' => 'en', 'filed_by' => $filedBy,
        'description' => 'Synthetic.', 'description_language' => 'en']);

    expect(vuState('SELECT * FROM citizen.register_case(?::jsonb, ?, ?, ?::jsonb)', [$payload, 'local:v1:'.str_repeat('a', 64), '$argon2id$x', $vault]))
        ->toBe($state);
})->with([
    'anonymous with a vault entry' => ['anonymous', '{"name_enc": "v1.a.b.c", "wrapped_dek": "k"}', '22023'],
    'confidential without one' => ['confidential', null, '22023'],
    'a name that is not sealed' => ['confidential', '{"name_enc": "Synthetic Name", "wrapped_dek": "k"}', '22023'],
    'no wrapped key' => ['confidential', '{"name_enc": "v1.a.b.c"}', '22023'],
    'a contact on another channel' => ['confidential', '{"name_enc": "v1.a.b.c", "wrapped_dek": "k", "contact": {"channel": "telegram", "contact_enc": "v1.a.b.c", "wrapped_dek": "k"}}', '22023'],
    'a representative without the person' => ['confidential', '{"name_enc": "v1.a.b.c", "wrapped_dek": "k"}', '22023', 'representative'],
    'identified' => ['identified', null, '0A000'],
]);

it('validates the confidential identity before sealing it', function (array $args) {
    expect(fn () => new ConfidentialIdentity(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'empty name' => [['name' => '  ']],
    'long name' => [['name' => str_repeat('a', 201)]],
    'channel without contact' => [['name' => 'A', 'contactChannel' => 'sms']],
    'foreign phone' => [['name' => 'A', 'contactChannel' => 'sms', 'contact' => '+1 202 555 0100']],
    'bad email' => [['name' => 'A', 'contactChannel' => 'email', 'contact' => 'not-an-email']],
    'other channel' => [['name' => 'A', 'contactChannel' => 'telegram', 'contact' => '@x']],
]);

it('normalises an Ethiopian mobile number', function (string $given) {
    expect((new ConfidentialIdentity(name: 'A', contactChannel: 'sms', contact: $given))->contact)->toBe('+251911223344');
})->with(['0911223344', '+251 911 223 344', '251911223344', '911-22-33-44']);

it('unseals once, to the requester, after a supervisor and the DPO approve with step-up', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer to testify.', 'Synthetic order 12/2019', '10.20.0.9');

    expect(fn () => $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true))->toThrow(StepUpRequired::class)
        ->and(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotAllowed::class);

    vuStepUp($this->supervisor, $this->case);
    expect($this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true))->toBe(UnsealStatus::Pending);

    vuStepUp($this->dpo, $this->case);
    expect($this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, true))->toBe(UnsealStatus::Approved)
        ->and(fn () => $this->unseal->read($this->supervisor, $request))->toThrow(UnsealRefused::class);

    $identity = $this->unseal->read($this->officer, $request, '10.20.0.9');

    expect($identity)->name->toBe(VU_NAME)->representedPerson->toBeNull()
        ->and(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotAllowed::class)
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request]))->toBe('used')
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('registered')
        ->and(array_map(fn (object $e): string => "{$e->action} {$e->actor_role} {$e->ip}", DB::select(
            "SELECT action, actor_role, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'identity.%' ORDER BY id",
        )))->toBe([
            'identity.unseal_requested case_officer 10.20.0.9',
            'identity.unseal_decided supervisor ',
            'identity.unseal_decided dpo ',
            'identity.unsealed  10.20.0.9',
        ]);
});

it('keeps the requester and any one person from deciding alone', function () {
    $both = vuStaff('Both Vu', ['supervisor', 'dpo']);
    $selfApprover = vuStaff('Self Vu', ['supervisor']);
    $request = vuAsk($selfApprover, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');

    vuStepUp($selfApprover, $this->case);
    expect(fn () => $this->unseal->decide($selfApprover, $request, UnsealRole::Supervisor, true))->toThrow(UnsealRefused::class);

    vuStepUp($this->officer, $this->case);
    expect(fn () => $this->unseal->decide($this->officer, $request, UnsealRole::Supervisor, true))->toThrow(UnsealRefused::class);

    vuStepUp($both, $this->case);
    $this->unseal->decide($both, $request, UnsealRole::Supervisor, true);
    vuStepUp($both, $this->case);
    expect(fn () => $this->unseal->decide($both, $request, UnsealRole::Dpo, true))->toThrow(UnsealRefused::class)
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request]))->toBe('pending');
});

it('ends a request on a rejection, and allows a new one', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');

    expect(fn () => vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a second request.', 'Synthetic order'))
        ->toThrow(UnsealNotAllowed::class);

    vuStepUp($this->dpo, $this->case);
    expect($this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, false))->toBe(UnsealStatus::Rejected);

    vuStepUp($this->supervisor, $this->case);
    expect(fn () => $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true))->toThrow(UnsealNotAllowed::class)
        ->and(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotAllowed::class)
        ->and(vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a new request.', 'Synthetic order'))->toBeString();
});

it('expires an approval after 24 hours', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');
    vuStepUp($this->supervisor, $this->case);
    $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true);
    vuStepUp($this->dpo, $this->case);
    $this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, true);
    DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '25 hours' WHERE id = ?", [$request]);

    expect(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotAllowed::class);
});

it('allows a new request once an approval ran out unused, and not while it is open (#546)', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');
    vuStepUp($this->supervisor, $this->case);
    $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true);
    vuStepUp($this->dpo, $this->case);
    $this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, true);

    DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '23 hours' WHERE id = ?", [$request]);
    expect(fn () => vuAsk($this->supervisor, $this->case, 'other', 'Synthetic: a second request.', 'Synthetic order'))->toThrow(UnsealNotAllowed::class)
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request]))->toBe('approved');

    DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '25 hours' WHERE id = ?", [$request]);
    $second = vuAsk($this->supervisor, $this->case, 'other', 'Synthetic: a second request.', 'Synthetic order');

    expect(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request]))->toBe('expired')
        ->and(DB::scalar('SELECT approved_at IS NOT NULL FROM identity.unseal_requests WHERE id = ?', [$request]))->toBeTrue()
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$second]))->toBe('pending')
        ->and(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotAllowed::class);
});

it('marks only the asked-about case\'s approval expired (#546)', function () {
    $other = app(RegisterCase::class)->handle(vuSubmission(), '492107', new ConfidentialIdentity(name: 'Synthetic Other Filer'))->caseId;
    $approved = [];
    foreach ([$this->case, $other] as $case) {
        $request = vuAsk($this->officer, $case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');
        vuStepUp($this->supervisor, $case);
        $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true);
        vuStepUp($this->dpo, $case);
        $this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, true);
        $approved[] = $request;
    }
    DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '25 hours'");

    vuAsk($this->officer, $this->case, 'other', 'Synthetic: a second request.', 'Synthetic order');

    expect(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$approved[0]]))->toBe('expired')
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$approved[1]]))->toBe('approved');
});

it('refuses the read to a requester excluded from the case since the request', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');
    vuStepUp($this->supervisor, $this->case);
    $this->unseal->decide($this->supervisor, $request, UnsealRole::Supervisor, true);
    vuStepUp($this->dpo, $this->case);
    $this->unseal->decide($this->dpo, $request, UnsealRole::Dpo, true);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealNotFound::class)
        ->and(DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request]))->toBe('approved');
});

it('checks the approvals again at read time, whatever the status says', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');
    DB::update("UPDATE identity.unseal_requests SET status = 'approved', approved_at = now() WHERE id = ?", [$request]);

    expect(fn () => $this->unseal->read($this->officer, $request))->toThrow(UnsealRefused::class);
});

it('unseals only confidential filers, on cases the person can see', function () {
    $anonymous = app(RegisterCase::class)->handle(vuSubmission(), '492107');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(fn () => vuAsk($this->supervisor, $anonymous->caseId, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order'))
        ->toThrow(UnsealNotAllowed::class)
        ->and(fn () => vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order'))
        ->toThrow(UnsealNotFound::class)
        ->and(fn () => vuAsk($this->supervisor, $this->case, 'court_order', 'short', 'Synthetic order'))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps the vault closed to every role', function (string $role) {
    $staffId = $role === 'gms_staff' ? $this->officer->id : null;

    expect($this->isDenied(fn () => $this->asRole($role, $staffId, fn () => DB::select('SELECT * FROM identity.vault_entries'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole($role, $staffId, fn () => DB::select('SELECT * FROM identity.vault_contacts'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole($role, $staffId, fn () => DB::insert("INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis) VALUES (?, ?, 'x', 'xxxxxxxxxxxx', 'xyz')", [$this->case, $this->officer->id]))))->toBeTrue();
})->with(['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report']);

it('lets staff who can see the case read its unseal requests, and nobody else call the functions', function () {
    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');

    expect($this->asRole('gms_staff', $this->supervisor->id, fn () => DB::scalar('SELECT count(*) FROM identity.unseal_requests')))->toBe(1)
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM identity.unseal_read(?::uuid, NULL)', [$request]))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select('SELECT identity.request_unseal(?::uuid, ?, ?, ?, NULL)', [$this->case, 'x', 'xxxxxxxxxxxx', 'xyz']))))->toBeTrue();

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->supervisor->id]);
    expect($this->asRole('gms_staff', $this->supervisor->id, fn () => DB::scalar('SELECT count(*) FROM identity.unseal_requests')))->toBe(0);
});

it('lets only a case officer, a supervisor or the independent queue ask, and spends the step-up (issue #1169)', function () {
    $appellate = vuStaff('Appellate Vu', ['appellate_officer']);

    expect(fn () => $this->unseal->request($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order'))
        ->toThrow(StepUpRequired::class)
        ->and(fn () => vuAsk($appellate, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order'))
        ->toThrow(UnsealRefused::class)
        ->and(fn () => vuAsk($this->dpo, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order'))
        ->toThrow(UnsealRefused::class)
        ->and((int) DB::scalar('SELECT count(*) FROM identity.unseal_requests'))->toBe(0);

    $request = vuAsk($this->officer, $this->case, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order');

    expect($request)->toBeString()
        ->and((int) DB::scalar(
            "SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND action = 'identity.unseal' AND case_id = ? AND used_at IS NULL",
            [$this->officer->id, $this->case],
        ))->toBe(0);
});
