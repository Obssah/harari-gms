<?php

use App\Actions\Audit\RetentionPolicies;
use App\Domain\Audit\RetentionChangeRefused;
use App\Domain\Audit\RetentionClassNotFound;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The DPO's retention policies (D10; issue #295; Q108). Synthetic cases
| only, closed in the past directly as the superuser. ⚠ The periods are
| working values (Q11, LQ-16).
*/

const RTP_REASON = 'Synthetic reason: the retention schedule was revised.';

function rtpStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

function rtpStepUp(StaffUser $user): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('retention.policy_change', NULL)"));
}

/** Changes the period as $user after a fresh step-up. */
function rtpChange(StaffUser $user, int $years, int $months = 0, string $class = 'standard', string $reason = RTP_REASON): void
{
    rtpStepUp($user);
    test()->retention->change($user, $class, $years, $months, $reason, '192.0.2.61');
}

/** A case closed $ago (an SQL interval) ago. */
function rtpClosedCase(string $reference, string $ago): string
{
    $case = test()->case($reference, null);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() - ?::interval, state_changed_at = now() - ?::interval WHERE id = ?",
        [$ago, $ago, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $case;
}

/** @return list<string> */
function rtpDue(): array
{
    return array_map(fn (object $r): string => $r->id, DB::select('SELECT id FROM audit.retention_due(100) AS id'));
}

/** Moves the last change of $class back by $days days, as if they had passed. */
function rtpAge(int $days, string $class = 'standard'): void
{
    DB::update('UPDATE config.retention_policies SET changed_at = changed_at - make_interval(days => ?) WHERE retention_class = ?', [$days, $class]);
}

function rtpThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rtp');
    $this->approver = $this->staff('Approver Rtp');
    $this->dpo = rtpStaff('DPO Rtp', 'dpo');
    $this->admin = rtpStaff('Admin Rtp', 'administrator');
    $this->retention = new RetentionPolicies;
});

it('lists each retention class, the default first, for any staff member', function () {
    DB::insert("INSERT INTO config.retention_policies (retention_class, keep_for, then_do) VALUES ('archive', interval '10 years', 'anonymise')");

    expect($this->retention->list($this->admin))->toBe([
        ['retention_class' => 'standard', 'keep_for' => '5 years', 'in_force' => '5 years', 'then_do' => 'anonymise', 'is_default' => true,
            'full_effect_at' => null, 'changed_at' => null, 'changed_by_name' => null, 'change_reason' => null],
        ['retention_class' => 'archive', 'keep_for' => '10 years', 'in_force' => '10 years', 'then_do' => 'anonymise', 'is_default' => false,
            'full_effect_at' => null, 'changed_at' => null, 'changed_by_name' => null, 'change_reason' => null],
    ]);
});

it('applies a longer period at once, keeps the reason, audits it and spends the step-up', function () {
    $case = rtpClosedCase('HR-2026-RTP01', '6 years');
    expect(rtpDue())->toBe([$case]);

    rtpChange($this->dpo, 7, 6);

    $row = $this->retention->list($this->admin)[0];
    expect([$row['keep_for'], $row['in_force'], $row['full_effect_at'], $row['changed_by_name'], $row['change_reason']])
        ->toBe(['7 years 6 mons', '7 years 6 mons', null, 'DPO Rtp', RTP_REASON])
        ->and($row['changed_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and(rtpDue())->toBe([])
        ->and(DB::selectOne("SELECT actor_ref, actor_role, subject, data->>'from' AS f, data->>'to' AS t, data->>'reason' AS reason, host(source_ip) AS ip FROM audit.events WHERE action = 'retention.policy_changed'"))
        ->toEqual((object) ['actor_ref' => $this->dpo->id, 'actor_role' => 'dpo', 'subject' => 'config.retention_policies:standard',
            'f' => '5 years', 't' => '7 years 6 mons', 'reason' => RTP_REASON, 'ip' => '192.0.2.61'])
        ->and(rtpThrown(fn () => $this->retention->change($this->dpo, 'standard', 8, 0, RTP_REASON)))->toBeInstanceOf(StepUpRequired::class);
});

it('applies a shorter period in full only 30 days after the change', function () {
    $case = rtpClosedCase('HR-2026-RTP02', '3 years');
    rtpChange($this->dpo, 2);

    $row = $this->retention->list($this->admin)[0];
    expect([$row['keep_for'], $row['in_force']])->toBe(['2 years', '5 years'])
        ->and($row['full_effect_at'])->toBe(DB::scalar("SELECT to_char((changed_at + interval '30 days') AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') FROM config.retention_policies WHERE retention_class = 'standard'"))
        ->and(rtpDue())->toBe([]);

    rtpAge(29);
    expect(rtpDue())->toBe([]);

    rtpAge(2);
    $row = $this->retention->list($this->admin)[0];
    expect(rtpDue())->toBe([$case])
        ->and([$row['in_force'], $row['full_effect_at']])->toBe(['2 years', null]);
});

it('keeps the longest period in force through a second shortening, and loses nothing when a change is undone', function () {
    $case = rtpClosedCase('HR-2026-RTP03', '4 years');
    rtpChange($this->dpo, 3);
    rtpAge(10);
    rtpChange($this->dpo, 2);

    expect($this->retention->list($this->admin)[0]['in_force'])->toBe('5 years')
        ->and(DB::scalar("SELECT data->>'in_force' FROM audit.events WHERE action = 'retention.policy_changed' ORDER BY id DESC LIMIT 1"))->toBe('5 years')
        ->and(rtpDue())->toBe([]);

    rtpChange($this->dpo, 5);
    rtpAge(31);
    expect($this->retention->list($this->admin)[0]['in_force'])->toBe('5 years')
        ->and(rtpDue())->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'retention.policy_changed'"))->toBe(3)
        ->and($case)->toBeString();
});

it('lets only the DPO change a period', function () {
    rtpStepUp($this->admin);
    $refused = rtpThrown(fn () => $this->retention->change($this->admin, 'standard', 7, 0, RTP_REASON));

    expect($refused)->toBeInstanceOf(RetentionChangeRefused::class)
        ->and($refused?->getMessage())->toBe('Only the DPO changes a retention period.')
        ->and($this->retention->list($this->admin)[0]['keep_for'])->toBe('5 years')
        ->and(test()->asRole('gms_staff', $this->dpo->id, function (): string {
            try {
                DB::update("UPDATE config.retention_policies SET keep_for = interval '1 year'");

                return '';
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
        }))->toBe('42501');
});

it('refuses a period, class or reason it cannot take', function (Closure $call, string $class, ?string $message) {
    rtpStepUp($this->dpo);
    $e = rtpThrown(fn () => $call($this->retention, $this->dpo));

    expect($e)->toBeInstanceOf($class);
    if ($message !== null) {
        expect($e?->getMessage())->toBe($message);
    }
    expect($this->retention->list($this->admin)[0]['keep_for'])->toBe('5 years');
})->with([
    'under a year' => [fn ($r, $d) => $r->change($d, 'standard', 0, 11, RTP_REASON), InvalidArgumentException::class, 'A retention period is 1 to 30 years.'],
    'over 30 years' => [fn ($r, $d) => $r->change($d, 'standard', 30, 1, RTP_REASON), InvalidArgumentException::class, 'A retention period is 1 to 30 years.'],
    'twelve months' => [fn ($r, $d) => $r->change($d, 'standard', 6, 12, RTP_REASON), InvalidArgumentException::class, 'A period is whole years and 0 to 11 months.'],
    'negative months' => [fn ($r, $d) => $r->change($d, 'standard', 6, -1, RTP_REASON), InvalidArgumentException::class, 'A period is whole years and 0 to 11 months.'],
    'negative years' => [fn ($r, $d) => $r->change($d, 'standard', -1, 0, RTP_REASON), InvalidArgumentException::class, 'A period is whole years and 0 to 11 months.'],
    'the same period' => [fn ($r, $d) => $r->change($d, 'standard', 5, 0, RTP_REASON), InvalidArgumentException::class, 'The class already keeps cases for that period.'],
    'a short reason' => [fn ($r, $d) => $r->change($d, 'standard', 6, 0, 'Too short'), InvalidArgumentException::class, 'A change needs a reason of 10 to 2000 characters.'],
    'an unknown class' => [fn ($r, $d) => $r->change($d, 'forever', 6, 0, RTP_REASON), RetentionClassNotFound::class, null],
]);

it('keeps the reason trimmed, and refuses a call with no reason or period', function () {
    rtpChange($this->dpo, 6, 0, 'standard', '  '.RTP_REASON."\n");

    expect($this->retention->list($this->admin)[0]['change_reason'])->toBe(RTP_REASON)
        ->and(DB::scalar("SELECT data->>'reason' FROM audit.events WHERE action = 'retention.policy_changed'"))->toBe(RTP_REASON);

    foreach (['NULL, ?', "interval '7 years', NULL"] as $args) {
        rtpStepUp($this->dpo);
        $code = StaffContext::run($this->dpo->id, function () use ($args): string {
            try {
                DB::select("SELECT config.change_retention_period('standard', {$args}, NULL)", str_contains($args, '?') ? [RTP_REASON] : []);

                return '';
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
        });
        expect($code)->toBe('23502');
    }
});

it('allows exactly 1 and exactly 30 years', function () {
    rtpChange($this->dpo, 1);
    rtpChange($this->dpo, 30);

    expect($this->retention->list($this->admin)[0]['keep_for'])->toBe('30 years');
});
