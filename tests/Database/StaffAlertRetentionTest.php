<?php

use App\Actions\Audit\ApplyRetention;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The 90-day deletion of staff alerts and of a disabled person's alert
| choice (issue #206; notifications.md §6; Q70, Q71). Synthetic staff and
| numbers only.
*/

const SAR_PHONE = '+251911000081';

function sarStaff(string $name, ?int $disabledDaysAgo = null): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale, phone) VALUES (?, 'sms', 'daily', 'am', ?)",
        [$id, SAR_PHONE],
    );
    if ($disabledDaysAgo !== null) {
        DB::update(
            "UPDATE access.staff_users SET status = 'disabled', disabled_at = clock_timestamp() - make_interval(days => ?) WHERE id = ?",
            [$disabledDaysAgo, $id],
        );
    }

    return $id;
}

/** An alert in $status, queued $daysAgo days ago, with the columns its status needs. */
function sarAlert(string $staffId, string $status, int $daysAgo): string
{
    $empty = $status === 'empty';

    return (string) DB::scalar(
        "INSERT INTO messaging.staff_alerts (staff_user_id, cadence, channel, locale, case_count, newest_item_at, status, queued_at,
                                             claimed_at, attempts, provider, ended_at, cancel_reason)
         SELECT ?, 'daily', 'sms', 'am', ?, CASE WHEN ? THEN NULL ELSE q END, ?, q,
                CASE WHEN ? = 'sending' THEN q END,
                CASE WHEN ? IN ('sent', 'failed') THEN 1 ELSE 0 END,
                CASE WHEN ? = 'sent' THEN 'fake' END,
                CASE WHEN ? IN ('sent', 'failed', 'cancelled') THEN q + interval '1 minute' END,
                CASE WHEN ? = 'cancelled' THEN 'stale' END
         FROM (SELECT clock_timestamp() - make_interval(days => ?) AS q) t
         RETURNING id",
        [$staffId, $empty ? 0 : 2, $empty, $status, $status, $status, $status, $status, $status, $daysAgo],
    );
}

/**
 * The worker's purge, in a savepoint that is rolled back.
 *
 * @return array{result: array{alerts: int, choices: int}, alerts: list<string>, choices: list<string>, events: list<array<string, int>>}|string
 */
function sarPurge(string $role = 'gms_worker'): array|string
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        $result = (array) DB::selectOne('SELECT alerts, choices FROM messaging.purge_staff_alerts()');
        DB::statement('RESET ROLE');

        return [
            'result' => $result,
            'alerts' => array_column(DB::select('SELECT id FROM messaging.staff_alerts ORDER BY id'), 'id'),
            'choices' => array_column(DB::select('SELECT staff_user_id FROM access.staff_alert_choices ORDER BY staff_user_id'), 'staff_user_id'),
            'events' => array_map(
                fn (object $e): array => json_decode($e->data, true),
                DB::select("SELECT data FROM audit.events WHERE action = 'retention.staff_alerts_deleted'"),
            ),
        ];
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

function sarState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

it('deletes the alerts that ended or found nothing, once queued 90 days ago, and keeps the rest', function () {
    $staff = sarStaff('Officer Sar');
    $gone = [];
    foreach (['sent', 'failed', 'cancelled', 'empty'] as $status) {
        $gone[] = sarAlert($staff, $status, 91);
    }
    $kept = [
        sarAlert($staff, 'sent', 89),
        sarAlert($staff, 'empty', 89),
        sarAlert($staff, 'queued', 91),
        sarAlert($staff, 'sending', 91),
    ];
    sort($kept);

    $purge = sarPurge();
    expect($purge['result'])->toBe(['alerts' => 4, 'choices' => 0])
        ->and($purge['alerts'])->toBe($kept)
        ->and($purge['choices'])->toBe([$staff])
        ->and($purge['events'])->toBe([['alerts' => 4, 'choices' => 0]]);
});

it('deletes the alert choice and number of an account disabled 90 days ago', function () {
    $active = sarStaff('Active Officer Sar');
    $recent = sarStaff('Recently Disabled Officer Sar', 89);
    $old = sarStaff('Long Disabled Officer Sar', 91);
    $kept = [$active, $recent];
    sort($kept);

    $purge = sarPurge();
    expect($purge['result'])->toBe(['alerts' => 0, 'choices' => 1])
        ->and($purge['choices'])->toBe($kept)
        ->and($purge['events'])->toBe([['alerts' => 0, 'choices' => 1]])
        ->and(DB::scalar('SELECT count(*) FROM access.staff_alert_choices WHERE staff_user_id = ?', [$old]))->toBe(1);
});

it('audits nothing when nothing went', function () {
    sarAlert(sarStaff('Officer Sar'), 'sent', 10);

    expect(sarPurge())->toMatchArray(['result' => ['alerts' => 0, 'choices' => 0], 'events' => []]);
});

it('lets an alert be deleted only once it has ended and is 90 days old, and only the worker purge', function () {
    $staff = sarStaff('Officer Sar');
    $delete = fn (string $id): string => sarState('DELETE FROM messaging.staff_alerts WHERE id = ?', [$id]);

    expect($delete(sarAlert($staff, 'sent', 91)))->toBe('')
        ->and($delete(sarAlert($staff, 'empty', 91)))->toBe('')
        ->and($delete(sarAlert($staff, 'sent', 89)))->toBe('55000')
        ->and($delete(sarAlert($staff, 'queued', 91)))->toBe('55000')
        ->and($delete(sarAlert($staff, 'sending', 91)))->toBe('55000');

    foreach (['gms_staff', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect(sarPurge($role))->toBe('42501');
    }
});

it('runs in the daily retention run', function () {
    $staff = sarStaff('Officer Sar', 91);
    sarAlert($staff, 'cancelled', 120);

    expect(app(ApplyRetention::class)->handle())->toMatchArray(['staff_alerts' => 1, 'staff_alert_choices' => 1]);

    sarAlert(sarStaff('Other Officer Sar', 95), 'failed', 100);
    Artisan::call('gms:retention');
    expect(Artisan::output())->toContain('deleted 1 staff alert(s) and 1 staff alert choice(s)');
});
