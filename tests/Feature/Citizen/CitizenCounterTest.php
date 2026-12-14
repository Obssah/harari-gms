<?php

/*
| Screen A11, characters left in a text box (issue #914). public/js/citizen.js
| adds the count below every text box with a limit; these tests read the
| script and the page that gives it its words. The browser check is in the
| accessibility notes.
*/

/** public/js/citizen.js, read whole. */
function cntScript(): string
{
    return (string) file_get_contents(public_path('js/citizen.js'));
}

it('counts in every text box with a limit, and only when it has the words', function () {
    $script = cntScript();

    expect($script)->toContain("var left = script.getAttribute('data-left') || '';")
        ->and($script)->toContain("if (left.indexOf(':count') !== -1) {")
        ->and($script)->toContain("document.querySelectorAll('textarea[maxlength]'), counter);")
        ->and($script)->toContain('var rest = Math.max(max - box.value.length, 0);')
        ->and($script)->toContain("left.replace(':count', rest.toLocaleString('en'))");
});

it('shows the count at once and lets a screen reader hear it once typing pauses', function () {
    $script = cntScript();

    expect($script)->toContain("shown.setAttribute('aria-hidden', 'true');")
        ->and($script)->toContain("heard.className = 'visually-hidden';")
        ->and($script)->toContain("heard.setAttribute('role', 'status');")
        ->and($script)->toContain('var HEARD_AFTER = 1000;')
        ->and($script)->toContain('window.clearTimeout(pause);')
        ->and($script)->toContain("box.addEventListener('input', function () {");
});

it('gives the words in the page language, with the place for the number', function () {
    foreach (['en', 'am'] as $locale) {
        $words = __('site.counter.left', [], $locale);
        $html = (string) $this->get('/'.$locale)->assertOk()->getContent();

        expect($words)->toContain(':count')
            ->and($words)->not->toBe('site.counter.left')
            ->and($html)->toContain('data-left="'.e($words).'"');
    }
});

it('marks the last tenth without leaning on colour alone', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect(cntScript())->toContain("shown.classList.toggle('counter-low', rest <= Math.ceil(max / 10));")
        ->and($css)->toContain('.counter-low { color: var(--ink); font-weight: 700; }');
});
