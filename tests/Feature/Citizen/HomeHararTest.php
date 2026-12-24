<?php

use App\Support\Photos;

/*
| The home page with Harar on it (ADR-0045; issue #1131): the wall of
| Harar Jugol behind the hero, a band about the city with three more
| photographs and UNESCO's figures, and a page that credits every
| photograph. The pictures are files of this site, light, without
| metadata, and each has its author, licence and source in one list
| (App\Support\Photos) that the pages and the design notes share.
*/

/** The files a photograph is served as: name-width.type, for each width and both formats. @return list<string> */
function hhrFiles(): array
{
    $files = [];
    foreach (Photos::ALL as $name => $photo) {
        foreach ($photo['widths'] as $width) {
            $files[] = $name.'-'.$width.'.jpg';
            $files[] = $name.'-'.$width.'.webp';
        }
    }
    sort($files);

    return $files;
}

it('lays the wall of Harar Jugol behind the hero: fetched first, described by its credit line, with a JPEG for browsers without WebP', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<section class="hero hero-photo">')
        ->and($html)->toMatch('#<picture class="photo hero-backdrop">\s*<source type="image/webp" srcset="'.preg_quote(Photos::srcset('wall', 'webp'), '#').'" sizes="[^"]+">\s*<img src="'.preg_quote(Photos::url('wall', 1440, 'jpg'), '#').'" srcset="'.preg_quote(Photos::srcset('wall', 'jpg'), '#').'" sizes="[^"]+" width="1440" height="826" alt="" decoding="async" fetchpriority="high">\s*</picture>#')
        ->and(substr_count($html, 'fetchpriority="high"'))->toBe(1)
        ->and(substr_count($html, 'loading="lazy"'))->toBe(3)
        ->and(Photos::srcset('wall', 'webp'))->toBe(Photos::url('wall', 800, 'webp').' 800w, '.Photos::url('wall', 1440, 'webp').' 1440w');
});

it('opens with the headline, the office that runs the portal and the way in for someone with an account', function (string $locale) {
    $html = (string) $this->get("/{$locale}")->assertOk()->getContent();

    expect($html)->toContain('<h1>'.e(__('home.headline', [], $locale)).' <span class="hero-mark">'.e(__('home.headline_mark', [], $locale)).'</span></h1>')
        ->and($html)->toContain('<p class="eyebrow">'.e(__('brand.office', [], $locale)).' · '.e(__('home.eyebrow', [], $locale)).'</p>')
        ->and($html)->toContain('<p class="hero-account">'.e(__('home.account', [], $locale)).' <a href="'.url("/{$locale}/sign-in").'">'.e(__('site.sign_in', [], $locale)).'</a></p>')
        ->and($html)->toContain('<title>'.e(__('home.title', [], $locale)).' · '.e(__('brand.system', [], $locale)).'</title>');
})->with(['en', 'am']);

it('names the author and the licence of the hero photograph on the hero, with the way to the credits', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    expect(Photos::credit('wall'))->toBe('Sailko, CC BY 3.0')
        ->and($html)->toContain('<p class="hero-credit">'.e(__('home.hero_credit', ['credit' => 'Sailko, CC BY 3.0'], 'am')).' · <a href="'.url('/am/photo-credits').'">'.e(__('credits.title', [], 'am')).'</a></p>');
});

it('shows Harar in three photographs, each described in the page\'s language and loaded when it is reached', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    foreach (['gate' => 'gate', 'house' => 'house', 'wall-road' => 'wall'] as $name => $class) {
        $photo = Photos::ALL[$name];

        expect($html)->toMatch('#<picture class="photo harar-photo harar-photo-'.$class.'">\s*<source type="image/webp" srcset="'.preg_quote(Photos::srcset($name, 'webp'), '#').'" sizes="[^"]+">\s*<img src="'.preg_quote(Photos::url($name, $photo['width'], 'jpg'), '#').'" [^>]*width="'.$photo['width'].'" height="'.$photo['height'].'" alt="'.preg_quote(e(__(Photos::key($name), [], 'am')), '#').'" decoding="async" loading="lazy">#');
    }
    expect($html)->toContain(e(__('harar.credit', ['credit' => Photos::credit('gate', 'house', 'wall-road')], 'am')).' <a href="'.url('/am/photo-credits').'">');
});

it('gives UNESCO\'s four figures for Harar Jugol and says where they come from', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<section class="harar" aria-labelledby="harar-title">')
        ->and($html)->toContain('<h2 id="harar-title">'.e(__('harar.title', [], 'en')).'</h2>')
        ->and($html)->toContain(e(__('harar.text', [], 'en')))
        ->and($html)->toContain(e(__('harar.source', [], 'en')));
    foreach (['gates' => '5', 'mosques' => '82', 'shrines' => '102', 'listed' => '2006'] as $figure => $number) {
        expect($html)->toContain('<li data-figure="'.$figure.'"><b>'.$number.'</b> <span>'.e(__('harar.'.$figure, [], 'en')).'</span></li>');
    }
});

it('names what the portal stands for after what the emblem shows', function () {
    $html = (string) $this->get('/en')->assertOk()->getContent();

    expect($html)->toContain('<b>'.e(__('harar.values', [], 'en')).'</b> <span>'.e(__('harar.values_text', [], 'en')).'</span>');
    foreach (['peace', 'fairness', 'open'] as $value) {
        expect($html)->toMatch('#<li><span class="tile"><svg class="icon"[^>]*>.*?</svg>\s*</span> <b>'.preg_quote(e(__('harar.'.$value, [], 'en')), '#').'</b></li>#s');
    }
});

it('credits every photograph on its own page: what it shows, who took it, the licence, the original and the changes', function (string $locale) {
    $html = (string) $this->get("/{$locale}/photo-credits")->assertOk()->getContent();

    expect($html)->toContain('<title>'.e(__('credits.title', [], $locale)).' · ')
        ->and($html)->toContain('<h1>'.e(__('credits.title', [], $locale)).'</h1>');
    foreach (Photos::ALL as $name => $photo) {
        expect($html)->toContain('<li data-photo="'.$name.'">')
            ->and($html)->toContain('<h2>'.e(__(Photos::key($name), [], $locale)).'</h2>')
            ->and($html)->toContain('<p>'.e(__('credits.by', ['author' => $photo['author']], $locale)).'</p>')
            ->and($html)->toContain('<a href="'.e($photo['licence_url']).'" rel="external noopener noreferrer">'.e($photo['licence']).'</a>')
            ->and($html)->toContain('<a href="'.e($photo['source']).'" rel="external noopener noreferrer">'.e(__('credits.source', [], $locale)).'</a>');
    }
    expect(substr_count($html, e(__('credits.changes', [], $locale))))->toBe(count(Photos::ALL))
        ->and($html)->toContain(e(__('credits.outside', [], $locale)));
})->with(['en', 'am']);

it('leaves this site from the credits page only for the licences and the originals, and sends no referrer', function () {
    $html = (string) $this->get('/en/photo-credits')->assertOk()->getContent();
    $allowed = array_merge(array_column(Photos::ALL, 'licence_url'), array_column(Photos::ALL, 'source'));

    preg_match_all('/<a\b[^>]*\shref="(https?:[^"]*)"([^>]*)>/', $html, $links, PREG_SET_ORDER);
    $outside = array_values(array_filter($links, fn (array $link): bool => ! str_starts_with($link[1], url('/').'/')));

    expect($outside)->toHaveCount(2 * count(Photos::ALL));
    foreach ($outside as $link) {
        expect(in_array(html_entity_decode($link[1]), $allowed, true))->toBeTrue($link[1])
            ->and($link[2])->toContain('rel="external noopener noreferrer"');
    }
    preg_match_all('/\s(?:src|action)="([^"]*)"/', $html, $loaded);
    foreach ($loaded[1] as $address) {
        expect(str_starts_with($address, url('/').'/'))->toBeTrue($address);
    }
});

it('links the photo credits from the footer', function (string $path) {
    expect((string) $this->get($path)->assertOk()->getContent())
        ->toContain('<li><a href="'.url('/am/photo-credits').'">'.e(__('credits.title', [], 'am')).'</a></li>');
})->with(['/am', '/am/photo-credits']);

it('serves every photograph in both formats at the size the page states, and nothing else from their folder', function () {
    $files = array_map(fn (string $file): string => basename($file), glob(public_path('img/harar/*')) ?: []);
    sort($files);

    expect($files)->toBe(hhrFiles());
    foreach (Photos::ALL as $name => $photo) {
        $size = getimagesize(public_path('img/harar/'.$name.'-'.$photo['width'].'.jpg'));

        expect($size === false ? [] : [$size[0], $size[1]])->toBe([$photo['width'], $photo['height']])
            ->and(max($photo['widths']))->toBe($photo['width']);
    }
});

it('keeps every photograph under 150 KB and free of metadata', function () {
    foreach (hhrFiles() as $file) {
        $bytes = (string) file_get_contents(public_path('img/harar/'.$file));

        expect(strlen($bytes))->toBeGreaterThan(10 * 1024, $file)
            ->and(strlen($bytes))->toBeLessThanOrEqual(150 * 1024, $file);
        foreach (['Exif', 'EXIF', 'XMP ', 'ICC_PROFILE', 'ICCP', 'Photoshop', 'http:', 'https:'] as $mark) {
            expect(str_contains($bytes, $mark))->toBeFalse($file.' holds '.$mark);
        }
    }
});

it('lists every photograph in the design notes with its author, licence and source', function () {
    $notes = (string) file_get_contents(base_path('docs/13-ux-design/photo-credits.md'));

    foreach (Photos::ALL as $name => $photo) {
        expect($notes)->toContain('`'.$name.'`')
            ->and($notes)->toContain($photo['source'])
            ->and($notes)->toContain($photo['author'])
            ->and($notes)->toContain($photo['licence']);
    }
});

it('shows the hero without its photograph on paper, with forced colours and when more contrast is asked for', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect($css)->toContain('@media (forced-colors: active) { .hero-backdrop { display: none; } }')
        ->and($css)->toMatch('/@media \(prefers-contrast: more\) \{\s*\.hero-backdrop \{ display: none; \}/')
        ->and($css)->toMatch('/@media print \{\s*\.hero-backdrop, [^{]*\{ display: none; \}/')
        ->and($css)->toMatch('/@media \(prefers-reduced-motion: no-preference\) and \(min-width: 56rem\) \{\s*\.hero-backdrop img \{ animation:/');
});
