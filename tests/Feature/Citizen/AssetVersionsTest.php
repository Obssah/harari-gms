<?php

use App\Support\Assets;

/*
| The site's own stylesheets and scripts carry a version from their content
| in the address (issue #1094), so a deploy that changes one is seen at
| once, whatever a browser or a cache in front of the host kept.
*/

it('puts the first 12 characters of the file\'s SHA-256 hash in the address', function (string $path) {
    $hash = substr((string) hash_file('sha256', public_path($path)), 0, 12);

    expect($hash)->toMatch('/^[0-9a-f]{12}$/')
        ->and(Assets::url($path))->toBe(asset($path).'?v='.$hash);
})->with(['css/citizen.css', 'js/citizen.js', 'js/proof-of-work.js', 'css/console.css', 'img/emblem.svg', 'img/harar/wall-1440.webp']);

it('gives a file that is not there its plain address', function () {
    expect(Assets::url('css/none.css'))->toBe(asset('css/none.css'));
});

it('links the versioned stylesheet and script on a citizen page, and no stylesheet or script without a version', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<link rel="stylesheet" href="'.Assets::url('css/citizen.css').'">')
        ->and($html)->toContain('<script src="'.Assets::url('js/citizen.js').'" nonce="')
        ->and($html)->not->toMatch('#\s(?:href|src)="[^"?]+\.(?:css|js)"#');
});
