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
 * 6. Sends the file of a form marked data-resumable in parts first (A12;
 *    ADR-0021; issue #926), by the tus protocol, to the address it names:
 *    a lost connection then loses one part, and the page carries on from
 *    where the server says once the connection is back. The form follows
 *    with the upload's id in place of the file.
 * 7. Closes the language menu in the header (A01; ADR-0044) on Escape or
 *    on a press outside it. The menu is a details element, so it opens
 *    and closes without this script too.
 * 8. Offers to install the site as an app (issue #1110), in its own block
 *    at the end of this file.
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
    var PART = 256 * 1024;
    var RETRY_AFTER = 5000;

    var menu = document.querySelector('.languages details');
    if (menu) {
        document.addEventListener('click', function (event) {
            if (menu.open && !menu.contains(event.target)) {
                menu.open = false;
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.open) {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });
    }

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

        var input = form.querySelector('input[type="file"]');
        var file = input && input.files && input.files.length === 1 ? input.files[0] : null;
        var start = form.getAttribute('data-resumable');
        if (start && file && file.size > 0 && typeof file.slice === 'function'
            && typeof window.TextEncoder === 'function' && typeof FormData.prototype.delete === 'function') {
            resumable(form, button, bar, start, file);
        } else {
            whole(form, button, bar, null);
        }
    }

    // The form as it is, file and all, in one request.
    function whole(form, button, bar, upload) {
        var data = new FormData(form);
        if (upload) {
            data.delete('file');
            data.append('upload', upload);
        }
        if (button && button.name) {
            data.append(button.name, button.value);
        }
        send('POST', form.action, { 'X-Upload-Progress': '1' }, data, upload ? null : function (loaded, total) {
            bar.value = Math.round(loaded / total * 100);
        }, function (request) {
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
        }, function () {
            bar.remove();
            ready(form);
            hold(form, button);
        });
    }

    // The file in parts (A12; ADR-0021; issue #926): a lost connection loses
    // one part, and the rest goes once it is back. Any refusal sends the form
    // as a whole, so the server's own page says why.
    function resumable(form, button, bar, start, file) {
        var token = form.querySelector('input[name="_token"]');
        var tus = { 'Tus-Resumable': '1.0.0', 'X-CSRF-TOKEN': token ? token.value : '' };
        var address = null;
        var at = 0;

        function headed(extra) {
            return Object.assign({}, tus, extra);
        }
        function shown(sent) {
            bar.value = Math.round(sent / file.size * 100);
        }
        function plain() {
            whole(form, button, bar, null);
        }
        // Waits for the connection, then asks the server how much arrived.
        function lost() {
            var status = notice(form);
            status.setAttribute('data-outbox', 'waiting');
            status.textContent = form.getAttribute('data-waiting') || waiting;
            var timer = null;
            var again = function () {
                window.removeEventListener('online', again);
                window.clearTimeout(timer);
                status.setAttribute('data-outbox', 'sending');
                status.textContent = sending;
                where();
            };
            timer = window.setTimeout(again, RETRY_AFTER);
            window.addEventListener('online', again);
        }
        function where() {
            send('HEAD', address, tus, null, null, function (request) {
                var offset = Number(request.getResponseHeader('Upload-Offset'));
                if (request.status === 200 && offset >= 0 && offset <= file.size) {
                    at = offset;
                    shown(at);
                    next();
                } else {
                    plain();
                }
            }, lost);
        }
        function next() {
            if (at >= file.size) {
                whole(form, button, bar, address.split('/').pop());
                return;
            }
            var part = file.slice(at, Math.min(at + PART, file.size));
            send('PATCH', address, headed({ 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': String(at) }), part, function (loaded) {
                shown(at + loaded);
            }, function (request) {
                var offset = Number(request.getResponseHeader('Upload-Offset'));
                if (request.status === 204 && offset > at && offset <= file.size) {
                    at = offset;
                    shown(at);
                    next();
                } else if (request.status === 409) {
                    where();
                } else {
                    plain();
                }
            }, lost);
        }

        send('POST', start, headed({ 'Upload-Length': String(file.size), 'Upload-Metadata': 'filename ' + base64(file.name) }), null, null, function (request) {
            var location = request.getResponseHeader('Location');
            var target = location ? new URL(location, window.location.href) : null;
            if (request.status === 201 && target && target.origin === window.location.origin) {
                address = target.href;
                next();
            } else {
                plain();
            }
        }, function () {
            bar.remove();
            ready(form);
            hold(form, button);
        });
    }

    // The one way this script sends anything itself.
    function send(method, url, headers, body, progress, done, failed) {
        var request = new XMLHttpRequest();
        request.open(method, url);
        Object.keys(headers).forEach(function (name) {
            request.setRequestHeader(name, headers[name]);
        });
        if (progress) {
            request.upload.addEventListener('progress', function (event) {
                if (event.lengthComputable && event.total > 0) {
                    progress(event.loaded, event.total);
                }
            });
        }
        request.addEventListener('load', function () {
            done(request);
        });
        request.addEventListener('error', failed);
        request.send(body);
    }

    function base64(text) {
        var bytes = new window.TextEncoder().encode(text);
        var binary = '';
        for (var i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binary);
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
        var status = notice(form);
        status.setAttribute('data-outbox', 'waiting');
        // A form may say it in its own words, as a file form does (#928).
        status.textContent = form.getAttribute('data-waiting') || waiting;
        held = { form: form, submitter: submitter, status: status };
    }

    function notice(form) {
        var status = form.querySelector('[data-outbox]');
        if (!status) {
            status = document.createElement('p');
            status.className = 'notice notice-warn';
            status.setAttribute('role', 'status');
            form.insertBefore(status, form.firstChild);
        }
        return status;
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

/*
 * 7. Records a voice note where the browser can (A16; ADR-0038; issue
 *    #971). The page has a file field for a sound file and works without
 *    this. Where the browser records Opus, the recorder shows: the citizen
 *    ticks that a voice can identify them, then records, stops and plays it
 *    back; recording stops itself at the limit (Q283). The recording is put
 *    in the file field, so the form sends it like any file, in parts where
 *    it can. Nothing is kept on the device: the recording lives on this
 *    page only.
 */
(function () {
    'use strict';

    var boxes = document.querySelectorAll('[data-recorder]');
    if (boxes.length === 0 || !window.isSecureContext || typeof window.MediaRecorder !== 'function'
        || !navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function'
        || typeof window.DataTransfer !== 'function' || typeof window.File !== 'function') {
        return;
    }

    // Only what the server takes as a voice note: Opus, in WebM or Ogg.
    var type = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus'].filter(function (candidate) {
        return typeof MediaRecorder.isTypeSupported === 'function' && MediaRecorder.isTypeSupported(candidate);
    })[0];
    if (!type) {
        return;
    }

    Array.prototype.forEach.call(boxes, setUp);

    function setUp(box) {
        var form = box.closest('form');
        var input = form ? form.querySelector('input[type="file"]') : null;
        var button = box.querySelector('[data-recorder-action]');
        var clock = box.querySelector('[data-recorder-time]');
        var player = box.querySelector('[data-recorder-play]');
        var status = box.querySelector('[data-recorder-status]');
        if (!input || !button || !clock || !player || !status) {
            return;
        }
        var tick = form.querySelector('[data-voice="understood"]');
        // Two seconds short of the server's limit, which a recording stopped on the second could pass.
        var limit = Math.max(1, (parseInt(box.getAttribute('data-seconds'), 10) || 300) - 2);
        var recorder = null;
        var stream = null;
        var parts = [];
        var started = 0;
        var timer = null;
        var address = null;

        box.hidden = false;

        button.addEventListener('click', function () {
            if (recorder && recorder.state === 'recording') {
                recorder.stop();
                return;
            }
            if (tick && !tick.checked) {
                status.textContent = box.getAttribute('data-tick') || '';
                tick.focus();
                return;
            }
            navigator.mediaDevices.getUserMedia({ audio: true }).then(start, function () {
                status.textContent = box.getAttribute('data-denied') || '';
            });
        });

        function start(given) {
            stream = given;
            parts = [];
            try {
                recorder = new MediaRecorder(stream, { mimeType: type, audioBitsPerSecond: 24000 });
            } catch (e) {
                stop();
                status.textContent = box.getAttribute('data-denied') || '';
                return;
            }
            recorder.addEventListener('dataavailable', function (event) {
                if (event.data && event.data.size > 0) {
                    parts.push(event.data);
                }
            });
            recorder.addEventListener('stop', done);
            recorder.start(1000);
            started = Date.now();
            clock.textContent = '0:00';
            timer = window.setInterval(tock, 500);
            player.hidden = true;
            button.textContent = box.getAttribute('data-stop') || '';
            status.textContent = box.getAttribute('data-recording') || '';
        }

        function tock() {
            var seconds = Math.min(limit, Math.floor((Date.now() - started) / 1000));
            clock.textContent = Math.floor(seconds / 60) + ':' + ('0' + seconds % 60).slice(-2);
            if (seconds >= limit && recorder && recorder.state === 'recording') {
                status.textContent = box.getAttribute('data-limit') || '';
                recorder.stop();
            }
        }

        function stop() {
            window.clearInterval(timer);
            if (stream) {
                stream.getTracks().forEach(function (track) {
                    track.stop();
                });
            }
        }

        function done() {
            stop();
            var kind = type.split(';')[0];
            var sound = new Blob(parts, { type: kind });
            var name = 'voice-note' + (kind === 'audio/ogg' ? '.ogg' : '.webm');
            var chosen = new DataTransfer();
            chosen.items.add(new File([sound], name, { type: kind }));
            input.files = chosen.files;
            if (address) {
                URL.revokeObjectURL(address);
            }
            address = URL.createObjectURL(sound);
            player.src = address;
            player.hidden = false;
            button.textContent = box.getAttribute('data-again') || '';
            if (status.textContent !== (box.getAttribute('data-limit') || '')) {
                status.textContent = box.getAttribute('data-recorded') || '';
            }
        }
    }
})();

/*
 * 8. Installs the site as an app (issue #1110; ADR-0021). The header's
 *    install button stays hidden unless the browser can install the site:
 *    Chrome, Edge and Samsung Internet on a phone or a computer offer it
 *    themselves (beforeinstallprompt), and the panel's Install button asks
 *    them; Safari on an iPhone, an iPad or a Mac has no such offer, so the
 *    panel says where its own menu item is. Never shown inside the
 *    installed app. The panel first says that the icon can be seen by
 *    anyone who uses the device.
 */
(function () {
    'use strict';

    // The header's button on a wide screen, the strip under the header on a phone; the stylesheet shows one.
    var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-install]'));
    var panel = document.querySelector('[data-install-panel]');
    if (buttons.length === 0 || !panel) {
        return;
    }
    var installed = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    if (installed) {
        return;
    }

    var go = panel.querySelector('[data-install-go]');
    var ios = panel.querySelector('[data-install-ios]');
    var mac = panel.querySelector('[data-install-mac]');
    var close = panel.querySelector('[data-install-close]');
    var offer = null;
    var agent = window.navigator.userAgent;
    var appleMobile = /iPhone|iPad|iPod/.test(agent) || (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1);
    var macSafari = !appleMobile && /Macintosh/.test(agent) && /Version\/(1[7-9]|[2-9]\d)/.test(agent) && /Safari/.test(agent) && !/Chrome|Chromium|CriOS|Edg|OPR|Firefox|FxiOS/.test(agent);

    var opener = buttons[0];

    function show() {
        buttons.forEach(function (button) {
            button.hidden = false;
        });
    }

    function toggle(open) {
        panel.hidden = !open;
        buttons.forEach(function (button) {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        if (open) {
            panel.querySelector('h2').focus();
        }
    }

    function hideAll() {
        toggle(false);
        buttons.forEach(function (button) {
            button.hidden = true;
        });
    }

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        offer = event;
        go.hidden = false;
        ios.hidden = true;
        mac.hidden = true;
        show();
    });

    if (appleMobile && 'serviceWorker' in window.navigator) {
        ios.hidden = false;
        show();
    } else if (macSafari) {
        mac.hidden = false;
        show();
    }

    buttons.forEach(function (button) {
        button.addEventListener('click', function () {
            opener = button;
            toggle(panel.hidden);
        });
    });
    close.addEventListener('click', function () {
        toggle(false);
        opener.focus();
    });
    go.addEventListener('click', function () {
        if (!offer) {
            return;
        }
        var asked = offer;
        offer = null;
        asked.prompt();
        // Either way the offer is used up; the browser makes a new one on a later visit.
        asked.userChoice.then(hideAll, hideAll);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !panel.hidden) {
            toggle(false);
            opener.focus();
        }
    });
    window.addEventListener('appinstalled', hideAll);
})();

/* Show or hide a typed password (ADR-0046; issue #1118). The button stays hidden without this script. */
(function () {
    'use strict';

    Array.prototype.forEach.call(document.querySelectorAll('[data-show-password]'), function (button) {
        var input = document.getElementById(button.getAttribute('aria-controls'));
        var show = button.textContent;
        if (!input) {
            return;
        }
        button.hidden = false;
        button.addEventListener('click', function () {
            var shown = input.type === 'text';
            input.type = shown ? 'password' : 'text';
            button.setAttribute('aria-pressed', shown ? 'false' : 'true');
            button.textContent = shown ? show : button.getAttribute('data-hide');
        });
    });
})();

/* The header's menus close on Escape and on a click outside them (issue #1129). */
(function () {
    'use strict';

    function shut(event) {
        Array.prototype.forEach.call(document.querySelectorAll('.header-bar details[open]'), function (menu) {
            if (event.type === 'click' ? !menu.contains(event.target) : event.key === 'Escape') {
                menu.open = false;
            }
        });
    }
    document.addEventListener('click', shut);
    document.addEventListener('keydown', shut);
})();
