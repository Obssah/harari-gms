<?php

/*
 * Ported from obssa/harari-ita-portal@9b1af658d063ceaf1f88be4afb55c678c845eb97:tests/Unit/LocalesTest.php.
 * Changes: GMS config keys and switcher order; the admin-setting default
 * cases become config cases; hidden-language cases added; the
 * TranslationCatalog cases wait for part 3 (port-list.md part 2).
 */

use App\Support\Locale\Locales;

it('picks the best supported language from Accept-Language', function (?string $header, ?string $expected) {
    expect(Locales::fromAcceptLanguage($header))->toBe($expected);
})->with([
    'english browser' => ['en-US,en;q=0.9', 'en'],
    'amharic regional tag' => ['am-ET,am;q=0.9,en;q=0.8', 'am'],
    'oromo first' => ['om-ET,om;q=0.9,en;q=0.8', 'om'],
    'unsupported first, amharic later' => ['fr-FR,fr;q=0.9,am;q=0.5', 'am'],
    'quality beats order' => ['en;q=0.4,om;q=0.8', 'om'],
    'equal quality keeps browser order' => ['om,en', 'om'],
    'harari' => ['har', 'har'],
    'q=0 means never' => ['en;q=0,am;q=0.1', 'am'],
    'underscore variant' => ['am_ET', 'am'],
    'croatian is not harari' => ['hr', null],
    'nothing supported' => ['fr,de', null],
    'wildcard only' => ['*', null],
    'empty header' => ['', null],
    'no header' => [null, null],
]);

it('never picks a hidden language from the browser when asked not to', function () {
    config(['gms.hidden_locales' => ['har']]);

    expect(Locales::fromAcceptLanguage('har,om;q=0.5', shownOnly: true))->toBe('om')
        ->and(Locales::fromAcceptLanguage('har', shownOnly: true))->toBeNull()
        ->and(Locales::fromAcceptLanguage('har,om;q=0.5'))->toBe('har');
});

it('follows the fallback chain of i18n.md section 2', function () {
    expect(Locales::fallbackChain('har'))->toBe(['har', 'am', 'en'])
        ->and(Locales::fallbackChain('om'))->toBe(['om', 'en'])
        ->and(Locales::fallbackChain('am'))->toBe(['am', 'en'])
        ->and(Locales::fallbackChain('en'))->toBe(['en']);
});

it('lists the languages in switcher order, regional languages first', function () {
    expect(Locales::all())->toBe(['har', 'om', 'am', 'en']);
});

it('defaults to Amharic, and to the first language when the setting is unusable', function () {
    expect(Locales::default())->toBe('am');

    config(['gms.default_locale' => 'om']);
    expect(Locales::default())->toBe('om');

    config(['gms.default_locale' => 'fr']);
    expect(Locales::default())->toBe('har');
});

it('hides Harari by default, and never hides English or the default language', function () {
    expect(Locales::hidden())->toBe(['har'])
        ->and(Locales::shown())->toBe(['om', 'am', 'en'])
        ->and(Locales::isHidden('har'))->toBeTrue();

    config(['gms.hidden_locales' => ['en', 'am', 'om', 'xx']]);
    expect(Locales::hidden())->toBe(['om'])
        ->and(Locales::shown())->toBe(['har', 'am', 'en']);

    config(['gms.hidden_locales' => []]);
    expect(Locales::shown())->toBe(['har', 'om', 'am', 'en']);
});

it('names each language in its own script', function () {
    expect(Locales::nativeName('am'))->toBe('አማርኛ')
        ->and(Locales::nativeName('om'))->toBe('Afaan Oromoo')
        ->and(Locales::nativeName('har'))->toBe('ሐረሪ')
        ->and(Locales::nativeName('xx'))->toBe('xx');
});
