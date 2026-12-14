<?php

/*
| Screen A31, a form being sent (issue #908): public/js/citizen.js says so
| on the button and does not send the same form twice while it is on its
| way, so a second press on a slow connection sends no second message.
| These tests read the script and the page that loads it; the browser
| check is in the accessibility notes.
*/

/** public/js/citizen.js, read whole. */
function bsyScript(): string
{
    return (string) file_get_contents(public_path('js/citizen.js'));
}

it('marks a post no other handler took over as on its way, and stops a second one', function () {
    $script = bsyScript();

    expect($script)->toContain("|| event.defaultPrevented) {\n            return;\n        }")
        ->and($script)->toContain("form.setAttribute('data-sending', '');")
        ->and($script)->toContain("form.setAttribute('aria-busy', 'true');")
        ->and($script)->toContain("if ((held && held.form === form) || form.hasAttribute('data-sending')) {");
});

it('lets the form be sent again after a few seconds or on coming back to the page', function () {
    $script = bsyScript();

    expect($script)->toContain('var BUSY_FOR = 8000;')
        ->and($script)->toContain("window.addEventListener('pageshow', function () {")
        ->and($script)->toContain("button.textContent = button.getAttribute('data-label');");
});

it('gives the button its sending word in the page language', function (string $locale) {
    $html = (string) $this->get("/{$locale}")->assertOk()->getContent();

    expect($html)->toContain('data-busy="'.e(__('site.outbox.busy', [], $locale)).'"')
        ->and(__('site.outbox.busy', [], $locale))->not->toBe('site.outbox.busy');
})->with(['en', 'am']);
