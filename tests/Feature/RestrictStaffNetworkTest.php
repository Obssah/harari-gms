<?php

use Illuminate\Support\Facades\Log;

/*
| The staff site's network guard (architecture.md §6, step 4).
| Addresses are from the documentation ranges (RFC 5737) and the VPN
| subnet of the examples; nothing real.
*/

const NET_STAFF_VPN = '10.8.0.0/24';
const NET_OUTSIDE = '203.0.113.7';
const NET_EDGE = '192.0.2.10';

beforeEach(function () {
    $this->bootAsSite('staff');
    config(['gms.staff_networks' => [NET_STAFF_VPN]]);
});

it('lets in a staff client from an allowed range', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.8.0.5'])->get('/login')->assertOk();
});

it('refuses a client outside the ranges', function () {
    $this->withServerVariables(['REMOTE_ADDR' => NET_OUTSIDE])->get('/login')->assertForbidden();
});

it('refuses everyone when no range is configured (fail closed)', function () {
    config(['gms.staff_networks' => []]);

    $this->withServerVariables(['REMOTE_ADDR' => '10.8.0.5'])->get('/login')->assertForbidden();
});

it('ignores X-Forwarded-For from a client that is not a trusted proxy', function () {
    $this->withServerVariables(['REMOTE_ADDR' => NET_OUTSIDE])
        ->withHeader('X-Forwarded-For', '10.8.0.5')
        ->get('/login')
        ->assertForbidden();
});

it('believes X-Forwarded-For only from the trusted edge proxy', function () {
    config(['trustedproxy.proxies' => [NET_EDGE]]);

    $this->withServerVariables(['REMOTE_ADDR' => NET_EDGE])
        ->withHeader('X-Forwarded-For', '10.8.0.5')
        ->get('/login')
        ->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => NET_EDGE])
        ->withHeader('X-Forwarded-For', NET_OUTSIDE)
        ->get('/login')
        ->assertForbidden();
});

it('neither logs nor shows the refused address', function () {
    Log::spy();

    $response = $this->withServerVariables(['REMOTE_ADDR' => NET_OUTSIDE])->get('/login')->assertForbidden();

    expect($response->getContent())->not->toContain(NET_OUTSIDE);
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
});

it('never runs on the citizen site', function () {
    $this->bootAsSite('citizen');
    config(['gms.staff_networks' => []]);

    $this->withServerVariables(['REMOTE_ADDR' => NET_OUTSIDE])->get('/am')->assertOk();
});
