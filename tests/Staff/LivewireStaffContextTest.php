<?php

use App\Filament\Pages\UnsealPage;
use App\Http\Middleware\HoldStaffContextForLivewire;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Database\HeldStaffContext;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

use function Livewire\on;

/*
| A Livewire update on the staff site runs whole inside the staff member's
| RLS context (issue #1151; architecture.md §4.2; threat model §25).
| Livewire runs the panel's persistent middleware, SetStaffContext among
| them, before it calls the component. When SetStaffContext wrapped the
| rest in its own transaction, that transaction had ended before the
| component ran, so app.staff_id was gone and a staff member's own write
| (saving a two-factor secret) broke the staff_users row policy: a 500 on
| staging after "Set up two-factor". These tests run inside the test's own
| outer transaction, where a local setting outlives a savepoint, so they
| check the transaction level the component runs at as well as the
| setting itself.
*/

/** A signed-up staff person with one region role. */
function lscStaff(): StaffUser
{
    $user = new StaffUser(['name' => 'Staff context.lsc', 'email' => 'context.lsc@gms.invalid']);
    $user->password_hash = 'synthetic-password-lsc';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$user->id, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

/** The app.staff_id this connection holds now ('' when none). */
function lscStaffId(): string
{
    return (string) DB::selectOne("SELECT coalesce(current_setting('app.staff_id', true), '') AS id")->id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lsc');
    $this->approver = $this->staff('Approver Lsc');
    $this->person = lscStaff();
    StaffSession::start(session()->driver());
});

it('calls the component inside the staff member transaction', function () {
    $this->actingAs($this->person);

    $page = $this->get(UnsealPage::getUrl(panel: 'staff'))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $found);
    $snapshots = array_map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES | ENT_HTML5), $found[1]);
    $snapshot = collect($snapshots)->first(fn (string $json): bool => (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['memo']['name'] ?? null) === UnsealPage::class);
    expect($snapshot)->toBeString();

    $before = DB::transactionLevel();
    $seen = [];
    $off = on('call', function () use (&$seen): void {
        $seen[] = [DB::transactionLevel(), lscStaffId()];
    });

    try {
        $this->withHeaders(['X-Livewire' => 'true'])->postJson(route('default-livewire.update'), [
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => new stdClass, 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
        ])->assertOk();
    } finally {
        $off();
    }

    // Before #1151 the component ran at the test's own level: the staff transaction had already ended.
    expect($seen)->toBe([[$before + 1, (string) $this->person->id]])
        ->and(DB::transactionLevel())->toBe($before);
});

it('lets the staff member save their own two-factor secret from a Livewire update', function () {
    $held = app(HeldStaffContext::class);
    $id = (string) $this->person->id;
    $fresh = (new Google2FA)->generateSecretKey();
    // The model's own save, as Filament calls it: the secret is sealed (P2) on the way in.
    $save = fn () => StaffUser::query()->findOrFail($id)->saveAppAuthenticationSecret($fresh);

    // The staging 500: the same write with no app.staff_id is refused by the row policy.
    expect($this->isDenied(fn () => $this->asRole('gms_staff', null, $save)))->toBeTrue();

    // What Filament's set-up action does after the code is checked, where Livewire now runs it.
    $response = $held->around(function () use ($held, $id, $save): Response {
        $held->begin($id);
        DB::statement('SET LOCAL ROLE gms_staff');
        $save();
        DB::statement('RESET ROLE');

        return response('', 200);
    });

    expect($response->getStatusCode())->toBe(200)
        ->and(DB::scalar('SELECT app_authentication_secret_enc FROM access.staff_users WHERE id = ?', [$id]))->toStartWith('p2v1.')
        ->and(StaffUser::query()->findOrFail($id)->app_authentication_secret_enc)->toBe($fresh);
});

it('keeps the setting after a good update and drops it after a failed one', function () {
    $held = app(HeldStaffContext::class);
    $id = (string) $this->person->id;
    $start = lscStaffId();
    $before = DB::transactionLevel();

    $held->around(function () use ($held, $id): Response {
        $held->begin($id);

        return response('', 500);
    });
    expect(lscStaffId())->toBe($start)
        ->and(DB::transactionLevel())->toBe($before);

    $held->around(function () use ($held, $id): Response {
        $held->begin($id);
        // A second SetStaffContext for the same person (both panels' middleware) is harmless.
        $held->begin($id);

        return response('', 200);
    });
    expect(lscStaffId())->toBe($id)
        ->and(DB::transactionLevel())->toBe($before);
});

it('rolls back when the update throws, and refuses a second staff member', function () {
    $held = app(HeldStaffContext::class);
    $before = DB::transactionLevel();

    expect(fn () => $held->around(function () use ($held): Response {
        $held->begin((string) $this->person->id);
        $held->begin((string) $this->granter);

        return response('', 200);
    }))->toThrow(LogicException::class);

    expect(DB::transactionLevel())->toBe($before);
});

it('holds nothing outside a Livewire update', function () {
    $held = app(HeldStaffContext::class);

    expect($held->begin((string) $this->person->id))->toBeFalse()
        ->and(app('router')->getMiddlewareGroups()['web'])->toContain(HoldStaffContextForLivewire::class);
});
