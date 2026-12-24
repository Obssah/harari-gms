<?php

use Illuminate\Support\Facades\DB;

/*
| The header's menu on the pages it leads to (issue #1129): the task the
| visitor is on is marked once in the bar and once in the menu, and
| nowhere else. Each page is opened as the citizen database role.
*/

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

it('marks the task the visitor is on, in the bar and in the menu', function (string $path, string $task) {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect(substr_count($html, '<a href="'.url('/en/'.$task).'" aria-current="page">'))->toBe(2)
        ->and(substr_count($html, ' aria-current="page"'))->toBe(2);
})->with([
    'tracking' => ['/en/track', 'track'],
    'the rights pages' => ['/en/rights', 'rights'],
    'one rights page' => ['/en/pages/rights', 'rights'],
    'filing' => ['/en/file', 'file'],
    'the first filing step' => ['/en/file/online', 'file'],
]);

it('marks no task on a page that is none of the three', function () {
    expect((string) $this->get('/en/sign-in')->assertOk()->getContent())->not->toContain(' aria-current="page"');
});
