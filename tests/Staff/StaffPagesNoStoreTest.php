<?php

use App\Filament\Pages\UnsealPage;
use App\Http\Middleware\NoStore;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use PragmaRX\Google2FA\Google2FA;

/*
| No staff page is ever kept by a browser or a cache (staff-console-map.md
| §8 item 11, part a; issue #588; threat model §6.4). Every GET route of
| the staff and admin panels, and a Livewire update of the C12 unseal
| page, answers with Cache-Control: no-store, whatever its status.
| Livewire adds no-store of its own to a response that drew a component,
| so the test also checks that the GMS's own NoStore middleware runs on
| every panel route and on every Livewire update. One synthetic person
| holds a case role and the admin roles, so most pages open for them.
*/

/** The person, with $roles across the region. */
function nstStaff(array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff everyone.nst', 'email' => 'everyone.nst@gms.invalid']);
    $user->password_hash = 'synthetic-password-nst';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

/** True when the response may not be kept. */
function nstNoStore(TestResponse $response): bool
{
    return str_contains((string) $response->headers->get('Cache-Control'), 'no-store');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Nst');
    $this->approver = $this->staff('Approver Nst');
    $this->person = nstStaff(['supervisor', 'intake_clerk', 'president_office_viewer', 'administrator', 'dpo']);
    StaffSession::start(session()->driver());
});

it('sends every page of both panels with no-store, whatever its status', function () {
    $this->actingAs($this->person);

    $paths = [];
    $without = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (in_array('GET', $route->methods(), true) && (str_starts_with($name, 'filament.staff.') || str_starts_with($name, 'filament.admin.'))) {
            $paths[] = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '00000000-0000-0000-0000-000000000000', $route->uri()), '/');
            if (! in_array(NoStore::class, app('router')->gatherRouteMiddleware($route), true)) {
                $without[] = $name;
            }
        }
    }
    expect($without)->toBe([]);
    expect($paths)->toContain('/', '/unseal', '/desk', '/admin', '/admin/audit-log');

    $statuses = [];
    $kept = [];
    foreach ($paths as $path) {
        $response = $this->get($path);
        $statuses[$response->getStatusCode()] = true;
        if (! nstNoStore($response)) {
            $kept[] = "{$path} {$response->getStatusCode()} ".$response->headers->get('Cache-Control');
        }
    }

    expect($kept)->toBe([])
        // Pages that open, and the case page answering 404 for a case that does not exist, are among them.
        ->and(array_keys($statuses))->toContain(200, 404);
});

it('sends a Livewire update of the unseal page with no-store too', function () {
    $this->actingAs($this->person);

    $page = $this->get(UnsealPage::getUrl(panel: 'staff'))->assertOk();
    expect(nstNoStore($page))->toBeTrue();

    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $found);
    $snapshots = array_map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES | ENT_HTML5), $found[1]);
    $snapshot = collect($snapshots)->first(fn (string $json): bool => (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['memo']['name'] ?? null) === UnsealPage::class);
    expect($snapshot)->toBeString();

    $update = $this->withHeaders(['X-Livewire' => 'true'])->postJson(route('default-livewire.update'), [
        '_token' => csrf_token(),
        'components' => [['snapshot' => $snapshot, 'updates' => new stdClass, 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
    ]);

    $update->assertOk();
    expect(nstNoStore($update))->toBeTrue()
        // Livewire runs the page's persistent middleware again on each update, NoStore among them.
        ->and(app(PersistentMiddleware::class)->getPersistentMiddleware())->toContain(NoStore::class);
});
