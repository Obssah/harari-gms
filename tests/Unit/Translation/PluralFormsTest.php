<?php

use App\Support\Translation\PluralForms;

/*
| Plural strings in the translator kit (issue #94; i18n.md §3.4).
| Translators never edit pipes.
*/

it('keeps a string without pipes as one unit', function () {
    expect(PluralForms::split('Hello :name'))->toBe([['name' => '', 'prefix' => '', 'text' => 'Hello :name']])
        ->and(PluralForms::unitId('test.greeting', ''))->toBe('test.greeting')
        ->and(PluralForms::splitTranslation('Hello', 'ሰላም'))->toBe(['' => 'ሰላም'])
        ->and(PluralForms::join('Hello', ['' => 'ሰላም']))->toBe('ሰላም');
});

it('names two plain forms one and other, and joins them plain for the locale rule', function () {
    expect(array_column(PluralForms::split(':count day left|:count days left'), 'name'))->toBe(['one', 'other'])
        ->and(PluralForms::unitId('test.days', 'other'))->toBe('test.days#other')
        ->and(PluralForms::join(':count day left|:count days left', ['one' => ':count ቀን', 'other' => ':count ቀናት']))->toBe(':count ቀን|:count ቀናት');
});

it('numbers forms with ranges, and puts the English ranges back', function () {
    $english = '{0} No days|{1} :count day|[2,*] :count days';
    $forms = PluralForms::split($english);

    expect(array_column($forms, 'name'))->toBe(['1', '2', '3'])
        ->and(array_column($forms, 'prefix'))->toBe(['{0} ', '{1} ', '[2,*] '])
        ->and(array_column($forms, 'text'))->toBe(['No days', ':count day', ':count days'])
        ->and(PluralForms::join($english, ['1' => 'ቀን የለም', '2' => ':count ቀን', '3' => ':count ቀናት']))->toBe('{0} ቀን የለም|{1} :count ቀን|[2,*] :count ቀናት')
        ->and(PluralForms::splitTranslation($english, '{0} ቀን የለም|{1} :count ቀን|[2,*] :count ቀናት'))->toBe(['1' => 'ቀን የለም', '2' => ':count ቀን', '3' => ':count ቀናት']);
});

it('numbers two forms that carry ranges', function () {
    expect(array_column(PluralForms::split('{1} :count day|[2,*] :count days'), 'name'))->toBe(['1', '2']);
});

it('gives empty forms for a missing or short translation', function () {
    expect(PluralForms::splitTranslation('a|b', ''))->toBe(['one' => '', 'other' => ''])
        ->and(PluralForms::splitTranslation('a|b', 'only one'))->toBe(['one' => 'only one', 'other' => '']);
});
