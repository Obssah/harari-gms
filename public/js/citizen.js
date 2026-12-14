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
    var held = null;

    // Before any other handler (the proof-of-work check needs the network too).
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') {
            return;
        }
        if (held && held.form === form) {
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
})();
