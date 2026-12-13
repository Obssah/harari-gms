<?php

use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

/*
| A GET on the citizen site changes nothing it stores (ASVS V3.5; issue
| #763; Q214). Every GET route the site registers is called, with a filed
| case and its proof so the case routes answer for real, and a digest of
| every row of every GMS table, read as the owner, is the same after as
| before. The routes are read from the site as it boots, so a route added
| later is covered too. Synthetic data only.
*/

/**
 * A digest of each GMS table's rows, read as the owner, then back to gms_citizen.
 *
 * @return array<string, string>
 */
function gncDigest(): array
{
    DB::statement('RESET ROLE');
    $digests = [];
    $tables = DB::select(
        'SELECT schemaname, tablename FROM pg_tables WHERE schemaname = ANY(?::text[]) ORDER BY 1, 2',
        ['{'.implode(',', DatabaseTestCase::GMS_SCHEMAS).'}'],
    );
    foreach ($tables as $table) {
        $name = DB::getQueryGrammar()->wrapTable("{$table->schemaname}.{$table->tablename}");
        $digests["{$table->schemaname}.{$table->tablename}"] = (string) DB::scalar(
            "SELECT count(*) || ':' || coalesce(encode(sha256(convert_to(string_agg(t::text, '|' ORDER BY t::text), 'UTF8')), 'hex'), '-') FROM {$name} AS t",
        );
    }
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $digests;
}

/**
 * Each GET route of the site, with sample values for its parameters.
 *
 * @param  array<string, string>  $values
 * @return list<string>
 */
function gncPaths(array $values): array
{
    $paths = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }
        $paths[] = '/'.ltrim((string) preg_replace_callback(
            '/\{(\w+)\??\}/',
            fn (array $match): string => $values[$match[1]] ?? 'x1',
            $route->uri(),
        ), '/');
    }

    return $paths;
}

beforeEach(function () {
    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a road repair.',
        'description_language' => 'en',
        'pin' => '583016',
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->proof = (string) $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

it('changes no stored row on any GET route of the citizen site', function () {
    $paths = gncPaths([
        'locale' => 'en',
        'code' => 'SYNTHETIC0001',
        'month' => '2026-11',
        'page' => 'privacy',
        'caseId' => $this->case,
        'letterId' => '00000000-0000-7000-8000-000000000000',
    ]);
    expect(count($paths))->toBeGreaterThan(20)
        ->and($paths)->toContain('/api/v1/cases/'.$this->case, '/en', '/api/v1/challenge');

    $before = gncDigest();
    $statuses = [];
    $errors = [];
    foreach ($paths as $path) {
        // Each request in its own savepoint. A statement that fails aborts
        // the test's one transaction, where in production it would end only
        // its own; the savepoint is then rolled back and the path named.
        DB::beginTransaction();
        $statuses[$path] = $this->get($path, ['Authorization' => "Bearer {$this->proof}", 'Accept' => 'application/json'])->getStatusCode();
        try {
            DB::select('SELECT 1');
            DB::commit();
        } catch (QueryException) {
            DB::rollBack();
            $errors[] = $path;
        }
    }
    $after = gncDigest();

    $changed = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
    expect($changed)->toBe([])
        // A month with no release: citizen.open_data_release() raises P0002
        // and the API answers 404. The function only reads.
        ->and($errors)->toBe(['/api/v1/open-data/2026-11'])
        ->and($statuses['/api/v1/open-data/2026-11'])->toBe(404)
        // The case's own routes answered for real, not with 401 or 404.
        ->and($statuses['/api/v1/cases/'.$this->case])->toBe(200)
        ->and($statuses['/api/v1/cases/'.$this->case.'/messages'])->toBe(200);
});

it('sees a change when a request does change a row, so the digest is not blind', function () {
    $before = gncDigest();

    $this->postJson('/api/v1/cases/'.$this->case.'/withdraw', [], ['Authorization' => "Bearer {$this->proof}"])->assertSuccessful();

    expect(array_keys(array_diff_assoc(gncDigest(), $before)))->toContain('cases.cases');
});
