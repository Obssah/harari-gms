<?php

use App\Support\Site;

it('knows which sites serve web pages', function (Site $site, bool $web) {
    expect($site->servesWeb())->toBe($web)
        ->and($site->routeFile() !== null)->toBe($web);
})->with([
    [Site::Citizen, true],
    [Site::Staff, true],
    [Site::Worker, false],
    [Site::Sender, false],
    [Site::Scheduler, false],
]);

it('reads the site from configuration', function () {
    config(['gms.site' => 'sender']);

    expect(Site::current())->toBe(Site::Sender);
});

it('allows no site only through currentOrNull', function (?string $value) {
    config(['gms.site' => $value]);

    expect(Site::currentOrNull())->toBeNull()
        ->and(fn () => Site::current())->toThrow(RuntimeException::class);
})->with([null, '']);

it('rejects an unknown site even through currentOrNull', function () {
    config(['gms.site' => 'admin']);

    expect(fn () => Site::currentOrNull())->toThrow(RuntimeException::class);
});
