/*
 * The citizen display of a walk-in desk (C14; ADR-0030, proposed; issue #623).
 *
 * The display makes an ECDH P-256 key pair whose private half cannot be
 * exported, keeps it in IndexedDB, and sends only the public half when it
 * enrols. It then asks every few seconds for a receipt sealed to it, and
 * opens it here: HKDF-SHA256 (salt: the one-time public key; info:
 * "gms-desk-receipt-v1|<display>|<receipt>") gives the AES-256-GCM key, and
 * the receipt's id is the additional data. The receipt is shown for 3
 * minutes or until "I have it", then cleared from the page. It is never
 * stored, logged or sent anywhere.
 */
(() => {
    'use strict';

    const INFO = 'gms-desk-receipt-v1';
    const DB_NAME = 'gms-desk-display';
    const STORE = 'keys';
    const KEY = 'display';
    const POLL_MS = 3000;
    const SHOW_MS = 3 * 60 * 1000;
    const FAILED_MS = 30 * 1000;
    const encoder = new TextEncoder();

    const fromBase64 = (text) => Uint8Array.from(atob(text), (c) => c.charCodeAt(0));
    const toBase64 = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer)));

    /** Opens a taken receipt with the display's private key; throws if it was not sealed to it. */
    async function openReceipt(privateKey, taken) {
        const ephemeral = fromBase64(taken.ephemeral_key);
        const peer = await crypto.subtle.importKey('raw', ephemeral, { name: 'ECDH', namedCurve: 'P-256' }, false, []);
        const shared = await crypto.subtle.deriveBits({ name: 'ECDH', public: peer }, privateKey, 256);
        const hkdf = await crypto.subtle.importKey('raw', shared, 'HKDF', false, ['deriveKey']);
        const key = await crypto.subtle.deriveKey(
            { name: 'HKDF', hash: 'SHA-256', salt: ephemeral, info: encoder.encode(`${INFO}|${taken.display_id}|${taken.id}`) },
            hkdf,
            { name: 'AES-GCM', length: 256 },
            false,
            ['decrypt'],
        );
        const plain = await crypto.subtle.decrypt(
            { name: 'AES-GCM', iv: fromBase64(taken.nonce), additionalData: encoder.encode(taken.id), tagLength: 128 },
            key,
            fromBase64(taken.ciphertext),
        );
        const receipt = JSON.parse(new TextDecoder().decode(plain));
        if (receipt === null || typeof receipt.receipt !== 'string') {
            throw new Error('Not a receipt.');
        }

        return receipt;
    }

    /** A key pair whose private half never leaves this browser; the raw public half to send. */
    async function makeKeyPair() {
        const pair = await crypto.subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, false, ['deriveBits']);
        const publicKey = await crypto.subtle.exportKey('raw', pair.publicKey);

        return { privateKey: pair.privateKey, publicKey: toBase64(publicKey) };
    }

    function database() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open(DB_NAME, 1);
            request.onupgradeneeded = () => request.result.createObjectStore(STORE);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
    }

    async function storedKey() {
        const db = await database();

        return new Promise((resolve, reject) => {
            const request = db.transaction(STORE).objectStore(STORE).get(KEY);
            request.onsuccess = () => resolve(request.result ?? null);
            request.onerror = () => reject(request.error);
        });
    }

    async function storeKey(privateKey) {
        const db = await database();

        return new Promise((resolve, reject) => {
            const transaction = db.transaction(STORE, 'readwrite');
            transaction.objectStore(STORE).put(privateKey, KEY);
            transaction.oncomplete = () => resolve();
            transaction.onerror = () => reject(transaction.error);
        });
    }

    window.GmsDeskDisplay = Object.freeze({ openReceipt, makeKeyPair });

    const main = document.querySelector('[data-desk-display]');
    if (main === null) {
        return;
    }

    const views = main.querySelectorAll('[data-view]');
    const show = (name) => views.forEach((view) => { view.hidden = view.dataset.view !== name; });
    const texts = JSON.parse(main.dataset.receiptTexts);
    let privateKey = null;
    let timer = null;

    function clearReceipt() {
        const section = main.querySelector('[data-view="receipt"]');
        section.querySelectorAll('h2, p, button').forEach((element) => { element.textContent = ''; });
        section.removeAttribute('lang');
    }

    function showReceipt(receipt, locale) {
        const words = texts[locale] ?? texts[document.documentElement.lang];
        const section = main.querySelector('[data-view="receipt"]');
        section.setAttribute('lang', locale);
        section.querySelector('[data-receipt-heading]').textContent = words.heading;
        section.querySelector('[data-receipt-intro]').textContent = words.intro;
        section.querySelector('[data-receipt-code]').textContent = receipt.receipt;
        section.querySelector('[data-receipt-clears]').textContent = words.clears;
        const done = section.querySelector('[data-receipt-done]');
        done.textContent = words.done;
        show('receipt');

        return new Promise((resolve) => {
            const finish = () => {
                clearTimeout(timer);
                done.removeEventListener('click', finish);
                clearReceipt();
                resolve();
            };
            done.addEventListener('click', finish);
            timer = setTimeout(finish, SHOW_MS);
        });
    }

    function showEnrol(lost) {
        main.querySelector('[data-lost]').hidden = !lost;
        show('enrol');
    }

    async function poll() {
        let response;
        try {
            response = await fetch(main.dataset.receiptUrl, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
        } catch {
            setTimeout(poll, POLL_MS);
            return;
        }

        if (response.status === 401) {
            showEnrol(true);
            return;
        }
        if (response.status === 200) {
            const taken = await response.json();
            try {
                await showReceipt(await openReceipt(privateKey, taken), taken.locale);
            } catch {
                clearReceipt();
                show('failed');
                await new Promise((resolve) => { setTimeout(resolve, FAILED_MS); });
            }
        }
        show('ready');
        setTimeout(poll, POLL_MS);
    }

    async function enrol(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const failed = form.querySelector('[data-enrol-failed]');
        failed.hidden = true;
        const pair = await makeKeyPair();
        const response = await fetch(main.dataset.enrolUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ code: form.elements.code.value, public_key: pair.publicKey }),
        });
        form.elements.code.value = '';
        if (response.status !== 201) {
            failed.hidden = false;
            return;
        }
        await storeKey(pair.privateKey);
        window.location.reload();
    }

    async function start() {
        if (!window.isSecureContext || !window.crypto?.subtle || !window.indexedDB) {
            show('unsupported');
            return;
        }
        main.querySelector('[data-enrol-form]').addEventListener('submit', enrol);
        try {
            privateKey = await storedKey();
        } catch {
            show('unsupported');
            return;
        }
        if (main.dataset.enrolled !== '1' || privateKey === null) {
            // A display whose browser storage was cleared has lost its key: it is enrolled again.
            showEnrol(main.dataset.enrolled === '1');
            return;
        }
        show('ready');
        poll();
    }

    start();
})();
