<?php

use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\AssistedRegistration;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Assisted and walk-in filing at a desk (issue #230; staff-console-map.md
| C14; FM-003; threat-model.md TM-5.7; Q83). Synthetic offices, staff and
| complaints only.
*/

/** A member of staff with $role, scoped to one office, or to the region (null). */
function asiStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function asiForm(string $channel = 'assisted'): Submission
{
    return new Submission(
        channel: $channel, locale: 'om', description: 'Synthetic complaint taken at the desk: the land office has not answered.',
        descriptionLanguage: 'om', incidentDate: new DateTimeImmutable('2026-11-20'), answers: ['service.kind' => 'land'], atDesk: true,
    );
}

function asiFile(
    ?StaffUser $clerk = null,
    ?Submission $form = null,
    ?string $office = null,
    bool $notice = true,
    ?ConfidentialIdentity $confidential = null,
    string $pin = '492107',
): AssistedRegistration {
    return app(RegisterAssistedCase::class)->handle(
        $clerk ?? test()->clerk, $form ?? asiForm(), $pin, $office ?? test()->office, $notice, $confidential, '192.0.2.120',
    );
}

/** intake.register_assisted_case with a raw payload, as gms_staff; the SQLSTATE, or '' on success. */
function asiRaw(StaffUser $user, array $payload, ?string $office = null, ?bool $notice = true): string
{
    try {
        test()->asRole('gms_staff', $user->id, fn () => DB::select(
            'SELECT * FROM intake.register_assisted_case(?::jsonb, ?, ?, NULL, ?::uuid, ?::boolean, NULL)',
            [json_encode($payload), 'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
                $office ?? test()->office, $notice === null ? null : ($notice ? 'true' : 'false')],
        ));

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

function asiPayload(array $overrides = []): array
{
    return array_merge([
        'identity_mode' => 'anonymous', 'channel' => 'assisted', 'locale' => 'en',
        'description' => 'Synthetic test complaint.', 'description_language' => 'en',
    ], $overrides);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function asiState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Asi');
    $this->approver = $this->staff('Approver Asi');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ASI-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ASI-B', 'Synthetic office B') RETURNING id");
    $this->clerk = asiStaff('Clerk Asi', 'intake_clerk', $this->office);
    $this->otherClerk = asiStaff('Other Clerk Asi', 'intake_clerk', $this->otherOffice);
    $this->triage = asiStaff('Triage Asi', 'triage_officer', null);
});

it('files a case at the desk, records the clerk, the office and the notice, and audits the clerk', function () {
    $registered = asiFile();

    $case = DB::selectOne('SELECT state, channel, identity_mode, filed_by, filer_ref, locale, description_language FROM cases.cases WHERE id = ?', [$registered->caseId]);
    expect($case)->toEqual((object) ['state' => 'registered', 'channel' => 'assisted', 'identity_mode' => 'anonymous', 'filed_by' => 'self',
        'filer_ref' => null, 'locale' => 'om', 'description_language' => 'om'])
        ->and($registered->reference)->toBe(DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$registered->caseId]))
        ->and($registered->noticeTag)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}$/')
        ->and(DB::selectOne('SELECT case_id, clerk_id, clerk_role, office_id, free_notice_given FROM intake.assisted_intakes'))
        ->toEqual((object) ['case_id' => $registered->caseId, 'clerk_id' => $this->clerk->id, 'clerk_role' => 'intake_clerk',
            'office_id' => $this->office, 'free_notice_given' => true])
        ->and(DB::scalar('SELECT count(*) FROM cases.case_answers WHERE case_id = ?', [$registered->caseId]))->toBe(1);

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, data, host(source_ip) AS ip FROM audit.events WHERE action = 'case.state_changed'");
    expect($event->actor_kind)->toBe('staff')
        ->and($event->actor_ref)->toBe($this->clerk->id)
        ->and($event->actor_role)->toBe('intake_clerk')
        ->and($event->case_id)->toBe($registered->caseId)
        ->and($event->ip)->toBe('192.0.2.120')
        ->and(json_decode($event->data, true))->toBe(['to' => 'registered', 'action' => 'register_case', 'channel' => 'assisted',
            'filed_by' => 'self', 'transition' => 't1', 'identity_mode' => 'anonymous']);
});

it('gives the citizen a receipt that opens the case on the citizen site, and keeps it nowhere', function () {
    $registered = asiFile();
    $code = $registered->receipt->normalised();

    $opened = app(OpenReceipt::class)->handle($registered->receipt->display(), '492107');
    expect($opened->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($opened->proofs))->toBe([$registered->caseId]);

    foreach (['identity.receipts', 'cases.cases', 'audit.events', 'intake.assisted_intakes'] as $table) {
        expect(DB::scalar("SELECT count(*) FROM {$table} t WHERE position(? IN t::text) > 0", [$code]))->toBe(0);
    }
    expect(print_r($registered, true))->not->toContain($code);
});

it('files on the paper channel, and for a confidential filer through a representative', function () {
    $registered = asiFile(form: asiForm('paper'), confidential: new ConfidentialIdentity(
        name: 'Synthetic Representative', representedPerson: 'Synthetic Elder', contactChannel: 'sms', contact: '0911 00 00 00',
    ));

    $case = DB::selectOne('SELECT channel, identity_mode, filed_by, filer_ref FROM cases.cases WHERE id = ?', [$registered->caseId]);
    expect($case->channel)->toBe('paper')
        ->and($case->identity_mode)->toBe('confidential')
        ->and($case->filed_by)->toBe('representative')
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE id = ? AND case_id = ? AND represented_person_enc IS NOT NULL', [$case->filer_ref, $registered->caseId]))->toBe(1)
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_contacts WHERE case_id = ?', [$registered->caseId]))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM identity.vault_entries WHERE name_enc LIKE '%Synthetic%'"))->toBe(0);
});

it('lets only an intake clerk whose scope covers the office file there', function () {
    $regionClerk = asiStaff('Region Clerk Asi', 'intake_clerk', null);

    expect(fn () => asiFile($this->triage))->toThrow(TransitionRefused::class)
        ->and(fn () => asiFile($this->otherClerk))->toThrow(TransitionRefused::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);

    asiFile($this->otherClerk, office: $this->otherOffice);
    asiFile($regionClerk);
    asiFile($regionClerk, office: $this->otherOffice);

    expect(DB::select('SELECT clerk_id, office_id FROM intake.assisted_intakes ORDER BY recorded_at'))->toEqual([
        (object) ['clerk_id' => $this->otherClerk->id, 'office_id' => $this->otherOffice],
        (object) ['clerk_id' => $regionClerk->id, 'office_id' => $this->office],
        (object) ['clerk_id' => $regionClerk->id, 'office_id' => $this->otherOffice],
    ]);
});

it('refuses a clerk whose role has ended or whose account is not active', function () {
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->clerk->id]);
    expect(fn () => asiFile())->toThrow(TransitionRefused::class);

    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->otherClerk->id]);
    expect(fn () => asiFile($this->otherClerk, office: $this->otherOffice))->toThrow(TransitionRefused::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

it('needs a known office, the free-of-charge notice, a desk channel and a good PIN, before anything is written', function () {
    expect(fn () => asiFile(office: '00000000-0000-7000-8000-00000000dead'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => asiFile(notice: false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => asiFile(pin: '123456'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => asiFile(form: new Submission(channel: 'web', locale: 'en', description: 'Synthetic.', descriptionLanguage: 'en')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Submission(channel: 'web', locale: 'en', description: 'Synthetic.', descriptionLanguage: 'en', atDesk: true))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Submission(channel: 'paper', locale: 'en', description: 'Synthetic.', descriptionLanguage: 'en'))
        ->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM identity.receipts'))->toBe(0);
});

it('checks the payload in the database too', function () {
    expect(asiRaw($this->clerk, asiPayload()))->toBe('')
        ->and(asiRaw($this->clerk, asiPayload(['channel' => 'paper'])))->toBe('')
        ->and(asiRaw($this->clerk, asiPayload(['channel' => 'web'])))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(['channel' => 'telegram'])))->toBe('22023')
        ->and(asiRaw($this->clerk, array_diff_key(asiPayload(), ['channel' => 1])))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(['identity_mode' => 'identified'])))->toBe('0A000')
        ->and(asiRaw($this->clerk, asiPayload(['description' => ''])))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(), notice: false))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(), notice: null))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(), office: '00000000-0000-7000-8000-00000000dead'))->toBe('22023')
        ->and(asiRaw($this->clerk, asiPayload(), office: $this->otherOffice))->toBe('42501')
        ->and(asiRaw($this->triage, asiPayload()))->toBe('42501')
        ->and(fn () => test()->asRole('gms_staff', null, fn () => DB::select(
            'SELECT * FROM intake.register_assisted_case(?::jsonb, ?, ?, NULL, ?::uuid, true, NULL)',
            [json_encode(asiPayload()), 'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA', $this->office],
        )))->toThrow(QueryException::class, 'only an intake clerk');
});

it('keeps the desk record whole: one per case, never changed or deleted, never without the notice', function () {
    $registered = asiFile();
    $other = $this->case('HR-2026-ASI02', $this->office);
    $insert = fn (string $case, string $notice): string => asiState(
        "INSERT INTO intake.assisted_intakes (case_id, clerk_id, clerk_role, office_id, free_notice_given) VALUES (?, ?, 'intake_clerk', ?, {$notice})",
        [$case, $this->clerk->id, $this->office],
    );

    expect($insert($registered->caseId, 'true'))->toBe('23505')
        ->and($insert($other, 'false'))->toBe('23514')
        ->and($insert($other, 'true'))->toBe('')
        ->and(asiState('UPDATE intake.assisted_intakes SET office_id = ?', [$this->otherOffice]))->toBe('55000')
        ->and(asiState('DELETE FROM intake.assisted_intakes'))->toBe('55000');
});

it('shows the desk record only to staff who see the case, so not to the clerk once the case is filed', function () {
    $registered = asiFile();
    $read = fn (StaffUser $user): int => (int) $this->asRole('gms_staff', $user->id, fn () => DB::scalar('SELECT count(*) FROM intake.assisted_intakes'));

    expect($read($this->triage))->toBe(1)
        ->and($read($this->clerk))->toBe(0)
        ->and($this->asRole('gms_staff', $this->clerk->id, fn () => DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$registered->caseId])))->toBe(0);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$registered->caseId, $this->triage->id]);
    expect($read($this->triage))->toBe(0);
});

it('lets only staff file at a desk or read the desk records, and nobody call the core of T1', function () {
    $roles = "('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')";
    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_function_privilege(r.rolname, ?, 'EXECUTE') ORDER BY r.rolname",
        [$function],
    ), 'rolname');
    $table = fn (string $privilege): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_table_privilege(r.rolname, 'intake.assisted_intakes', ?) ORDER BY r.rolname",
        [$privilege],
    ), 'rolname');

    expect($callers('intake.register_assisted_case(jsonb, text, text, jsonb, uuid, boolean, inet)'))->toBe(['gms_staff'])
        ->and($callers('intake.create_case(jsonb, text, text, jsonb, text[], text, uuid, text, inet)'))->toBe([])
        ->and($callers('citizen.register_case(jsonb, text, text, jsonb)'))->toBe(['gms_citizen'])
        ->and($table('SELECT'))->toBe(['gms_staff'])
        ->and([...$table('INSERT'), ...$table('UPDATE'), ...$table('DELETE')])->toBe([])
        ->and(DB::scalar("SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = 'intake.assisted_intakes'::regclass"))->toBeTrue();
});

it('still lets the citizen site file on each of its channels and on no desk channel', function (string $channel, string $expected) {
    $state = function () use ($channel): string {
        try {
            DB::transaction(function () use ($channel): void {
                DB::statement('SET LOCAL ROLE gms_citizen');
                DB::select('SELECT * FROM citizen.register_case(?::jsonb, ?, ?)', [
                    json_encode(asiPayload(['channel' => $channel])), 'local:v1:'.bin2hex(random_bytes(32)),
                    '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
                ]);
            });

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };

    expect($state())->toBe($expected);
})->with([
    ['web', ''], ['app', ''], ['sms', ''], ['telegram', ''], ['assisted', '22023'], ['paper', '22023'],
]);
