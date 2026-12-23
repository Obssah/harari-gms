<?php

use App\Support\Health\Checks\FailedJobsCheck;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Laravel's failed-job store (issue #1081; Q300). The first staging deploy
| found it missing: the health check failed and a job that gave up could
| not be recorded.
*/

it('records, counts and removes a job that gave up', function () {
    $failer = app('queue.failer');

    $payload = (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'Example']);
    $id = $failer->log('redis', 'default', $payload, new RuntimeException('gave up'));

    expect($failer->count())->toBe(1)
        ->and($failer->find($id)?->queue)->toBe('default')
        ->and($failer->forget($id))->toBeTrue()
        ->and($failer->count())->toBe(0);
});

it('lets the health check count failed jobs', function () {
    $result = FailedJobsCheck::new()->run();

    expect($result->status->value)->toBe('ok')
        ->and($result->meta)->toBe(['failed' => 0]);
});

it('lets only the worker read or change failed jobs', function () {
    $roles = DB::select(<<<'SQL'
        SELECT r.rolname,
               has_table_privilege(r.rolname, 'public.failed_jobs', 'SELECT') AS can_select,
               has_table_privilege(r.rolname, 'public.failed_jobs', 'INSERT') AS can_insert,
               has_table_privilege(r.rolname, 'public.failed_jobs', 'DELETE') AS can_delete,
               has_table_privilege(r.rolname, 'public.failed_jobs', 'UPDATE') AS can_update
        FROM pg_roles r
        WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit')
        ORDER BY r.rolname
        SQL);

    foreach ($roles as $role) {
        $worker = $role->rolname === 'gms_worker';
        expect([$role->can_select, $role->can_insert, $role->can_delete])->toBe([$worker, $worker, $worker], $role->rolname)
            ->and($role->can_update)->toBeFalse($role->rolname);
    }
    expect(DB::scalar("SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = 'failed_jobs'"))->toBe('gms_owner');
});

it('prunes failed jobs after 7 days, on the scheduler', function () {
    config(['gms.site' => 'scheduler']);
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:prune-failed'));

    expect($event)->not->toBeNull()
        ->and((string) $event->command)->toContain('--hours=168')
        ->and($event->filtersPass(app()))->toBeTrue();
});
