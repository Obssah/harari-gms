<?php

use App\Actions\Access\CreateFirstAdmin;
use App\Actions\Demo\DemoCaseWork;
use App\Actions\Demo\FillDemoData;
use App\Domain\Access\DemoDataRefused;
use Database\Seeders\DirectorySeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
| Demo data on a staging installation (ADR-0048; issue #1165):
| `gms:demo-data` has the demo staff work the test cases through a spread
| of states, adds the demo categories and, with --more, files new test
| grievances at the desk, all through the staff pages' actions. The demo
| staff are made by the test superuser, as the migrator makes them; the
| command runs as gms_staff, as with the staff site's settings, so RLS and
| the rules apply. Synthetic people and texts only.
*/

beforeEach(function (): void {
    $this->seed(DirectorySeeder::class);
    app(CreateFirstAdmin::class)->handle('Synthetic Sole Admin Ddt', 'sole.admin.ddt@synthetic.gms.test', Hash::make('green lantern under seven hills'));
    $this->artisan('gms:demo-staff', ['--yes' => true])->assertExitCode(0)->run();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function (): void {
    DB::statement('RESET ROLE');
});

/** Reads as the test superuser, then goes back to gms_staff. */
function ddtRead(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** Runs the command without asking, with $options, and checks its exit code. */
function ddtRun(array $options = [], int $exitCode = 0): void
{
    test()->artisan('gms:demo-data', ['--yes' => true] + $options)->assertExitCode($exitCode)->run();
}

/** @return array<string, string> each case's state, by reference */
function ddtStates(): array
{
    return ddtRead(fn (): array => array_column(DB::select('SELECT reference, state FROM cases.cases ORDER BY reference'), 'state', 'reference'));
}

/** @return array<string, string> each demo account's demo key, by id */
function ddtKeys(): array
{
    return ddtRead(fn (): array => array_column(DB::select('SELECT id, demo_key FROM access.staff_users WHERE demo_key IS NOT NULL'), 'demo_key', 'id'));
}

/**
 * The staff's work on case $number, oldest first, as "event by demo-key"
 * lines; a state change is named by its action.
 *
 * @return list<string>
 */
function ddtTrail(int $number): array
{
    $keys = ddtKeys();
    $rows = ddtRead(fn (): array => DB::select(<<<'SQL'
        SELECT e.action, e.data->>'action' AS what, e.actor_ref FROM audit.events e JOIN cases.cases c ON c.id = e.case_id
        WHERE c.reference LIKE ? AND e.actor_kind = 'staff'
          AND e.action IN ('case.state_changed', 'case.category_set', 'note.added', 'message.posted', 'hold.requested', 'hold.request_approved', 'auth.step_up')
        ORDER BY e.id
    SQL, ['%-'.sprintf('%06d', $number)]));

    return array_map(
        fn (object $e): string => ($e->action === 'case.state_changed' ? $e->what : $e->action).' by '.($keys[$e->actor_ref] ?? 'someone else'),
        $rows,
    );
}

it('files new test grievances at the desk as the demo intake clerk, and leaves them new', function (): void {
    $this->artisan('gms:demo-data', ['--more' => null, '--yes' => true])
        ->expectsOutputToContain('demo_water_supply')
        ->expectsOutputToContain('No test case with a plan is in the demo staff\'s queues.')
        ->expectsOutputToContain('Filed 5 new test grievance(s) at the desk')
        ->doesntExpectOutputToContain('@')
        ->assertExitCode(0)
        ->run();

    $cases = ddtRead(fn (): array => DB::select('SELECT id, state, channel, description FROM cases.cases ORDER BY reference'));
    $keys = ddtKeys();
    $filers = ddtRead(fn (): array => DB::select("SELECT DISTINCT actor_ref FROM audit.events WHERE action = 'case.state_changed' AND data->>'action' = 'register_case'"));

    expect($cases)->toHaveCount(5)
        ->and(array_unique(array_column($cases, 'state')))->toBe(['registered'])
        ->and(array_unique(array_column($cases, 'channel')))->toBe(['assisted'])
        ->and(array_filter(array_column($cases, 'description'), fn (string $text): bool => ! str_starts_with($text, '(TEST) ')))->toBe([])
        ->and(array_map(fn (object $row): string => $keys[$row->actor_ref] ?? 'someone else', $filers))->toBe(['intake-clerk']);
});

it('refuses a wrong number of new grievances, and files none', function (mixed $more): void {
    ddtRun(['--more' => $more], 1);

    expect(ddtStates())->toBe([]);
})->with(['abc', '0', '51']);

it('takes the test cases through a spread of states, as the demo staff, through the rules', function (): void {
    ddtRun(['--more' => 11]);
    $states = ddtStates();
    expect(array_map(fn (string $reference): ?int => DemoCaseWork::number($reference), array_keys($states)))->toBe(range(1, 11));

    $this->artisan('gms:demo-data', ['--yes' => true])
        ->expectsOutputToContain('left new, for triage')
        ->expectsOutputToContain('resolution approved')
        ->doesntExpectOutputToContain('stopped at')
        ->doesntExpectOutputToContain('@')
        ->assertExitCode(0)
        ->run();

    expect(array_values(ddtStates()))->toBe([
        'registered', 'registered', 'triage', 'assigned', 'investigation', 'investigation',
        'awaiting_citizen', 'on_hold', 'pending_approval', 'resolved', 'registered',
    ])->and(ddtTrail(10))->toBe([
        'register_case by intake-clerk',
        'start_triage by triage-officer',
        'case.category_set by triage-officer',
        'route_case by triage-officer',
        'accept_case by case-officer-water',
        'message.posted by case-officer-water',
        'propose_resolution by case-officer-water',
        'auth.step_up by supervisor-water',
        'approve_resolution by supervisor-water',
    ])->and(ddtTrail(4))->toBe([
        'register_case by intake-clerk',
        'start_triage by triage-officer',
        'case.category_set by triage-officer',
        'route_case by triage-officer',
    ])->and(ddtTrail(8))->toContain('hold.requested by case-officer-water', 'hold.request_approved by supervisor-water')
        ->and(ddtTrail(11))->toBe(['register_case by intake-clerk']);

    $proposals = ddtRead(fn (): array => DB::select(<<<'SQL'
        SELECT right(c.reference, 2) AS n, p.decision FROM cases.resolution_proposals p JOIN cases.cases c ON c.id = p.case_id ORDER BY c.reference
    SQL));
    $categories = ddtRead(fn (): array => DB::select(<<<'SQL'
        SELECT c.key, o.code, c.active FROM config.categories c LEFT JOIN directory.offices o ON o.id = c.routing_office_id
        WHERE c.key LIKE 'demo%' ORDER BY c.sort_order
    SQL));
    $made = ddtRead(fn (): array => DB::select("SELECT actor_ref FROM audit.events WHERE action = 'config.category_created' AND data->'changes'->>'key' LIKE 'demo%'"));
    $keys = ddtKeys();
    $actors = ddtRead(fn (): array => DB::select("SELECT DISTINCT e.actor_ref FROM audit.events e JOIN cases.cases c ON c.id = e.case_id WHERE e.actor_kind = 'staff'"));
    $texts = ddtRead(fn (): array => array_merge(
        DB::select('SELECT body AS text FROM cases.internal_notes'),
        DB::select("SELECT body AS text FROM messaging.messages WHERE author_kind = 'staff'"),
        DB::select('SELECT title AS text FROM cases.tasks'),
    ));

    expect(array_map(fn (object $p): string => "{$p->n} {$p->decision}", $proposals))->toBe(['06 returned', '09 ', '10 approved'])
        ->and(ddtRead(fn () => DB::scalar("SELECT count(*) FROM cases.hold_requests WHERE decision = 'approved'")))->toBe(1)
        ->and(ddtRead(fn () => DB::scalar("SELECT count(*) FROM cases.tasks WHERE status = 'open'")))->toBe(1)
        ->and(ddtRead(fn () => DB::scalar('SELECT count(*) FROM cases.internal_notes')))->toBe(4)
        ->and(array_map(fn (object $c): string => "{$c->key} ".($c->code ?? '-'), $categories))->toBe(array_map(
            fn (string $key, array $category): string => "{$key} ".($category[1] ?? '-'),
            array_keys(FillDemoData::CATEGORIES),
            FillDemoData::CATEGORIES,
        ))
        ->and(array_unique(array_column($categories, 'active')))->toBe([true])
        ->and(array_map(fn (object $row): string => $keys[$row->actor_ref] ?? 'someone else', $made))->toBe(array_fill(0, 8, 'content-owner'))
        ->and(array_diff(array_column($actors, 'actor_ref'), array_keys($keys)))->toBe([])
        ->and(array_filter(array_column($texts, 'text'), fn (?string $text): bool => ! str_starts_with((string) $text, '(TEST)')))->toBe([]);
});

it('changes nothing when run again', function (): void {
    ddtRun(['--more' => 11]);
    ddtRun();
    $states = ddtStates();
    $events = ddtRead(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE actor_kind = 'staff'"));

    $this->artisan('gms:demo-data', ['--yes' => true])
        ->expectsOutputToContain('nothing to do')
        ->expectsOutputToContain('kept')
        ->doesntExpectOutputToContain('made')
        ->assertExitCode(0)
        ->run();

    expect(ddtStates())->toBe($states)
        ->and(ddtRead(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE actor_kind = 'staff'")))->toBe($events);
});

it('asks before it changes anything, unless told to go ahead', function (): void {
    $this->artisan('gms:demo-data', ['--more' => 2])
        ->expectsConfirmation('Add the demo data on this staging installation?', 'no')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertExitCode(1)
        ->run();

    expect(ddtStates())->toBe([])
        ->and(ddtRead(fn () => DB::scalar("SELECT count(*) FROM config.categories WHERE key LIKE 'demo%'")))->toBe(0);
});

it('refuses on a production installation', function (): void {
    $demo = app(FillDemoData::class);
    $this->app['env'] = 'production';

    $this->artisan('gms:demo-data', ['--more' => 2, '--yes' => true])->expectsOutputToContain('staging installation only')->assertExitCode(1)->run();

    expect(fn () => $demo->handle())->toThrow(DemoDataRefused::class, 'staging installation only')
        ->and(ddtStates())->toBe([])
        ->and(ddtRead(fn () => DB::scalar("SELECT count(*) FROM config.categories WHERE key LIKE 'demo%'")))->toBe(0);
});

it('refuses until the demo staff are made', function (): void {
    ddtRead(fn (): int => test()->artisan('gms:demo-staff', ['--remove' => true, '--yes' => true])->assertExitCode(0)->run());

    $this->artisan('gms:demo-data', ['--yes' => true])
        ->expectsOutputToContain('run gms:demo-staff first')
        ->assertExitCode(1)
        ->run();

    expect(ddtRead(fn () => DB::scalar("SELECT count(*) FROM config.categories WHERE key LIKE 'demo%'")))->toBe(0);
});
