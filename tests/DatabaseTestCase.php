<?php

namespace Tests;

use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Tests that need PostgreSQL (data-model.md §5, §11).
 *
 * The connection must be a superuser or a role that can create roles, as the
 * CI service user is. Once per run, the GMS schemas are dropped and rebuilt:
 * database/sql/roles.sql, then the migrations. Each test then runs in a
 * transaction that is rolled back.
 *
 * Tests act as a runtime role with asRole(), which uses SET LOCAL ROLE inside
 * a savepoint, so row-level security applies exactly as for a real
 * connection of that role, and everything is undone afterwards.
 */
abstract class DatabaseTestCase extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    public const GMS_SCHEMAS = [
        'cases', 'identity', 'sla', 'messaging', 'evidence', 'directory',
        'config', 'access', 'ai', 'analytics', 'audit', 'citizen',
        'intake',
    ];

    /** @var list<string> */
    public const RUNTIME_ROLES = ['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator'];

    private static bool $prepared = false;

    protected function setUp(): void
    {
        if (! self::$prepared) {
            $this->refreshApplication();
            $this->prepareDatabase();
            self::$prepared = true;
        }

        parent::setUp();
    }

    private function prepareDatabase(): void
    {
        DB::unprepared('DROP SCHEMA IF EXISTS '.implode(', ', self::GMS_SCHEMAS).' CASCADE');
        DB::unprepared('DROP TABLE IF EXISTS public.migrations');
        DB::unprepared((string) file_get_contents(base_path('database/sql/roles.sql')));

        // PostgreSQL 18 has uuidv7(). Older local servers get a stand-in,
        // for tests only; CI and production run PostgreSQL 18.
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
              IF current_setting('server_version_num')::int < 180000 THEN
                CREATE OR REPLACE FUNCTION public.uuidv7() RETURNS uuid
                LANGUAGE sql VOLATILE AS 'SELECT gen_random_uuid()';
              END IF;
            END $$;
            SQL);

        Artisan::call('migrate', ['--force' => true]);
    }

    /**
     * Run $callback as a runtime role, optionally with app.staff_id set,
     * inside a savepoint that is always rolled back.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function asRole(string $role, ?string $staffId, Closure $callback): mixed
    {
        DB::beginTransaction();

        try {
            DB::statement('SET LOCAL ROLE '.$role);
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);

            return $callback();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * True when $callback fails with "insufficient privilege" (SQLSTATE 42501).
     */
    protected function isDenied(Closure $callback): bool
    {
        // Its own savepoint, so a refused statement does not abort the
        // transaction for the checks that follow.
        DB::beginTransaction();

        try {
            $callback();
        } catch (QueryException $e) {
            DB::rollBack();

            if ($e->getCode() === '42501') {
                return true;
            }

            throw $e;
        }

        DB::commit();

        return false;
    }

    /**
     * Insert a staff user as the test's superuser, bypassing RLS. Returns its id.
     */
    protected function staff(string $name): string
    {
        return (string) DB::scalar(
            'INSERT INTO access.staff_users (name, email) VALUES (?, ?) RETURNING id',
            [$name, strtolower(str_replace(' ', '.', $name)).'@staff.gms.invalid'],
        );
    }

    /**
     * Record a fresh step-up for $staffId on $action and $caseId, as a
     * correct authenticator code does. Returns the grant's id.
     */
    protected function stepUp(string $staffId, string $action, ?string $caseId): string
    {
        return (string) StaffContext::run($staffId, fn () => DB::scalar('SELECT access.record_step_up(?, ?::uuid)', [$action, $caseId]));
    }

    /**
     * Insert a case as the test's superuser. Returns its id.
     */
    protected function case(string $reference, ?string $leadOfficeId, string $sensitivity = 'normal'): string
    {
        return (string) DB::scalar(
            'INSERT INTO cases.cases (reference, lead_office_id, sensitivity) VALUES (?, ?, ?) RETURNING id',
            [$reference, $leadOfficeId, $sensitivity],
        );
    }

    /**
     * The references of the cases $staffId can see as gms_staff, sorted.
     *
     * @return list<string>
     */
    protected function visibleTo(?string $staffId): array
    {
        return $this->asRole('gms_staff', $staffId, fn () => array_map(
            fn (object $row): string => $row->reference,
            DB::select('SELECT reference FROM cases.cases ORDER BY reference'),
        ));
    }
}
