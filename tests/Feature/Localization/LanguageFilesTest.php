<?php

/*
| The language files (i18n.md §8): every key in lang/en.json is in all four
| files. A Harari or Afaan Oromoo value stays empty until a human translator
| supplies it; an empty value falls back (har → am → en; om → en).
*/

function langFile(string $locale): array
{
    return json_decode((string) file_get_contents(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
}

it('has every English key in all four language files, and no other', function (string $locale) {
    expect(array_keys(langFile($locale)))->toEqualCanonicalizing(array_keys(langFile('en')));
})->with(['har', 'om', 'am']);

it('has an English and an Amharic text for every key', function () {
    foreach (['en', 'am'] as $locale) {
        expect(array_filter(langFile($locale), fn (string $text): bool => $text === ''))->toBe([]);
    }
});

it('keeps the placeholders of the English text in every translation', function (string $locale) {
    $en = langFile('en');
    expect($en)->not->toBeEmpty();

    foreach (langFile($locale) as $key => $text) {
        if ($text === '') {
            continue;
        }
        preg_match_all('/:[a-z_]+/', $en[$key], $expected);
        preg_match_all('/:[a-z_]+/', $text, $found);
        expect($found[0])->toEqualCanonicalizing($expected[0], "{$locale}: {$key}");
    }
})->with(['har', 'om', 'am']);

it('names every key as the database will hold it: lower-case words joined by dots, no hyphen (config.ui_source_strings)', function () {
    $odd = array_values(array_filter(
        array_map(strval(...), array_keys(langFile('en'))),
        fn (string $key): bool => preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $key) !== 1 || strlen($key) > 160,
    ));

    expect($odd)->toBe([]);
});
