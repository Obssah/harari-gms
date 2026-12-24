<?php

use App\Support\Photos;
use Illuminate\Support\Facades\DB;

/*
| The account pages beside a gate of Harar (issue #1137; ADR-0045): the
| sign-in, create-account and forgotten-password cards carry a panel with
| the photograph, the emblem, the office's name and three promises. It
| comes after the form in the page, so the form is read first. As the
| citizen database role, because the pages ask whether SMS and email are
| open.
*/

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** The side panel of the page at $path, which must come after the card's last form. */
function apgSide(string $path): string
{
    $page = (string) test()->get($path)->assertOk()->getContent();
    $main = substr($page, (int) strpos($page, '<main'), (int) strpos($page, '</main>') - (int) strpos($page, '<main'));
    $start = strpos($main, '<div class="auth-side" data-account="side">');

    expect($main)->toContain('<div class="wrap narrow auth-card has-side">')
        ->and($start)->not->toBeFalse()
        ->and($start)->toBeGreaterThan((int) strrpos($main, '</form>'))
        ->and($main)->not->toContain('class="card-art')
        ->and($main)->not->toMatch('/\sstyle="/');

    return substr($main, (int) $start);
}

it('stands the gate beside the card, after the form, with the office and the promises in the page\'s language', function (string $path, string $locale) {
    $side = apgSide("/{$locale}{$path}");
    $photo = Photos::ALL['gate-tall'];

    expect($side)->toMatch('#<picture class="photo auth-photo">\s*<source type="image/webp" srcset="'.preg_quote(Photos::srcset('gate-tall', 'webp'), '#').'" sizes="[^"]+">\s*<img src="'.preg_quote(Photos::url('gate-tall', 720, 'jpg'), '#').'" [^>]*width="720" height="877" alt="'.preg_quote(e(__('photo.gate_tall', [], $locale)), '#').'" decoding="async" fetchpriority="high">#')
        ->and($side)->toContain('<span class="auth-side-region">'.e(__('brand.region', [], $locale)).'</span> <b>'.e(__('brand.office', [], $locale)).'</b>')
        ->and($side)->toContain('<p class="auth-side-line">'.e(__('home.headline', [], $locale)).' <span class="hero-mark">'.e(__('home.headline_mark', [], $locale)).'</span></p>')
        ->and($side)->toContain('<p class="auth-side-credit">'.e(__('credits.by', ['author' => $photo['author']], $locale)).', '.$photo['licence'].' · <a href="'.url("/{$locale}/photo-credits").'">'.e(__('credits.title', [], $locale)).'</a></p>')
        ->and(substr_count($side, '<img '))->toBe(2);
    foreach (['home.trust.ethiopia', 'home.trust.no_trackers', 'home.promise.on_time'] as $promise) {
        expect($side)->toMatch('#<li><svg class="icon"[^>]*>.*?</svg>\s*<span>'.preg_quote(e(__($promise, [], $locale)), '#').'</span></li>#s');
    }
})->with([
    'sign in' => ['/sign-in', 'en'],
    'sign in, Amharic' => ['/sign-in', 'am'],
    'create account' => ['/account/create', 'am'],
    'forgotten password' => ['/forgot-password', 'en'],
]);

it('loads the panel\'s pictures from this site only', function () {
    preg_match_all('/\ssrc(?:set)?="([^"]*)"/', apgSide('/en/sign-in'), $loaded);

    expect($loaded[1])->not->toBeEmpty();
    foreach ($loaded[1] as $addresses) {
        foreach (explode(', ', $addresses) as $address) {
            expect(str_starts_with($address, url('/').'/'))->toBeTrue($address);
        }
    }
});
