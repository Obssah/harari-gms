/*
 * Registers the citizen site's service worker (screen A30; ADR-0021;
 * issue #904; Q267), which shows the offline page when there is no
 * connection. Nothing else; the site works without it.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    var worker = script && script.getAttribute('data-sw');
    if (!worker || !('serviceWorker' in navigator) || !window.isSecureContext) {
        return;
    }

    window.addEventListener('load', function () {
        navigator.serviceWorker.register(worker, { scope: '/' }).catch(function () {
            // No offline page then; the site itself is not affected.
        });
    });
})();
