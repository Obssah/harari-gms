<?php

use App\Actions\Intake\DeskReceipts;
use App\Actions\Intake\RegisterAssistedCase;
use App\Actions\Messaging\SendReceiptCopies;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Intake\AssistedRegistration;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The receipt of a desk filing goes to the citizen by SMS only (screen C14;
| ADR-0027, proposed; issue #566; Q83; Q141; Q174). The clerk files with
| the citizen's phone; the sender sends as gms_worker with a fake gateway.
| Synthetic offices, staff, phones and complaints only.
*/

function dkrStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function dkrFile(?string $phone = '0911 22 33 44', ?StaffUser $clerk = null): AssistedRegistration
{
    return app(RegisterAssistedCase::class)->handle(
        $clerk ?? test()->clerk,
        new Submission(channel: 'assisted', locale: 'am', description: 'Synthetic complaint taken at the desk: no answer from the land office.',
            descriptionLanguage: 'am', atDesk: true),
        '492107', test()->office, true, null, '192.0.2.120', $phone,
    );
}

/** intake.send_desk_receipt as gms_staff for $user; the SQLSTATE, or '' when it passes. */
function dkrSend(?StaffUser $user, string $case): string
{
    try {
        test()->asRole('gms_staff', $user?->id, fn () => DB::select(
            'SELECT intake.send_desk_receipt(?::uuid, ?, ?, ?, NULL)', [$case, 'wrapped', 'v1.contact', 'v1.receipt'],
        ));

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

function dkrState(StaffUser $user, string $case): ?string
{
    return app(DeskReceipts::class)->state($user, $case);
}

function dkrGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('sms');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

/**
 * Runs the sender as gms_worker in a savepoint that is kept, so what it records stays for the test.
 *
 * @return array{claimed: int, sent: int, retried: int, failed: int}
 */
function dkrSender(): array
{
    return DB::transaction(function (): array {
        DB::statement('SET LOCAL ROLE gms_worker');
        $result = app(SendReceiptCopies::class)->handle('sms');
        DB::statement('RESET ROLE');

        return $result;
    });
}

/** Moves the desk record of $case back by $interval, past its guard. */
function dkrBackdate(string $case, string $interval): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE intake.assisted_intakes SET recorded_at = clock_timestamp() - ?::interval WHERE case_id = ?', [$interval, $case]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    $this->granter = $this->staff('Granter Dkr');
    $this->approver = $this->staff('Approver Dkr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DKR-A', 'Synthetic office A') RETURNING id");
    $this->clerk = dkrStaff('Clerk Dkr', 'intake_clerk', $this->office);
    $this->otherClerk = dkrStaff('Other Clerk Dkr', 'intake_clerk', $this->office);
    $this->triage = dkrStaff('Triage Dkr', 'triage_officer', null);
});

it('queues the receipt sealed with the filing, audits the clerk, and keeps neither the phone nor the receipt in clear', function () {
    $filed = dkrFile();
    $code = $filed->receipt->normalised();

    $row = DB::selectOne('SELECT * FROM messaging.receipt_copies WHERE case_id = ?', [$filed->caseId]);
    expect($row)->toMatchArray(['channel' => 'sms', 'locale' => 'am', 'attempts' => 0, 'sent_at' => null, 'given_up_at' => null])
        ->and($row->wrapped_dek)->not->toBeNull()
        ->and($row->contact_enc)->toStartWith('v1.')
        ->and($row->receipt_enc)->toStartWith('v1.');

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'receipt_copy.requested'");
    expect($event)->toEqual((object) ['actor_kind' => 'staff', 'actor_ref' => $this->clerk->id, 'actor_role' => 'intake_clerk',
        'case_id' => $filed->caseId, 'subject' => 'messaging.receipt_copies:'.$filed->caseId, 'data' => '{"at": "desk", "channel": "sms"}',
        'ip' => '192.0.2.120']);

    foreach (['messaging.receipt_copies', 'audit.events', 'intake.assisted_intakes', 'cases.cases'] as $table) {
        expect(DB::scalar("SELECT count(*) FROM {$table} t WHERE position(? IN t::text) > 0 OR position('911223344' IN t::text) > 0", [$code]))->toBe(0);
    }
});

it('sends the receipt once to the citizen\'s phone, in the case language, and tells only the filing clerk that it went', function () {
    $filed = dkrFile('+251 911 22 33 44');

    expect(dkrState($this->clerk, $filed->caseId))->toBe('sending')
        ->and(dkrSender())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0]);

    $sent = dkrGateway()->sent;
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe('+251911223344')
        ->and($sent[0]->text)->toContain($filed->receipt->display())
        ->and(dkrState($this->clerk, $filed->caseId))->toBe('sent')
        ->and(dkrState($this->otherClerk, $filed->caseId))->toBeNull()
        ->and(dkrState($this->triage, $filed->caseId))->toBeNull()
        ->and(dkrSender())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0]);
});

it('tells the clerk when the text could not be sent, and forgets the state after a day', function () {
    $filed = dkrFile();
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE messaging.receipt_copies SET given_up_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL WHERE case_id = ?', [$filed->caseId]);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(dkrState($this->clerk, $filed->caseId))->toBe('not_sent');

    dkrBackdate($filed->caseId, '23 hours 59 minutes');
    expect(dkrState($this->clerk, $filed->caseId))->toBe('not_sent');

    dkrBackdate($filed->caseId, '1 day 1 minute');
    expect(dkrState($this->clerk, $filed->caseId))->toBeNull();
});

it('queues nothing without a phone, and refuses a phone that is not an Ethiopian mobile before anything is filed', function () {
    $filed = dkrFile(null);

    expect(DB::scalar('SELECT count(*) FROM messaging.receipt_copies'))->toBe(0)
        ->and(dkrState($this->clerk, $filed->caseId))->toBeNull()
        ->and(fn () => dkrFile('0811 22 33 44'))->toThrow(InvalidArgumentException::class, 'Not an Ethiopian mobile number.')
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(1);
});

it('files nothing when the case would be in discreet mode, since no text may carry its receipt', function () {
    // A case that is in discreet mode from the start, as a sensitive category would make it.
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.dkr_discreet() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          NEW.sensitivity := 'sensitive';
          RETURN NEW;
        END $$;
        CREATE TRIGGER dkr_discreet BEFORE INSERT ON cases.cases FOR EACH ROW EXECUTE FUNCTION pg_temp.dkr_discreet();
        SQL);

    expect(fn () => dkrFile())->toThrow(InvalidArgumentException::class, 'A text may not carry the receipt of a case in discreet mode. Nothing was filed.')
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM messaging.receipt_copies'))->toBe(0);

    $filed = dkrFile(null);
    expect(DB::scalar('SELECT sensitivity FROM cases.cases WHERE id = ?', [$filed->caseId]))->toBe('sensitive')
        ->and(dkrSend($this->clerk, $filed->caseId))->toBe('55000');
});

it('lets only the clerk who filed the case queue its receipt, within 10 minutes, once', function () {
    $filed = dkrFile(null);

    expect(dkrSend($this->otherClerk, $filed->caseId))->toBe('42501')
        ->and(dkrSend($this->triage, $filed->caseId))->toBe('42501')
        ->and(dkrSend(null, $filed->caseId))->toBe('42501')
        ->and(dkrSend($this->clerk, '00000000-0000-7000-8000-00000000dead'))->toBe('42501');

    dkrBackdate($filed->caseId, '10 minutes 1 second');
    expect(dkrSend($this->clerk, $filed->caseId))->toBe('42501');

    dkrBackdate($filed->caseId, '9 minutes 50 seconds');
    expect(dkrSend($this->clerk, $filed->caseId))->toBe('');

    $sent = dkrFile();
    expect(dkrSend($this->clerk, $sent->caseId))->toBe('23505')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'receipt_copy.requested'"))->toBe(1);
});

it('lets only staff call the desk receipt functions', function () {
    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_function_privilege(r.rolname, ?, 'EXECUTE') ORDER BY r.rolname",
        [$function],
    ), 'rolname');

    expect($callers('intake.send_desk_receipt(uuid, text, text, text, inet)'))->toBe(['gms_staff'])
        ->and($callers('intake.desk_receipt_state(uuid)'))->toBe(['gms_staff']);
});
