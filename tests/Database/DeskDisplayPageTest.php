<?php

use App\Actions\Citizen\CitizenDeskDisplay;
use App\Support\Crypto\DisplayCode;
use App\Support\Crypto\DisplaySeal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
| The citizen display of a walk-in desk on the citizen site, part c (C14;
| ADR-0030, proposed; issue #623; Q184): the page, enrolment and taking a
| sealed receipt. The display's key pair is made here with OpenSSL, as its
| browser would make it. Synthetic offices, staff and complaints only.
*/

beforeEach(function () {
    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    $this->admin = $this->staff('Admin Dsp');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DSP-A', 'Synthetic desk office') RETURNING id");
    $this->point = (string) DB::scalar("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{1,2,3,4,5}', '08:30', '17:00') RETURNING id", [$office]);
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the test superuser, then goes back to gms_citizen. */
function dspOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A display registered for the walk-in point and waiting for its code; returns the code. */
function dspRegister(string $name = 'Desk 1, left'): string
{
    $code = DisplayCode::make();
    dspOwner(fn () => DB::insert(
        "INSERT INTO intake.desk_displays (walk_in_point_id, name, registered_by, code_sha256, code_expires_at)
         VALUES (?, ?, ?, decode(?, 'hex'), clock_timestamp() + interval '10 minutes')",
        [test()->point, $name, test()->admin, bin2hex(DisplayCode::hash($code))],
    ));

    return $code;
}

/** @return array{key: OpenSSLAsymmetricKey, public: string} a P-256 key pair, as the display's browser makes one */
function dspKeyPair(): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) {
        throw new RuntimeException('No key pair.');
    }

    return ['key' => $key, 'public' => DisplaySeal::point($key)];
}

function dspEnrol(string $code, string $public, array $headers = []): TestResponse
{
    return test()->postJson('/desk-display/enrol', ['code' => $code, 'public_key' => base64_encode($public)], $headers);
}

/** Polls for a receipt as the display does, with its cookie when it has one. */
function dspPoll(?string $token): TestResponse
{
    $request = test()->withCredentials();
    if ($token !== null) {
        $request = $request->withCookie(CitizenDeskDisplay::COOKIE, $token);
    }

    return $request->postJson('/desk-display/receipt');
}

/** Files a case as a citizen, then seals $receipt to the display as the desk would. Returns the case id. */
function dspSeal(string $displayId, string $public, string $receipt): string
{
    $case = (string) test()->postJson('/api/v1/cases', [
        'description' => 'Synthetic complaint taken at the desk: the display shows the receipt.',
        'description_language' => 'am',
        'pin' => '492107',
    ])->assertCreated()->json('case_id');

    // The receipt's texts follow the case's language.
    dspOwner(fn () => DB::update("UPDATE cases.cases SET locale = 'om' WHERE id = ?", [$case]));

    $id = (string) Str::uuid7();
    $sealed = app(DisplaySeal::class)->seal($public, $displayId, $id, $receipt);
    dspOwner(fn () => DB::insert(
        // One clock reading for both times: the table checks expires_at = sealed_at + 10 minutes exactly.
        "INSERT INTO intake.display_receipts (id, case_id, display_id, ephemeral_key, nonce, ciphertext, sealed_by, sealed_at, expires_at)
         SELECT ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), ?, t, t + interval '10 minutes' FROM clock_timestamp() AS t",
        [$id, $case, $displayId, bin2hex($sealed['ephemeral_key']), bin2hex($sealed['nonce']), bin2hex($sealed['ciphertext']), test()->admin],
    ));

    return $case;
}

it('shows the set-up form to a display that is not enrolled, in the page language', function () {
    $this->get('/en/desk-display')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('data-enrolled="0"', false)
        ->assertSee(__('desk_display.enrol.intro', [], 'en'))
        ->assertSee('/desk-display/enrol')
        ->assertSee('desk-display.js')
        ->assertDontSee('data-display-name', false);

    $this->get('/am/desk-display')->assertOk()->assertSee(__('desk_display.title', [], 'am'));
});

it('enrols a display once with its code and key, sets an HttpOnly cookie, and keeps only hashes', function () {
    $code = dspRegister();
    $pair = dspKeyPair();

    $response = dspEnrol(strtolower($code), $pair['public'])
        ->assertCreated()
        ->assertExactJson(['name' => 'Desk 1, left'])
        ->assertHeader('Cache-Control', 'no-store, private');
    $cookie = $response->getCookie(CitizenDeskDisplay::COOKIE);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('strict')
        ->and($cookie->getPath())->toBe('/');
    $token = (string) $cookie->getValue();
    expect($token)->toMatch('/^[0-9a-f]{64}$/');

    $row = dspOwner(fn () => DB::selectOne(
        "SELECT encode(public_key, 'hex') AS public_key, encode(token_sha256, 'hex') AS token_sha256, code_sha256 IS NULL AS spent FROM intake.desk_displays",
    ));
    expect($row->public_key)->toBe(bin2hex($pair['public']))
        ->and($row->token_sha256)->toBe(hash('sha256', $token))
        ->and($row->spent)->toBeTrue();

    // The code works once.
    dspEnrol($code, dspKeyPair()['public'])->assertUnprocessable()->assertExactJson(['message' => __('desk_display.enrol.failed')]);

    // The page now knows the display by its cookie.
    $this->withCookie(CitizenDeskDisplay::COOKIE, $token)->get('/en/desk-display')
        ->assertOk()->assertSee('data-enrolled="1"', false)->assertSee(__('desk_display.name', ['name' => 'Desk 1, left'], 'en'));
});

it('refuses a wrong code, a key that is not a P-256 point, and a request from another site', function () {
    $code = dspRegister();
    $pair = dspKeyPair();

    dspEnrol('AAAA-BBBB-CCCC', $pair['public'])->assertUnprocessable();
    dspEnrol('not a code', $pair['public'])->assertUnprocessable();
    dspEnrol($code, "\x04".str_repeat("\x01", 64))->assertUnprocessable();
    dspEnrol($code, substr($pair['public'], 0, 33))->assertUnprocessable();
    test()->postJson('/desk-display/enrol', ['code' => $code, 'public_key' => 'not base64!'])->assertUnprocessable();
    dspEnrol($code, $pair['public'], ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();

    // None of these spent the code.
    dspEnrol($code, $pair['public'])->assertCreated();
});

it('hands the display its sealed receipt once, which only its key opens', function () {
    $pair = dspKeyPair();
    $token = (string) dspEnrol(dspRegister(), $pair['public'])->getCookie(CitizenDeskDisplay::COOKIE)?->getValue();
    $display = dspOwner(fn () => (string) DB::scalar('SELECT id FROM intake.desk_displays'));

    dspPoll($token)
        ->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');

    dspSeal($display, $pair['public'], '{"receipt":"7KQ2-M9XD-4TPA-HW3C"}');
    $taken = dspPoll($token)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();

    expect(array_keys($taken))->toBe(['id', 'display_id', 'ephemeral_key', 'nonce', 'ciphertext', 'locale'])
        ->and($taken['display_id'])->toBe($display)
        ->and($taken['locale'])->toBe('om');

    $ephemeral = base64_decode($taken['ephemeral_key'], true);
    $secret = openssl_pkey_derive(openssl_pkey_get_public(DisplaySeal::pem((string) $ephemeral)), $pair['key'], 32);
    $key = hash_hkdf('sha256', (string) $secret, 32, DisplaySeal::info($display, $taken['id']), (string) $ephemeral);
    $sealed = (string) base64_decode($taken['ciphertext'], true);
    $open = openssl_decrypt(substr($sealed, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, (string) base64_decode($taken['nonce'], true), substr($sealed, -16), $taken['id']);
    expect($open)->toBe('{"receipt":"7KQ2-M9XD-4TPA-HW3C"}');

    // Taken once: it is wiped as it is handed over.
    dspPoll($token)->assertNoContent();
    expect(dspOwner(fn () => DB::scalar('SELECT ciphertext IS NULL AND taken_at IS NOT NULL FROM intake.display_receipts')))->toBeTrue();
});

it('hands a receipt over only on a POST: a GET is refused and takes nothing (ASVS V3.5, #763)', function () {
    $pair = dspKeyPair();
    $token = (string) dspEnrol(dspRegister(), $pair['public'])->getCookie(CitizenDeskDisplay::COOKIE)?->getValue();
    $display = dspOwner(fn () => (string) DB::scalar('SELECT id FROM intake.desk_displays'));
    dspSeal($display, $pair['public'], '{"receipt":"7KQ2-M9XD-4TPA-HW3C"}');

    $this->withCredentials()->withCookie(CitizenDeskDisplay::COOKIE, $token)->getJson('/desk-display/receipt')->assertMethodNotAllowed();
    expect(dspOwner(fn () => DB::scalar('SELECT taken_at IS NULL AND ciphertext IS NOT NULL FROM intake.display_receipts')))->toBeTrue();

    dspPoll($token)->assertOk();
});

it('gives a display that is not enrolled, or was retired, nothing, and clears its cookie', function () {
    dspPoll(null)->assertUnauthorized()->assertExactJson(['enrolled' => false]);
    dspPoll(str_repeat('ab', 32))->assertUnauthorized();
    dspPoll('not-a-token')->assertUnauthorized();

    $pair = dspKeyPair();
    $token = (string) dspEnrol(dspRegister(), $pair['public'])->getCookie(CitizenDeskDisplay::COOKIE)?->getValue();
    $display = dspOwner(fn () => (string) DB::scalar('SELECT id FROM intake.desk_displays'));
    dspSeal($display, $pair['public'], '{"receipt":"7KQ2-M9XD-4TPA-HW3C"}');
    dspOwner(function () use ($display): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::update('UPDATE intake.desk_displays SET token_sha256 = NULL, retired_by = ?, retired_at = clock_timestamp() WHERE id = ?', [test()->admin, $display]);
        DB::statement('SET LOCAL session_replication_role = origin');
    });

    $response = dspPoll($token)->assertUnauthorized();
    expect($response->getCookie(CitizenDeskDisplay::COOKIE)?->getExpiresTime())->toBeLessThan(time());
    $this->withCookie(CitizenDeskDisplay::COOKIE, $token)->get('/en/desk-display')->assertOk()->assertSee('data-enrolled="0"', false);

    // The receipt it can no longer take is still sealed, not handed to anyone.
    expect(dspOwner(fn () => DB::scalar('SELECT taken_at IS NULL FROM intake.display_receipts')))->toBeTrue();
});

it('marks the display seen on each visit, once a day', function () {
    $pair = dspKeyPair();
    $token = (string) dspEnrol(dspRegister(), $pair['public'])->getCookie(CitizenDeskDisplay::COOKIE)?->getValue();
    dspOwner(function (): void {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::update('UPDATE intake.desk_displays SET last_seen_on = last_seen_on - 5');
        DB::statement('SET LOCAL session_replication_role = origin');
    });

    dspPoll($token)->assertNoContent();

    expect(dspOwner(fn () => DB::scalar("SELECT last_seen_on = (clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date FROM intake.desk_displays")))->toBeTrue();
});
