<?php

use App\Support\Guide\CitizenGuide;
use Illuminate\Support\Facades\Route;

/*
| The citizen guide's content (issue #1249): every text is a key of all four
| language files, written in English and Amharic and left for a human
| translator in Afaan Oromoo and Harari (i18n.md §2); every button a step
| names is a key the site already shows; every picture exists in each
| language it is taken in, and no picture is shipped that no step names.
*/

/** One language file. @return array<string, string> */
function cgcLang(string $locale): array
{
    /** @var array<string, string> $texts */
    $texts = json_decode((string) file_get_contents(dirname(__DIR__, 3)."/lang/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);

    return $texts;
}

/** Every line of the guide: its steps and its notes. @return list<array{text: string, values: array<string, string>, shot: ?string}> */
function cgcLines(): array
{
    $lines = [];
    foreach (CitizenGuide::sections() as $section) {
        foreach ([...$section['steps'], ...$section['notes']] as $line) {
            $lines[] = $line;
        }
    }

    return $lines;
}

it('writes every text of the guide in English and Amharic, and leaves Afaan Oromoo and Harari to a translator', function () {
    $en = cgcLang('en');
    $am = cgcLang('am');
    $keys = CitizenGuide::keys();
    expect($keys)->toBe(array_values(array_unique($keys)));

    foreach ($keys as $key) {
        expect($key)->toMatch('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/')
            ->and(trim($en[$key] ?? ''))->not->toBe('', "{$key} has no English")
            ->and(trim($am[$key] ?? ''))->not->toBe('', "{$key} has no Amharic");
        foreach (['om', 'har'] as $locale) {
            expect(cgcLang($locale))->toHaveKey($key);
        }
    }
});

it('names every button by a text the site already shows, and uses each name it is given', function () {
    $en = cgcLang('en');
    $am = cgcLang('am');

    foreach (cgcLines() as $line) {
        foreach (['en' => $en, 'am' => $am] as $locale => $texts) {
            preg_match_all('/:([a-z_]+)/', $texts[$line['text']], $used);
            $names = array_keys($line['values']);
            sort($names);
            $found = array_values(array_unique($used[1]));
            sort($found);
            expect($found)->toBe($names, "{$line['text']} ({$locale})")
                ->and(substr_count($texts[$line['text']], '**') % 2)->toBe(0, $line['text']);
        }
        foreach ($line['values'] as $key) {
            expect(trim($en[$key] ?? ''))->not->toBe('', "{$key} is not a text of the site")
                ->and(trim($am[$key] ?? ''))->not->toBe('', "{$key} has no Amharic");
        }
    }
});

it('leads only to pages of the citizen site', function () {
    foreach (CitizenGuide::sections() as $section) {
        foreach ($section['go'] as $go) {
            expect(Route::has($go['route']))->toBeTrue($go['route'])
                ->and(str_starts_with($go['route'], 'citizen.'))->toBeTrue($go['route'])
                ->and(cgcLang('en'))->toHaveKey($go['label']);
        }
    }
});

it('ships every picture in each language it is taken in, with alt text, and no picture no step names', function () {
    $named = CitizenGuide::shots();
    expect($named)->not->toBe([])->and($named)->toBe(array_values(array_unique($named)));

    foreach (CitizenGuide::PICTURE_LOCALES as $locale) {
        $dir = dirname(__DIR__, 3).'/public/'.CitizenGuide::SHOTS.'/'.$locale;
        foreach ($named as $shot) {
            expect($shot)->toMatch('/^[a-z][a-z0-9_]*$/')
                ->and(is_file("{$dir}/{$shot}.webp"))->toBeTrue("{$locale}/{$shot}.webp is missing")
                ->and(trim(cgcLang('en')['guide.shot.'.$shot] ?? ''))->not->toBe('', "{$shot} has no alt text");
        }
        $shipped = array_map(fn (string $file): string => basename($file, '.webp'), glob($dir.'/*.webp') ?: []);
        sort($shipped);
        $sorted = $named;
        sort($sorted);
        expect($shipped)->toBe($sorted, $locale);
    }
    $folders = array_map(basename(...), glob(dirname(__DIR__, 3).'/public/'.CitizenGuide::SHOTS.'/*', GLOB_ONLYDIR) ?: []);
    sort($folders);
    $locales = CitizenGuide::PICTURE_LOCALES;
    sort($locales);
    expect($folders)->toBe($locales);
});

it('shows each language the pictures of its own language, or of the first language it falls back to', function () {
    expect(CitizenGuide::pictureLocale('en'))->toBe('en')
        ->and(CitizenGuide::pictureLocale('am'))->toBe('am')
        ->and(CitizenGuide::pictureLocale('har'))->toBe('har')
        ->and(CitizenGuide::pictureLocale('om'))->toBe('en')
        ->and(CitizenGuide::shot('home', 'om')['url'])->toEndWith('/img/guide/citizen/en/home.webp');
});
