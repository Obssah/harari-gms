<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Every text input reaches the app in one canonical form (issue #1048; Q298;
| ASVS 5.0 V1.1.1, V1.3, V2.2): the middleware is global, so it covers the
| citizen pages, the citizen API, both panels and Livewire. A route that
| echoes what it was given shows what an action would read. Synthetic data.
*/

beforeEach(function () {
    $echo = fn (Request $request) => response()->json(['input' => $request->all(), 'query' => $request->query()]);
    Route::post('/cti-echo', $echo);
    Route::post('/livewire-cti/update', $echo);
});

it('cleans a form: controls, bidirectional and invisible characters gone, NFC', function () {
    $this->post('/cti-echo', [
        'body' => "Help\x00 me\u{202E}\u{200B}\x1B[2J\u{0085}",
        'name' => "Jose\u{0301}",
        'story' => "Line one\nLine two\twith a tab",
        'list' => ['a' => ["x\u{2066}y"]],
    ])->assertOk()->assertExactJson([
        'input' => [
            'body' => 'Help me[2J',
            'name' => "Jos\u{00E9}",
            'story' => "Line one\nLine two\twith a tab",
            'list' => ['a' => ['xy']],
        ],
        'query' => [],
    ]);
});

it('cleans the query string and a JSON body, as the citizen API sends', function () {
    $this->postJson("/cti-echo?q=GMS\u{202E}-1", ['comment' => "ok\u{FEFF}\x00", 'score' => 4, 'flag' => true])
        ->assertOk()
        ->assertJsonPath('query.q', 'GMS-1')
        ->assertJsonPath('input.comment', 'ok')
        ->assertJsonPath('input.score', 4)
        ->assertJsonPath('input.flag', true);
});

it('refuses with 400 a value or a key that is not UTF-8, before any action reads it', function () {
    $this->post('/cti-echo', ['body' => "bad \xC3\x28 bytes"])->assertStatus(400);
    $this->post('/cti-echo', ['list' => ['ok', "\xFF"]])->assertStatus(400);
    $this->post('/cti-echo', ["k\xFF" => 'value'])->assertStatus(400);
    $this->get("/cti-echo?q=\xC3\x28")->assertStatus(400);
});

it('leaves a PIN and a password exactly as typed, once they are UTF-8', function () {
    $typed = " pa\u{202E}ss\u{200B}word \u{00A0}e\u{0301} ";

    $this->postJson('/cti-echo', ['pin' => $typed, 'password' => $typed, 'current_password' => $typed, 'note' => $typed])
        ->assertOk()
        ->assertJsonPath('input.pin', $typed)
        ->assertJsonPath('input.password', $typed)
        ->assertJsonPath('input.current_password', $typed)
        ->assertJsonPath('input.note', "password \u{00A0}\u{00E9}");

    $this->post('/cti-echo', ['password' => "\xC3\x28"])->assertStatus(400);
});

it('cleans Livewire updates and call parameters, and leaves its signed snapshot and the passwords alone', function () {
    // Unescaped, as a browser's JSON.stringify would send it: any change breaks its checksum.
    $snapshot = json_encode(['data' => ['x' => "a\u{202E}b", 'y' => "Jose\u{0301}"], 'memo' => [], 'checksum' => 'c'], JSON_UNESCAPED_UNICODE);
    $payload = ['components' => [[
        'snapshot' => $snapshot,
        'updates' => ['data.title' => "Title\u{202E}\x00", 'data.password' => "p\u{202E}w"],
        'calls' => [['method' => 'save', 'params' => ["x\u{200B}y"]]],
    ]]];

    $this->withHeader('X-Livewire', '1')->postJson('/livewire-cti/update', $payload)
        ->assertOk()
        ->assertJsonPath('input.components.0.snapshot', $snapshot)
        ->assertJsonPath('input.components.0.updates', ['data.title' => 'Title', 'data.password' => "p\u{202E}w"])
        ->assertJsonPath('input.components.0.calls.0.params.0', 'xy');
});

it('cleans a field named like a Livewire snapshot anywhere but on the Livewire update route', function () {
    $this->withHeader('X-Livewire', '1')->postJson('/cti-echo', ['components' => [['snapshot' => "a\u{202E}b"]]])
        ->assertOk()
        ->assertJsonPath('input.components.0.snapshot', 'ab');
});
