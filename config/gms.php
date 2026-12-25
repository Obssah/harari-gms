<?php

return [

    /*
    | Which site or process this deployment is (ADR-0020, architecture.md §3).
    | One codebase and one build artefact; the value is set per server.
    |
    | citizen   - the citizen site and /api/v1 (Blade, ADR-0021)
    | staff     - the staff and admin panels (Filament, ADR-0022)
    | worker    - queue workers
    | sender    - the notification sender (queue "notify" only)
    | scheduler - the scheduler
    |
    | There is no default. An HTTP request on a deployment without a valid
    | value fails closed (App\Support\Site::current()).
    */

    'site' => env('GMS_SITE'),

    /*
    | Staff site only: the client address ranges allowed to reach it, as a
    | comma-separated list of CIDRs (the staff VPN subnet and the listed
    | office ranges, architecture.md §6). Empty means nobody (fail closed).
    */

    'staff_networks' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GMS_STAFF_NETWORKS', '')),
    ))),

    /*
    | The key manager adapter (architecture.md §4, §7): "local" in
    | development and tests only. No default: unset, every use fails closed.
    */

    'key_manager' => env('GMS_KEY_MANAGER'),

    /*
    | Worker only: clamd's address for the evidence scan (ADR-0011),
    | unix:///path or tcp://host:port. No default: unset, every scan fails
    | closed and the item stays in quarantine.
    */

    'clamd' => env('GMS_CLAMD'),

    /*
    | Worker only: the qpdf program that makes a PDF's safe copy without its
    | metadata (TM-6.2; Q194, Q197). Not installed, every PDF keeps the
    | original only, behind its warning.
    */

    'qpdf' => env('GMS_QPDF', 'qpdf'),

    /*
    | Worker only: the FFmpeg program that makes the cleaned Ogg/Opus copy of
    | a sound file or voice note (ADR-0038; issue #968). It needs the libopus
    | encoder. Not running, sound items stay pending until it does.
    */

    'ffmpeg' => env('GMS_FFMPEG', 'ffmpeg'),

    /*
    | Sign-in with Fayda through eSignet (DPIA §4.2; citizen site, identified
    | filing only). Off until the issuer, client id and key are set. The
    | private key is a PEM file outside the repository. adapter "fake" is
    | for tests and staging only.
    */

    'fayda' => [
        'adapter' => env('GMS_FAYDA_ADAPTER', 'esignet'),
        'issuer' => env('GMS_FAYDA_ISSUER'),
        'client_id' => env('GMS_FAYDA_CLIENT_ID'),
        'private_key_path' => env('GMS_FAYDA_PRIVATE_KEY_PATH'),
        'acr_values' => env('GMS_FAYDA_ACR_VALUES', 'mosip:idp:acr:generated-code'),
        // Where eSignet sends the citizen back: the app's sign-in link (issue #386).
        'redirect_uri' => env('GMS_FAYDA_REDIRECT_URI'),
        // Where eSignet sends a citizen who signed in on the web site: https://<citizen host>/fayda/return (issue #888; Q259).
        'web_redirect_uri' => env('GMS_FAYDA_WEB_REDIRECT_URI'),
        // After this many failures in a row eSignet is not asked for this many seconds (ASVS V16.5.2; issue #840).
        'breaker_failures' => (int) env('GMS_FAYDA_BREAKER_FAILURES', 5),
        'breaker_seconds' => (int) env('GMS_FAYDA_BREAKER_SECONDS', 60),
    ],

    /*
    | Languages (i18n.md §1, §2, §4.4). Switcher order puts the regional
    | languages first. Amharic is the default until the client chooses (Q03).
    | A hidden language answers at its address but is not offered, listed
    | in hreflang or indexed; Harari stays hidden until its strings are
    | approved. English and the default are never hidden. The native name
    | of Harari awaits the client's confirmation (Q02).
    */

    'locales' => ['har', 'om', 'am', 'en'],

    'default_locale' => env('GMS_DEFAULT_LOCALE', 'am'),

    'hidden_locales' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GMS_HIDDEN_LOCALES', 'har')),
    ))),

    'locale_fallbacks' => [
        'har' => ['har', 'am', 'en'],
        'om' => ['om', 'en'],
        'am' => ['am', 'en'],
        'en' => ['en'],
    ],

    'locale_names' => [
        'har' => 'ሐረሪ',
        'om' => 'Afaan Oromoo',
        'am' => 'አማርኛ',
        'en' => 'English',
    ],

    /*
    | Dates (i18n.md §6). Stored in UTC; shown on the local day of
    | Africa/Addis_Ababa, Ethiopian first with the Gregorian date beside it.
    */

    'timezone' => 'Africa/Addis_Ababa',

    'calendar' => [
        'primary' => 'ethiopian',
        'show_secondary' => true,
    ],

    /*
    | Health checks (issue #102). The queues the workers serve, for the
    | heartbeat and backlog checks, and an optional quota for the
    | application's own files. The ClamAV check runs where GMS_CLAMD is set.
    */

    'health' => [
        'queues' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('GMS_HEALTH_QUEUES', 'default,evidence-scan')),
        ))),
        'storage_quota_mb' => env('GMS_STORAGE_QUOTA_MB'),
    ],

    /*
    | Backstop rate limits for the citizen API (issue #110; ADR-0014;
    | TM-1.2), per route and minute, for all clients together. The edge
    | limits each client; the citizen site never sees client addresses
    | (architecture.md §4.1 rule 8). These stop only a flood the edge let
    | through, before it reaches Argon2id and the database.
    */

    'rate_limits' => [
        'filing_per_minute' => (int) env('GMS_RATE_FILING_PER_MINUTE', 600),
        'receipt_per_minute' => (int) env('GMS_RATE_RECEIPT_PER_MINUTE', 1200),
        'case_per_minute' => (int) env('GMS_RATE_CASE_PER_MINUTE', 1200),
        // The public check of a letter's code (issue #276).
        'letter_check_per_minute' => (int) env('GMS_RATE_LETTER_CHECK_PER_MINUTE', 600),
        // Phone OTP sign-in and the citizen's sign-ins (issue #376); each number has its own limits too.
        'sign_in_per_minute' => (int) env('GMS_RATE_SIGN_IN_PER_MINUTE', 600),
        // Fresh proof-of-work challenges (issue #390).
        'challenge_per_minute' => (int) env('GMS_RATE_CHALLENGE_PER_MINUTE', 1200),
        // The citizen displays of the walk-in desks (issue #623): each polls every 3 seconds.
        'desk_display_per_minute' => (int) env('GMS_RATE_DESK_DISPLAY_PER_MINUTE', 1200),
        // Case searches by one staff member on the C04 page (threat model §8; issue #739; Q204).
        'staff_search_per_minute' => (int) env('GMS_RATE_STAFF_SEARCH_PER_MINUTE', 60),
        // CSP violation reports, per site (issue #838).
        'csp_reports_per_minute' => (int) env('GMS_RATE_CSP_REPORTS_PER_MINUTE', 120),
        // The SMS aggregator's webhook (ADR-0036 part a), for all its calls together.
        'sms_inbound_per_minute' => (int) env('GMS_RATE_SMS_INBOUND_PER_MINUTE', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Built-in page texts (issue #1116; Q301)
    |--------------------------------------------------------------------------
    |
    | The citizen site's own pages (your rights, privacy, help and the
    | others) show the English text that ships with the code until staff
    | approve their own version, which then replaces it. False shows only
    | what staff approved.
    */

    'built_in_pages' => (bool) env('GMS_BUILT_IN_PAGES', true),

    /*
    | Adaptive proof-of-work on the citizen API (issue #390; ADR-0014; Q154).
    | mode: off, adaptive (on when a route's requests this minute go above
    | threshold_per_minute, or the edge sends X-Gms-Challenge: required) or
    | always; any other value acts as always. maxnumber sets the difficulty:
    | a low-end phone must solve it in under 2 s. A challenge ends after
    | ttl_minutes and is used once.
    */

    'proof_of_work' => [
        'mode' => env('GMS_PROOF_OF_WORK_MODE', 'adaptive'),
        'threshold_per_minute' => (int) env('GMS_PROOF_OF_WORK_THRESHOLD_PER_MINUTE', 120),
        'maxnumber' => (int) env('GMS_PROOF_OF_WORK_MAXNUMBER', 50000),
        'ttl_minutes' => (int) env('GMS_PROOF_OF_WORK_TTL_MINUTES', 10),
    ],

    /*
    | The notice sender (issue #148; notifications.md §7). The channels this
    | deployment sends, as a comma-separated list (sms, email; none by
    | default), and the gateway for each: "mail" for email through the
    | mailer, "fake" for tests and staging only. SMS has no real gateway
    | until the aggregator is chosen (Q13). A channel without a gateway
    | fails closed: nothing is claimed and no contact is read. The citizen
    | site's host name goes into the generic notice text.
    */

    'notice_channels' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GMS_NOTICE_CHANNELS', '')),
    ))),

    'notice_gateways' => [
        'sms' => env('GMS_SMS_GATEWAY'),
        'email' => env('GMS_EMAIL_GATEWAY'),
    ],

    /*
    | Text messages coming in to the short code (ADR-0036 part a): the
    | aggregator's webhook at /api/v1/sms/inbound. The gateway is none by
    | default, and the webhook then answers 404 whatever the D13 flag
    | channel.sms_inbound says; "fake" is for tests and staging only. The
    | secret is the fake aggregator's signing secret; a real adapter will
    | name its own. No real gateway until the aggregator is chosen (Q13).
    */

    'sms_inbound' => [
        'gateway' => env('GMS_SMS_INBOUND_GATEWAY'),
        'secret' => (string) env('GMS_SMS_INBOUND_SECRET', ''),
        // The largest webhook body taken, in bytes; a larger one is refused unread.
        'max_body_bytes' => (int) env('GMS_SMS_INBOUND_MAX_BODY_BYTES', 16384),
    ],

    'citizen_host' => (string) env('GMS_CITIZEN_HOST', ''),

    /*
    | The staff site's address, on the sender, for the link in a new staff
    | account's invitation (ADR-0033; Q225): https://<staff host>, no path.
    | Empty by default: the sender then sends no invitation.
    */

    'staff_url' => (string) env('GMS_STAFF_URL', ''),

    /*
    | The egress forward proxy's hostname allow-list (architecture §6;
    | hosting annex §7), copied here so the system health page (D18; Q106)
    | flags an outside destination that the proxy would refuse. The proxy
    | itself enforces the list; this copy only reports.
    */

    'egress_allowed_hosts' => array_values(array_filter(array_map(
        'strtolower',
        array_map('trim', explode(',', (string) env('GMS_EGRESS_ALLOWED_HOSTS', ''))),
    ))),

    /*
    | The staff case search's own statement timeout, in milliseconds,
    | shorter than the one gms_staff has for every statement
    | (database/sql/roles.sql; threat model §8; issue #739; Q204).
    */

    'search' => [
        'timeout_ms' => (int) env('GMS_SEARCH_TIMEOUT_MS', 5000),
    ],

    /*
    | How long a repeat of a filing waits, in seconds, for the first try with
    | the same key to be filed, before it is told to send again (the web
    | send form and the API's Idempotency-Key; issues #930, #932; Q270, Q271).
    */

    'sent_once_wait_seconds' => (int) env('GMS_SENT_ONCE_WAIT_SECONDS', 20),

    /*
    | Staging only: the "Test site" banner on every citizen and staff page
    | (ADR-0040). On unless set to false; obssa turned it off on the cPanel
    | staging (ADR-0041). Production never shows it, whatever this says.
    */

    'test_banner' => (bool) env('GMS_TEST_BANNER', true),

    /*
    | Staging only: the "Demo sign-in" buttons on the staff sign-in page, one
    | per demo account that `php artisan gms:demo-staff` made (ADR-0048). Off
    | unless set to true in the staff site's settings. A production
    | installation never offers them, whatever this says.
    */

    'demo_sign_in' => (bool) env('GMS_DEMO_SIGN_IN', false),

];
