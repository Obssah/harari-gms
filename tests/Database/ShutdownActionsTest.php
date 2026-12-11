<?php

use App\Actions\Sla\DeclareShutdown;
use App\Actions\Sla\EndShutdown;
use App\Actions\Sla\ListShutdowns;
use App\Domain\Sla\ShutdownAlreadyDeclared;
use App\Domain\Sla\ShutdownNotFound;
use App\Domain\Sla\ShutdownRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The shutdown actions of D05 (issue #248; sla-escalation.md §7; Q25).
| The rules themselves are tested in SlaCalendarTest; these tests check
| what the actions pass and how each refusal comes back. Synthetic staff
| and reasons only.
*/

const SDA_REASON = 'Synthetic: mobile internet is off across the region.';

function sdaStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** As gms_staff for $user, with a fresh step-up for $stepUp unless it is null; always rolled back. */
function sdaAs(StaffUser $user, ?string $stepUp, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, function () use ($stepUp, $callback): mixed {
        if ($stepUp !== null) {
            DB::select('SELECT access.record_step_up(?, NULL)', [$stepUp]);
        }

        return $callback();
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sda');
    $this->approver = $this->staff('Approver Sda');
    $this->head = sdaStaff('Head Sda', 'grievance_office_head');
    $this->deputy = sdaStaff('Deputy Sda', 'shutdown_deputy');
    $this->officer = sdaStaff('Officer Sda', 'case_officer');
});

it('declares a shutdown with the kind\'s public note, and records it', function () {
    $start = CarbonImmutable::now()->subHours(5)->startOfSecond();

    [$row, $event] = sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION, function () use ($start) {
        $id = app(DeclareShutdown::class)->handle($this->head, 'sms', $start->toIso8601String(), '  '.SDA_REASON.'  ', sourceIp: '192.0.2.10');

        return [
            DB::selectOne('SELECT id, kind, started_at, backdated, reason, public_note_key, declared_by FROM sla.shutdown_declarations WHERE id = ?', [$id]),
            DB::selectOne("SELECT actor_ref, source_ip::text AS ip, subject FROM audit.events WHERE action = 'sla.shutdown_declared' ORDER BY id DESC LIMIT 1"),
        ];
    });

    expect($row->kind)->toBe('sms')
        ->and(CarbonImmutable::parse($row->started_at)->equalTo($start))->toBeTrue()
        ->and($row->backdated)->toBeTrue()
        ->and($row->reason)->toBe(SDA_REASON)
        ->and($row->public_note_key)->toBe('sla.shutdown.sms')
        ->and($row->declared_by)->toBe($this->head->id)
        ->and($event->actor_ref)->toBe($this->head->id)
        ->and($event->ip)->toBe('192.0.2.10/32')
        ->and($event->subject)->toBe('sla.shutdown_declarations:'.$row->id);
});

it('declares from now when no start is given, with the note it is given', function () {
    $row = sdaAs($this->deputy, DeclareShutdown::STEP_UP_ACTION, function () {
        $id = app(DeclareShutdown::class)->handle($this->deputy, 'both', null, SDA_REASON, 'sla.shutdown.regional_blackout');

        return DB::selectOne('SELECT backdated, public_note_key, started_at = now() AS now FROM sla.shutdown_declarations WHERE id = ?', [$id]);
    });

    expect($row)->toEqual((object) ['backdated' => false, 'public_note_key' => 'sla.shutdown.regional_blackout', 'now' => true]);
});

it('refuses anyone else, a missing step-up, and a second open shutdown', function () {
    $declare = fn (StaffUser $user, ?string $stepUp) => sdaAs($user, $stepUp, fn () => app(DeclareShutdown::class)->handle($user, 'internet', null, SDA_REASON));

    expect(fn () => $declare($this->officer, DeclareShutdown::STEP_UP_ACTION))->toThrow(ShutdownRefused::class)
        ->and(fn () => $declare($this->head, null))->toThrow(StepUpRequired::class)
        ->and(fn () => $declare($this->head, EndShutdown::STEP_UP_ACTION))->toThrow(StepUpRequired::class);

    try {
        $declare($this->head, null);
    } catch (StepUpRequired $e) {
        expect($e->action)->toBe(DeclareShutdown::STEP_UP_ACTION)->and($e->caseId)->toBeNull();
    }

    $second = sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION, function () {
        app(DeclareShutdown::class)->handle($this->head, 'internet', null, SDA_REASON);
        DB::select("SELECT access.record_step_up('sla.shutdown_declare', NULL)");
        try {
            app(DeclareShutdown::class)->handle($this->head, 'sms', null, SDA_REASON);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    });
    expect($second)->toBeInstanceOf(ShutdownAlreadyDeclared::class);
});

it('refuses a kind, a reason or a start it cannot take', function () {
    $declare = fn (string $kind, ?string $start, string $reason) => sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION,
        fn () => app(DeclareShutdown::class)->handle($this->head, $kind, $start, $reason));

    expect(fn () => $declare('power', null, SDA_REASON))->toThrow(InvalidArgumentException::class, 'internet, sms, both')
        ->and(fn () => $declare('sms', null, 'Too short'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $declare('sms', CarbonImmutable::now()->subHours(73)->toIso8601String(), SDA_REASON))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $declare('sms', CarbonImmutable::now()->addHour()->toIso8601String(), SDA_REASON))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $declare('sms', 'yesterday-ish', SDA_REASON))->toThrow(InvalidArgumentException::class)
        ->and(fn () => sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION,
            fn () => app(DeclareShutdown::class)->handle($this->head, 'sms', null, SDA_REASON, 'shutdown.sms')))->toThrow(InvalidArgumentException::class);
});

it('ends the open shutdown with its own step-up, and records it', function () {
    [$row, $event] = sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION, function () {
        $id = app(DeclareShutdown::class)->handle($this->head, 'internet', CarbonImmutable::now()->subHours(10)->toIso8601String(), SDA_REASON);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->deputy->id]);
        DB::select('SELECT access.record_step_up(?, NULL)', [EndShutdown::STEP_UP_ACTION]);
        app(EndShutdown::class)->handle($this->deputy, $id, CarbonImmutable::now()->subHour()->toIso8601String(), 'Synthetic: the internet is back.', '192.0.2.11');

        return [
            DB::selectOne('SELECT ended_by, end_reason, ended_at < end_recorded_at AS backdated FROM sla.shutdown_declarations WHERE id = ?', [$id]),
            DB::selectOne("SELECT actor_ref, source_ip::text AS ip FROM audit.events WHERE action = 'sla.shutdown_ended' ORDER BY id DESC LIMIT 1"),
        ];
    });

    expect($row)->toEqual((object) ['ended_by' => $this->deputy->id, 'end_reason' => 'Synthetic: the internet is back.', 'backdated' => true])
        ->and($event)->toEqual((object) ['actor_ref' => $this->deputy->id, 'ip' => '192.0.2.11/32']);
});

it('refuses to end without its step-up, by anyone else, or a shutdown that is not open', function () {
    $outcome = function (StaffUser $user, ?string $stepUp, ?string $endedAt = null, string $id = '') {
        return sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION, function () use ($user, $stepUp, $endedAt, $id) {
            $open = app(DeclareShutdown::class)->handle($this->head, 'internet', CarbonImmutable::now()->subHours(2)->toIso8601String(), SDA_REASON);
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
            if ($stepUp !== null) {
                DB::select('SELECT access.record_step_up(?, NULL)', [$stepUp]);
            }
            try {
                app(EndShutdown::class)->handle($user, $id === '' ? $open : $id, $endedAt, 'Synthetic: the internet is back.');
            } catch (Throwable $e) {
                return $e;
            }

            return null;
        });
    };

    expect($outcome($this->deputy, EndShutdown::STEP_UP_ACTION))->toBeNull()
        ->and($outcome($this->deputy, null))->toBeInstanceOf(StepUpRequired::class)
        ->and($outcome($this->deputy, DeclareShutdown::STEP_UP_ACTION))->toBeInstanceOf(StepUpRequired::class)
        ->and($outcome($this->officer, EndShutdown::STEP_UP_ACTION))->toBeInstanceOf(ShutdownRefused::class)
        ->and($outcome($this->deputy, EndShutdown::STEP_UP_ACTION, CarbonImmutable::now()->subHours(3)->toIso8601String()))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome($this->deputy, EndShutdown::STEP_UP_ACTION, CarbonImmutable::now()->addHour()->toIso8601String()))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome($this->deputy, EndShutdown::STEP_UP_ACTION, id: (string) DB::scalar('SELECT gen_random_uuid()')))->toBeInstanceOf(ShutdownNotFound::class)
        ->and($outcome($this->deputy, null)?->action)->toBe(EndShutdown::STEP_UP_ACTION);
});

it('lists the open shutdown first, then the rest newest first, to any staff member', function () {
    $ids = sdaAs($this->head, DeclareShutdown::STEP_UP_ACTION, function () {
        $declare = function (string $kind, int $hoursBack): string {
            DB::select("SELECT access.record_step_up('sla.shutdown_declare', NULL)");

            return app(DeclareShutdown::class)->handle($this->head, $kind, CarbonImmutable::now()->subHours($hoursBack)->toIso8601String(), SDA_REASON);
        };
        $end = function (string $id, int $hoursBack): void {
            DB::select("SELECT access.record_step_up('sla.shutdown_end', NULL)");
            app(EndShutdown::class)->handle($this->head, $id, CarbonImmutable::now()->subHours($hoursBack)->toIso8601String(), 'Synthetic: service is back.');
        };

        $oldest = $declare('sms', 70);
        $end($oldest, 60);
        $middle = $declare('internet', 50);
        $end($middle, 40);
        $open = $declare('both', 30);

        return [
            'order' => [$open, $middle, $oldest],
            'list' => app(ListShutdowns::class)->handle($this->officer),
            'two' => app(ListShutdowns::class)->handle($this->officer, 2),
        ];
    });

    expect(array_column($ids['list'], 'id'))->toBe($ids['order'])
        ->and(array_column($ids['two'], 'id'))->toBe(array_slice($ids['order'], 0, 2))
        ->and($ids['list'][0])->toMatchArray(['kind' => 'both', 'open' => true, 'ended_at' => null, 'ended_by' => null, 'ended_by_name' => null,
            'declared_by' => $this->head->id, 'declared_by_name' => 'Head Sda', 'backdated' => true, 'reason' => SDA_REASON, 'public_note_key' => 'sla.shutdown.both'])
        ->and($ids['list'][1])->toMatchArray(['open' => false, 'ended_by' => $this->head->id, 'ended_by_name' => 'Head Sda', 'end_reason' => 'Synthetic: service is back.'])
        ->and($ids['list'][1]['end_recorded_at'])->toBeString()
        ->and(fn () => app(ListShutdowns::class)->handle($this->officer, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ListShutdowns::class)->handle($this->officer, ListShutdowns::MAX_ROWS + 1))->toThrow(InvalidArgumentException::class)
        ->and(sdaAs($this->officer, null, fn () => app(ListShutdowns::class)->handle($this->officer, ListShutdowns::MAX_ROWS)))->toBe([]);
});
