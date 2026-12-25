<?php

use App\Http\Middleware\NoStore;
use App\Http\Middleware\SignedInHeader;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
| The header of a signed-in citizen (issue #1143; ADR-0046): My grievances
| and Sign out on the pages that are never stored; Sign in and Create
| account for everyone on every page that may be kept. As the citizen
| database role. Synthetic people only; every test is rolled back.
*/

const HSI_WORDS = 'four synthetic header words';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** A visitor creates an account on the web, and is signed in. */
function hsiSignUp(): void
{
    test()->post('/en/account/create', ['name' => 'Synthetic Filer', 'phone' => '0911 000 851', 'email' => '', 'password' => HSI_WORDS])
        ->assertRedirect(route('citizen.account'));
}

/** The account links of the bar on a wide screen. */
function hsiBar(string $html): string
{
    preg_match('#<ul class="header-account" data-header="account">.*?</ul>#s', $html, $found);

    return $found[0] ?? '';
}

/** The account links of the menu on a narrow screen. */
function hsiMenu(string $html): string
{
    preg_match('#<(p|div) class="menu-account">.*?</\1>#s', $html, $found);

    return $found[0] ?? '';
}

it('offers a signed-in citizen My grievances and Sign out on a page that is never stored', function (string $path) {
    hsiSignUp();

    $html = (string) $this->get($path)->assertOk()->getContent();
    $bar = hsiBar($html);
    $menu = hsiMenu($html);

    expect($bar)->toContain('<a class="header-create" href="'.e(route('citizen.account')).'" data-header="my-grievances">'.e(__('account.cases.title', [], 'en')).'</a>')
        ->and($bar)->toContain('<form method="post" action="'.e(route('citizen.sign-out')).'" data-header="sign-out">')
        ->and($bar)->toContain('name="_token"')
        ->and($bar)->toContain('<button type="submit">'.e(__('account.sign_out', [], 'en')).'</button>')
        ->and($bar)->not->toContain(e(route('citizen.sign-in')))
        ->and($bar)->not->toContain(e(route('citizen.account.create')))
        ->and($menu)->toStartWith('<div class="menu-account">')
        ->and($menu)->toContain('href="'.e(route('citizen.account')).'">'.e(__('account.cases.title', [], 'en')).'</a>')
        ->and($menu)->toContain('<form method="post" action="'.e(route('citizen.sign-out')).'">')
        ->and($menu)->toContain('name="_token"')
        ->and($menu)->not->toContain(e(route('citizen.account.create')));
})->with([
    'My grievances' => ['/en/account'],
    'Your name and sign-ins' => ['/en/account/details'],
    'the first filing step' => ['/en/file/online'],
    'Track my grievance' => ['/en/track'],
]);

it('writes the two in the page\'s language', function () {
    hsiSignUp();

    $bar = hsiBar((string) $this->get('/am/account')->assertOk()->getContent());

    expect($bar)->toContain(e(__('account.cases.title', [], 'am')))
        ->and($bar)->toContain(e(__('account.sign_out', [], 'am')))
        ->and($bar)->toContain(url('/am/account'));
});

it('shows a signed-in citizen the same header as everyone on a page that may be kept', function (string $path) {
    $before = (string) $this->get($path)->assertOk()->getContent();
    hsiSignUp();
    $after = (string) $this->get($path)->assertOk()->getContent();

    expect(hsiBar($after))->toBe(hsiBar($before))
        ->and(hsiMenu($after))->toBe(hsiMenu($before))
        ->and(hsiBar($after))->toContain(e(route('citizen.sign-in')))
        ->and(hsiBar($after))->toContain(e(route('citizen.account.create')))
        ->and($after)->not->toContain(e(route('citizen.sign-out')))
        ->and($after)->not->toContain('data-header="my-grievances"');
})->with([
    'the home page' => ['/en'],
    'Your rights' => ['/en/rights'],
    'the photo credits' => ['/en/photo-credits'],
]);

it('shows a visitor who is not signed in the two links on a page that is never stored', function () {
    $html = (string) $this->get('/en/sign-in')->assertOk()->getContent();

    expect(hsiBar($html))->toContain('<a href="'.e(route('citizen.sign-in')).'">'.e(__('site.sign_in', [], 'en')).'</a>')
        ->and(hsiBar($html))->toContain('<a class="header-create" href="'.e(route('citizen.account.create')).'">')
        ->and(hsiMenu($html))->toStartWith('<p class="menu-account">')
        ->and($html)->not->toContain(e(route('citizen.sign-out')));
});

it('goes back to the two links once the citizen signs out from the header', function () {
    hsiSignUp();
    expect(hsiBar((string) $this->get('/en/track')->getContent()))->toContain('data-header="sign-out"');

    $this->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'));

    expect(hsiBar((string) $this->get('/en/track')->assertOk()->getContent()))->not->toContain('data-header="sign-out"')
        ->toContain(e(route('citizen.account.create')));
});

it('asks about the account only where pages are never stored', function () {
    $with = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array(SignedInHeader::class, $route->gatherMiddleware(), true));

    expect($with)->not->toBeEmpty();
    foreach ($with as $route) {
        expect(in_array(NoStore::class, $route->gatherMiddleware(), true))->toBeTrue((string) $route->getName());
    }
    foreach (['citizen.home', 'citizen.rights', 'citizen.credits', 'citizen.offline'] as $name) {
        expect(in_array(SignedInHeader::class, Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], true))->toBeFalse($name);
    }
});
