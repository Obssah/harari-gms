<?php

use App\Actions\Audit\ApplyRetention;
use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The 90-day deletion of the notice sender's logs (issue #188;
| notifications.md §7.5). Synthetic cases; no text and no contact.
*/

function slCase(): string
{
    return app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic complaint about a water point.', descriptionLanguage: 'en',
    ), '583921')->caseId;
}

/**
 * A notice made $daysAgo days ago, with one delivery attempt and one
 * contact read made $logDaysAgo days ago (none when null).
 */
function slLog(string $case, int $daysAgo, string $status = 'sent', ?int $logDaysAgo = -1): string
{
    $logDaysAgo = $logDaysAgo === -1 ? $daysAgo : $logDaysAgo;
    $outbox = (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, status, created_at, available_at)
         VALUES (?, 'sms', 'citizen.notice.generic', 'om', '{t3}', ?, clock_timestamp() - make_interval(days => ?), clock_timestamp() - make_interval(days => ?)) RETURNING id",
        [$case, $status, $daysAgo, $daysAgo],
    );
    if ($logDaysAgo !== null) {
        DB::insert(
            "INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, created_at) VALUES (?, 1, 'test_gateway', 'accepted', clock_timestamp() - make_interval(days => ?))",
            [$outbox, $logDaysAgo],
        );
        DB::insert('INSERT INTO messaging.contact_reads (outbox_id, created_at) VALUES (?, clock_timestamp() - make_interval(days => ?))', [$outbox, $logDaysAgo]);
    }

    return $outbox;
}

/** @return array{0: int, 1: int, 2: int} whether the notice is left, and its attempts and reads */
function slLeft(string $outbox): array
{
    return [
        (int) DB::scalar('SELECT count(*) FROM messaging.notification_outbox WHERE id = ?', [$outbox]),
        (int) DB::scalar('SELECT count(*) FROM messaging.delivery_attempts WHERE outbox_id = ?', [$outbox]),
        (int) DB::scalar('SELECT count(*) FROM messaging.contact_reads WHERE outbox_id = ?', [$outbox]),
    ];
}

/** @return array<string, mixed>|string what the worker's purge returned and audited, or the SQLSTATE */
function slPurge(string $role = 'gms_worker'): array|string
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $row = DB::selectOne('SELECT notices, attempts, reads FROM messaging.purge_sender_log()');
        DB::statement('RESET ROLE');
        DB::commit();
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
    $events = DB::select("SELECT data FROM audit.events WHERE action = 'retention.sender_log_deleted'");

    return ['notices' => $row->notices, 'attempts' => $row->attempts, 'reads' => $row->reads, 'events' => count($events)]
        + ($events === [] ? [] : ['data' => json_decode($events[0]->data, true)]);
}

beforeEach(function () {
    $this->case = slCase();
    $this->granter = $this->staff('Granter Sl');
});

it('deletes attempts, reads and ended notices older than 90 days, and keeps the rest', function () {
    $old = slLog($this->case, 91);
    $recent = slLog($this->case, 89);
    $cancelled = slLog($this->case, 95, 'cancelled', null);
    $failed = slLog($this->case, 95, 'failed', null);
    $waiting = slLog($this->case, 95, 'queued', null);
    $lateTry = slLog($this->case, 91, 'sent', 89);
    $lateAttempt = slLog($this->case, 91, 'sent', null);
    DB::insert("INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, created_at) VALUES (?, 1, 'test_gateway', 'accepted', clock_timestamp() - interval '89 days')", [$lateAttempt]);
    $lateRead = slLog($this->case, 91, 'sent', null);
    DB::insert("INSERT INTO messaging.contact_reads (outbox_id, created_at) VALUES (?, clock_timestamp() - interval '89 days')", [$lateRead]);

    expect(slPurge())->toBe(['notices' => 3, 'attempts' => 1, 'reads' => 1, 'events' => 1, 'data' => ['reads' => 1, 'notices' => 3, 'attempts' => 1]])
        ->and(slLeft($old))->toBe([0, 0, 0])
        ->and(slLeft($cancelled))->toBe([0, 0, 0])
        ->and(slLeft($failed))->toBe([0, 0, 0])
        // not ended, or still pointed at by a younger try
        ->and(slLeft($waiting))->toBe([1, 0, 0])
        ->and(slLeft($lateTry))->toBe([1, 1, 1])
        ->and(slLeft($lateAttempt))->toBe([1, 1, 0])
        ->and(slLeft($lateRead))->toBe([1, 0, 1])
        ->and(slLeft($recent))->toBe([1, 1, 1]);

    expect(app(ApplyRetention::class)->handle())->toMatchArray(['sender_notices' => 0, 'sender_attempts' => 0, 'sender_reads' => 0])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'retention.sender_log_deleted'"))->toBe(1);
});

it('audits a run that deleted only notices', function () {
    $ended = slLog($this->case, 100, 'cancelled', null);

    expect(slPurge())->toBe(['notices' => 1, 'attempts' => 0, 'reads' => 0, 'events' => 1, 'data' => ['reads' => 0, 'notices' => 1, 'attempts' => 0]])
        ->and(slLeft($ended))->toBe([0, 0, 0]);
});

it('writes no audit event when nothing is old enough', function () {
    slLog($this->case, 10);
    slLog($this->case, 100, 'queued', null);

    expect(slPurge())->toBe(['notices' => 0, 'attempts' => 0, 'reads' => 0, 'events' => 0]);
});

it('keeps the records of a case on a legal hold', function () {
    $other = slCase();
    $held = slLog($this->case, 120);
    $heldBare = slLog($this->case, 120, 'cancelled', null);
    $free = slLog($other, 120);
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, case_id, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('case', ?, 'litigation', 'Synthetic: kept for a court.', ?, gen_random_uuid())",
        [$this->case, $this->granter],
    );

    expect(app(ApplyRetention::class)->handle())->toMatchArray(['sender_notices' => 1, 'sender_attempts' => 1, 'sender_reads' => 1])
        ->and(slLeft($held))->toBe([1, 1, 1])
        ->and(slLeft($heldBare))->toBe([1, 0, 0])
        ->and(slLeft($free))->toBe([0, 0, 0]);
});

it('lets only the worker run it, and the guards still refuse an early delete', function () {
    $recent = slLog($this->case, 89);
    $waiting = slLog($this->case, 95, 'queued', null);
    $youngEnded = slLog($this->case, 85, 'sent', null);

    foreach (['gms_staff', 'gms_citizen', 'gms_audit', 'gms_report'] as $role) {
        expect(slPurge($role))->toBe('42501');
    }

    $delete = fn (string $sql, string $id) => fn () => DB::transaction(fn () => DB::delete($sql, [$id]));

    expect($delete('DELETE FROM messaging.delivery_attempts WHERE outbox_id = ?', $recent))->toThrow(QueryException::class, 'kept 90 days')
        ->and($delete('DELETE FROM messaging.contact_reads WHERE outbox_id = ?', $recent))->toThrow(QueryException::class, 'kept 90 days')
        ->and($delete('DELETE FROM messaging.notification_outbox WHERE id = ?', $waiting))->toThrow(QueryException::class, 'ended and is 90 days old')
        ->and($delete('DELETE FROM messaging.notification_outbox WHERE id = ?', $youngEnded))->toThrow(QueryException::class, 'ended and is 90 days old');
});

it('reports the counts from the command', function () {
    slLog($this->case, 100);

    expect(Artisan::call('gms:retention'))->toBe(0)
        ->and(Artisan::output())->toContain('deleted 1 notice(s), 1 delivery attempt(s) and 1 contact read(s)');
});
