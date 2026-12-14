<?php

/*
| Screen A30 part b, a form sent with no connection (issue #906; Q267;
| ADR-0021). public/js/citizen.js holds the form on the page and sends it
| when the connection returns; it writes nothing to the device. These
| tests read the script and the pages that load it; the browser check is
| in the accessibility notes.
*/

/** public/js/citizen.js, read whole. */
function obxScript(): string
{
    return (string) file_get_contents(public_path('js/citizen.js'));
}

it('holds only a form post made with no connection, before any other handler', function () {
    $script = obxScript();

    expect($script)->toContain("form.method.toLowerCase() !== 'post'")
        ->and($script)->toContain('if (navigator.onLine !== false) {')
        ->and($script)->toContain("event.stopImmediatePropagation();\n        hold(form, event.submitter || null);")
        ->and($script)->toContain('}, true);')
        ->and($script)->toContain("window.addEventListener('online', function () {")
        ->and($script)->toContain('form.requestSubmit(');
});

it('writes nothing about the citizen to the device', function () {
    $script = obxScript();

    foreach (['localStorage', 'sessionStorage', 'indexedDB', 'caches', 'document.cookie', 'fetch(', 'sendBeacon'] as $store) {
        expect($script)->not->toContain($store);
    }
    // The one request it makes itself is a file form's own post, to the form's own address (#912).
    expect(substr_count($script, '.open('))->toBe(1)
        ->and($script)->toContain("request.open('POST', form.action);");
});

it('gives the waiting and sending words in the page language', function () {
    $html = (string) $this->get('/am')->assertOk()->getContent();

    expect($html)->toContain('data-waiting="'.e(__('site.outbox.waiting', [], 'am')).'"')
        ->and($html)->toContain('data-sending="'.e(__('site.outbox.sending', [], 'am')).'"')
        ->and(__('site.outbox.waiting', [], 'am'))->not->toBe('site.outbox.waiting');
});

it('loads on an error page too, so a form on any page is held', function () {
    expect((string) $this->get('/en/no-such-page')->assertNotFound()->getContent())
        ->toContain('<script src="'.asset('js/citizen.js').'" nonce="');
});
