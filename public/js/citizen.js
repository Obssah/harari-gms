/*
 * Offline support on the citizen site (screen A30; ADR-0021; issues #904
 * and #906; Q267). The site works without it.
 *
 * 1. Registers the service worker that shows the offline page when a page
 *    cannot be opened for want of a connection.
 * 2. Holds a form sent with no connection: the words stay in the form, on
 *    this page, and the form is sent once the connection returns. Nothing
 *    is written to the device's storage, so a shared phone or a kebele
 *    office computer keeps nothing once the page is closed.
 * 3. Says a form is being sent, and does not send it twice while it is
 *    (A31; issue #908): on a slow connection a second press would send a
 *    second message. After a few seconds, or on coming back to the page,
 *    the form can be sent again, as a download leaves the page as it was.
 * 4. Shows how much of a file has gone (A12; issue #912): a form marked
 *    data-upload is sent by the script, with a progress bar, and the page
 *    then goes where the server says. A lost connection holds the form as
 *    in 2; any other trouble sends the form as the page itself would.
 * 5. Says how many characters are left in a text box with a limit (A11;
 *    issue #914). The page already says the limit and the browser stops
 *    at it; a screen reader hears the count once typing pauses.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    if (!script) {
        return;
    }

    var worker = script.getAttribute('data-sw');
    if (worker && 'serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(worker, { scope: '/' }).catch(function () {
                // No offline page then; the site itself is not affected.
            });
        });
    }

    var waiting = script.getAttribute('data-waiting') || '';
    var sending = script.getAttribute('data-sending') || '';
    var busy = script.getAttribute('data-busy') || '';
    var left = script.getAttribute('data-left') || '';
    var held = null;
    var BUSY_FOR = 8000;
    var HEARD_AFTER = 1000;

    if (left.indexOf(':count') !== -1) {
        Array.prototype.forEach.call(document.querySelectorAll('textarea[maxlength]'), counter);
    }

    // Before any other handler (the proof-of-work check needs the network too).
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') {
            return;
        }
        if ((held && held.form === form) || form.hasAttribute('data-sending')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (navigator.onLine !== false) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        hold(form, event.submitter || null);
    }, true);

    // After every other handler: a form no handler took over is on its way.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post' || event.defaultPrevented) {
            return;
        }
        var button = event.submitter && event.submitter.form === form ? event.submitter : null;
        form.setAttribute('data-sending', '');
        form.setAttribute('aria-busy', 'true');
        if (button && busy !== '') {
            button.setAttribute('data-label', button.textContent);
            button.textContent = busy;
        }
        if (form.hasAttribute('data-upload') && typeof window.FormData === 'function' && typeof window.XMLHttpRequest === 'function') {
            event.preventDefault();
            upload(form, button);
            return;
        }
        window.setTimeout(function () {
            ready(form);
        }, BUSY_FOR);
    });

    // Back to a page kept by the browser: its forms can be sent again.
    window.addEventListener('pageshow', function () {
        Array.prototype.forEach.call(document.querySelectorAll('form[data-sending]'), ready);
    });

    window.addEventListener('online', function () {
        if (!held) {
            return;
        }
        var form = held.form;
        var submitter = held.submitter;
        held.status.textContent = sending;
        held.status.setAttribute('data-outbox', 'sending');
        held = null;
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
        } else {
            HTMLFormElement.prototype.submit.call(form);
        }
    });

    function ready(form) {
        form.removeAttribute('data-sending');
        form.removeAttribute('aria-busy');
        Array.prototype.forEach.call(form.querySelectorAll('[data-label]'), function (button) {
            button.textContent = button.getAttribute('data-label');
            button.removeAttribute('data-label');
        });
    }

    function upload(form, button) {
        var bar = document.createElement('progress');
        bar.className = 'upload-progress';
        bar.max = 100;
        bar.value = 0;
        bar.setAttribute('aria-label', busy);
        form.insertBefore(bar, button || null);

        var data = new FormData(form);
        if (button && button.name) {
            data.append(button.name, button.value);
        }
        var request = new XMLHttpRequest();
        request.open('POST', form.action);
        request.setRequestHeader('X-Upload-Progress', '1');
        request.upload.addEventListener('progress', function (event) {
            if (event.lengthComputable && event.total > 0) {
                bar.value = Math.round(event.loaded / event.total * 100);
            }
        });
        request.addEventListener('load', function () {
            var location = null;
            try {
                location = JSON.parse(request.responseText).location;
            } catch (e) {
                location = null;
            }
            var target = typeof location === 'string' ? new URL(location, window.location.href) : null;
            if (request.status === 200 && target && target.origin === window.location.origin) {
                go(target);
                return;
            }
            // Anything else: the form as the page itself would send it, so the server's own page is shown.
            bar.remove();
            ready(form);
            HTMLFormElement.prototype.submit.call(form);
        });
        request.addEventListener('error', function () {
            bar.remove();
            ready(form);
            hold(form, button);
        });
        request.send(data);
    }

    // To the page the server named. The case page sends back to itself with
    // only a #part added, which a browser would scroll to without loading.
    function go(target) {
        var here = new URL(window.location.href);
        if (target.pathname === here.pathname && target.search === here.search) {
            window.history.replaceState(null, '', target.href);
            window.location.reload();
        } else {
            window.location.assign(target.href);
        }
    }

    function hold(form, submitter) {
        var status = form.querySelector('[data-outbox]');
        if (!status) {
            status = document.createElement('p');
            status.className = 'notice notice-warn';
            status.setAttribute('role', 'status');
            form.insertBefore(status, form.firstChild);
        }
        status.setAttribute('data-outbox', 'waiting');
        status.textContent = waiting;
        held = { form: form, submitter: submitter, status: status };
    }
    function counter(box) {
        var max = parseInt(box.getAttribute('maxlength'), 10);
        if (!(max > 0) || !box.id) {
            return;
        }
        var shown = document.createElement('p');
        shown.className = 'hint counter';
        shown.setAttribute('aria-hidden', 'true');
        shown.setAttribute('data-counter', box.id);
        var heard = document.createElement('p');
        heard.className = 'visually-hidden';
        heard.setAttribute('role', 'status');
        box.insertAdjacentElement('afterend', shown);
        shown.insertAdjacentElement('afterend', heard);
        var pause = null;

        function show() {
            var rest = Math.max(max - box.value.length, 0);
            shown.textContent = left.replace(':count', rest.toLocaleString('en'));
            shown.classList.toggle('counter-low', rest <= Math.ceil(max / 10));
            return shown.textContent;
        }

        show();
        box.addEventListener('input', function () {
            var words = show();
            window.clearTimeout(pause);
            pause = window.setTimeout(function () {
                heard.textContent = words;
            }, HEARD_AFTER);
        });
    }
})();
