<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413f6fc4ceeb35a81f5b16f3ee4ffe316f53:tests/Feature/Localization/GlossaryTest.php.
 * Changes: the first case only, on a term list instead of the model;
 * GMS sample terms. The grid and Filament cases wait for screen D14.
 * The Ethiopic and Oromo terms are samples, not approved translations.
 */

use App\Support\Translation\Glossary;

function sampleGlossary(): Glossary
{
    return new Glossary([
        ['en' => 'Sample Office', 'term' => 'ናሙና ቢሮ', 'notes' => 'Never shortened'],
        ['en' => 'receipt', 'term' => 'ደረሰኝ', 'notes' => ''],
    ]);
}

it('finds approved terms as whole words and checks the translation uses them', function () {
    expect(sampleGlossary()->check('About the Sample Office', 'ስለ ናሙና ቢሮ'))->toBe([
        ['en' => 'Sample Office', 'term' => 'ናሙና ቢሮ', 'notes' => 'Never shortened', 'followed' => true],
    ])
        ->and(sampleGlossary()->breaks('About the sample office', 'ስለ ቢሮው'))->toBeTrue()
        ->and(sampleGlossary()->check('Sample Officers', 'x'))->toBe([])
        ->and(sampleGlossary()->check('Keep your receipt.', 'ደረሰኝዎን ያስቀምጡ።')[0]['followed'])->toBeTrue();
});

it('counts an empty translation as nothing to break', function () {
    expect(sampleGlossary()->breaks('Your receipt', ''))->toBeFalse();
});

it('finds every term a text uses', function () {
    expect(array_column(sampleGlossary()->check('The Sample Office gives a receipt', ''), 'en'))->toBe(['Sample Office', 'receipt']);
});

it('has nothing to break without terms for the locale', function () {
    expect((new Glossary([]))->breaks('Your receipt', 'anything'))->toBeFalse();
});
