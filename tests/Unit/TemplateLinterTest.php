<?php

use App\Support\Messaging\TemplateLinter;

/*
| The template linter of notifications.md §5.2 (issue #186; Q62), on one
| text at a time. The texts are samples, not approved translations.
*/

const TL_EN = 'Harari GMS: your case :tag has an update. Open the app or :site to see it.';

function tlLint(string $locale, string $text, array $denied = [], string $template = 'citizen.notice.generic', string $site = 'gms.example.gov.et'): array
{
    $linter = new TemplateLinter($denied, ['tag' => 'WWWW', 'site' => $site]);

    return array_map(
        fn (array $p): string => $p['problem']->value.($p['detail'] !== '' ? ' '.$p['detail'] : ''),
        $linter->lint($template, $locale, $text, $template === 'citizen.notice.generic' ? TL_EN : 'Harari Service: you have a new message. Code :tag.'),
    );
}

it('passes the English source and leaves an untranslated text alone', function () {
    expect(tlLint('en', TL_EN))->toBe([])
        ->and(tlLint('om', ''))->toBe([])
        ->and(tlLint('har', "  \n"))->toBe([]);
});

it('allows only the variables of the template (rule 1)', function () {
    expect(tlLint('en', 'Harari Service: code :tag, case :reference.', template: 'citizen.notice.discreet'))
        ->toBe(['unknown_variable :reference', 'placeholders_differ :reference :tag'])
        ->and(tlLint('en', 'Harari GMS: case :tag. See :site, :Tag.'))
        ->toBe(['unknown_variable :Tag', 'placeholders_differ :Tag :site :tag'])
        ->and(tlLint('en', 'Harari Service: code :tag at :site.', template: 'citizen.notice.discreet'))
        ->toBe(['unknown_variable :site', 'placeholders_differ :site :tag'])
        ->and(fn () => tlLint('en', 'x', template: 'citizen.letter'))->toThrow(InvalidArgumentException::class);
});

it('needs the same placeholders as the English source (rule 4)', function () {
    expect(tlLint('om', 'Harari GMS: dhimmi keessan haaraa qaba. :site banaa.'))->toBe(['placeholders_differ :site'])
        ->and(tlLint('om', 'Harari GMS: dhimmi :tag haaraa qaba. :site fi :site banaa.'))->toBe([]);
});

it('keeps an Ethiopic text to one UCS-2 segment with the longest values (rule 2)', function () {
    $base = 'ሐረሪ GMS፦ ጉዳይዎ :tag አዲስ መረጃ አለው። :site ይክፈቱ።';
    $fits = $base.str_repeat('ሀ', 67 - (mb_strlen($base) - 9 + 4 + 18));

    expect(tlLint('am', $fits))->toBe([])
        ->and(tlLint('am', $fits.'ሀ'))->toBe(['too_long 68 > 67'])
        ->and(tlLint('har', $fits.'ሀ'))->toBe(['too_long 68 > 67'])
        // a longer host name counts too
        ->and(tlLint('am', $fits, site: 'gms.example.gov.et1'))->toBe(['too_long 68 > 67'])
        // a character outside the BMP takes two UTF-16 units
        ->and(tlLint('am', mb_substr($fits, 0, -1).'𝐀'))->toBe(['too_long 68 > 67']);
});

it('keeps a Latin text to GSM-7 and 153 septets (rule 2)', function () {
    $fits = TL_EN.str_repeat('a', 153 - (mb_strlen(TL_EN) - 9 + 4 + 18));

    expect(tlLint('en', $fits))->toBe([])
        ->and(tlLint('om', $fits.'a'))->toBe(['too_long 154 > 153'])
        // an extension character takes two septets
        ->and(tlLint('en', mb_substr($fits, 0, -1).'€'))->toBe(['too_long 154 > 153'])
        ->and(tlLint('en', mb_substr($fits, 0, -1).'é'))->toBe([])
        // a typographic apostrophe or an Ethiopic letter turns it UCS-2
        ->and(tlLint('om', 'Harari GMS: dhimmi :tag haaraa qaba. :site ilaal’aa.'))->toBe(['not_gsm U+2019'])
        ->and(tlLint('en', 'Harari GMS: case :tag ሀ ሀ. See :site.'))->toBe(['not_gsm U+1200']);
});

it('refuses a word of the deny-list, case aside (rule 3)', function () {
    $denied = ['decision', 'Synthetic Woreda', 'ውሳኔ', 'x', ' '];

    expect(tlLint('en', 'Harari GMS: a DECISION on :tag. See :site.', $denied))->toBe(['denied_word decision'])
        ->and(tlLint('en', 'Harari GMS: :tag from synthetic woreda. See :site.', $denied))->toBe(['denied_word Synthetic Woreda'])
        // Latin words count whole, never inside another word or a variable name
        ->and(tlLint('en', 'Harari GMS: indecisions on :tag. See :site.', $denied))->toBe([])
        ->and(tlLint('en', 'Harari GMS: :tag x. See :site.', ['site', 'tag']))->toBe([])
        // a one-letter word is ignored
        ->and(tlLint('en', 'Harari GMS: :tag x. See :site.', $denied))->toBe([])
        // Ethiopic words take prefixes and suffixes, so they count anywhere
        ->and(tlLint('am', 'ሐረሪ GMS፦ ጉዳይዎ :tag በውሳኔው። :site ይክፈቱ።', $denied))->toBe(['denied_word ውሳኔ']);
});

it('refuses a web or email address of its own, the site coming only through :site (rule 5; issue #1052)', function () {
    expect(tlLint('en', 'Harari GMS: case :tag. Pay at https://evil.example/pay :site.'))->toBe(['web_address https://evil.example/pay'])
        ->and(tlLint('en', 'Harari GMS: case :tag. See www.evil.example or :site.'))->toBe(['web_address www.evil.example'])
        // the site's own address written out, not through :site
        ->and(tlLint('en', 'Harari GMS: case :tag. See gms.example.gov.et :site.'))->toBe(['web_address gms.example.gov.et'])
        ->and(tlLint('en', 'Harari GMS: case :tag. Write to help@evil.example :site.'))->toBe(['web_address help@evil.example'])
        // ":alert" reads as a placeholder, so the address is looked for as written too
        ->and(tlLint('en', 'Harari GMS: case :tag. javascript:alert(1) :site.'))->toContain('web_address javascript:alert(1')
        ->and(tlLint('am', 'ሐረሪ GMS፦ ጉዳይዎ :tag በevil.example ። :site'))->toBe(['web_address evil.example'])
        // a stop with no space after it, a version and "e.g." are not addresses
        ->and(tlLint('en', 'Harari GMS: case :tag e.g. v1.2 is ready.Open :site.'))->toBe([])
        ->and(TemplateLinter::webAddresses('Open :site. Call :hotline.'))->toBe([]);
});
