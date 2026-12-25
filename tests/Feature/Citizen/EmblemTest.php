<?php

use App\Support\Assets;
use Filament\Facades\Filament;
use Illuminate\View\ComponentAttributeBag;

/*
| The regional emblem on the sites (ADR-0045): one SVG file served from
| this site, a vector redraw of the picture the client supplied. It is a
| drawing and nothing else: no script, no link, nothing from another
| place. The icons and the favicon are made from it.
*/

function emfSvg(): string
{
    return (string) file_get_contents(public_path('img/emblem.svg'));
}

it('is one small drawing: paths in the emblem\'s six colours, and nothing that runs or loads', function () {
    $svg = emfSvg();

    preg_match_all('/<path fill="(#[0-9A-F]{3,6})" fill-rule="evenodd" d="[mlcz0-9 -]+"\/>/', $svg, $paths);
    $rest = trim((string) preg_replace('/<path [^>]+\/>/', '', $svg));

    expect($paths[1])->toBe(['#6CCEF5', '#4DB950', '#EFE622', '#EA212B', '#FFF', '#151515'])
        ->and($rest)->toBe('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1280 1280"></svg>')
        ->and(strlen($svg))->toBeLessThan(40 * 1024)
        ->and(strlen((string) gzencode($svg, 9)))->toBeLessThan(16 * 1024);
});

it('stands beside the name as a picture that says nothing to a screen reader', function () {
    $html = view('components.citizen.mark', ['attributes' => new ComponentAttributeBag(['class' => 'console-mark'])])->render();

    expect(trim((string) preg_replace('/\{\{--.*?--\}\}/s', '', $html)))
        ->toBe('<img class="mark console-mark" src="'.Assets::url('img/emblem.svg').'" width="40" height="40" alt="">');
});

it('has a favicon and app icons that are pictures of the right size', function (string $file, int $side) {
    $size = getimagesize(public_path($file));

    expect($size)->not->toBeFalse()
        ->and([$size[0], $size[1]])->toBe([$side, $side])
        ->and(filesize(public_path($file)))->toBeGreaterThan(1000)->toBeLessThan(40 * 1024);
})->with([
    ['icons/icon-192.png', 192],
    ['icons/icon-512.png', 512],
    ['icons/icon-maskable-512.png', 512],
    ['icons/apple-touch-icon.png', 180],
]);

it('keeps the emblem for the offline page', function () {
    expect((string) file_get_contents(public_path('sw.js')))->toContain("    '/img/emblem.svg',\n")
        ->and(filesize(public_path('favicon.ico')))->toBeGreaterThan(1000);
});

it('names the emblem as the tab icon on the citizen pages and in both staff consoles (issue #1161)', function () {
    $citizen = (string) $this->get('/en')->assertOk()->getContent();

    expect($citizen)->toContain('<link rel="icon" href="'.asset('favicon.ico').'" sizes="48x48">')
        ->and($citizen)->toContain('<link rel="icon" href="'.Assets::url('img/emblem.svg').'" type="image/svg+xml">');

    $this->bootAsSite('staff');
    $staff = (string) $this->get('/login')->assertOk()->getContent();

    expect($staff)->toContain('<link rel="icon" href="'.asset('favicon.ico').'" />')
        ->and(Filament::getPanel('admin')->getFavicon())->toBe(asset('favicon.ico'));
});
