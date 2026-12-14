<?php

use App\Http\Controllers\Citizen\TrackedCaseMessages;
use App\Http\Middleware\SendFormOnce;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| A citizen form sent again takes effect once (screens A18-A24, A27b, A30;
| issue #934; Q272): the case page's forms carry a key; the same form with
| the same content sent again goes where the first went and adds nothing.
| New words under an old key, as from the browser's back cache, are a new
| message. Every request runs as gms_citizen. Synthetic cases and texts.
*/

const CFO_PIN = '492107';

const CFO_WORDS = 'Synthetic: has the office looked at my papers yet?';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => CFO_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->receipt = (string) $filed->json('receipt');
    $this->post('/en/track', ['receipt' => $this->receipt, 'pin' => CFO_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

function cfoMessages(): int
{
    DB::statement('RESET ROLE');
    try {
        return (int) DB::scalar("SELECT count(*) FROM messaging.messages WHERE case_id = ? AND author_kind = 'citizen'", [test()->case]);
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** The keys the case page's forms carry, by the form's action. @return array<string, string> */
function cfoKeys(): array
{
    $html = (string) test()->get('/en/track/case')->assertOk()->getContent();
    preg_match_all('#<form [^>]*action="([^"]+)"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="form_key" value="([0-9a-f]{32})">#', $html, $found, PREG_SET_ORDER);

    $keys = [];
    foreach ($found as [, $action, $key]) {
        $keys[$action] = $key;
    }

    return $keys;
}

function cfoSend(string $key, string $words = CFO_WORDS): TestResponse
{
    return test()->post('/en/track/case/'.test()->case.'/message', ['body' => $words, SendFormOnce::FIELD => $key]);
}

it('gives the case page\'s forms a key, a new one each time the page is shown', function () {
    $first = cfoKeys();
    $again = cfoKeys();
    $message = url('/en/track/case/'.$this->case.'/message');

    expect($first)->toHaveKey($message)
        ->toHaveKey(url('/en/track/case/'.$this->case.'/withdraw'))
        ->toHaveKey(url('/en/track/case/'.$this->case.'/data-rights'))
        ->and($again[$message])->not->toBe($first[$message]);
});

it('adds one message when the same form is sent twice, and says it was sent both times', function () {
    $key = cfoKeys()[url('/en/track/case/'.$this->case.'/message')];

    $first = cfoSend($key);
    $flash = session(TrackedCaseMessages::SENT);
    session()->forget(TrackedCaseMessages::SENT);
    $again = cfoSend($key);

    expect(cfoMessages())->toBe(1)
        ->and($again->headers->get('Location'))->toBe($first->headers->get('Location'))
        ->and(session(TrackedCaseMessages::SENT))->toBe($flash)
        ->and($flash)->toBe('message-'.$this->case);
});

it('adds a second message when new words come under the same key', function () {
    $key = cfoKeys()[url('/en/track/case/'.$this->case.'/message')];

    cfoSend($key);
    cfoSend($key, 'Synthetic: and may I bring the papers to the office myself?');

    expect(cfoMessages())->toBe(2);
});

it('works as before for a form without a key', function () {
    $this->post('/en/track/case/'.$this->case.'/message', ['body' => CFO_WORDS])->assertRedirect();
    $this->post('/en/track/case/'.$this->case.'/message', ['body' => CFO_WORDS])->assertRedirect();

    expect(cfoMessages())->toBe(2);
});

it('keeps nothing for a refused form, so that the same form refused again is refused again', function () {
    $key = cfoKeys()[url('/en/track/case/'.$this->case.'/message')];

    cfoSend($key, '')->assertSessionHasErrors('message-'.$this->case);
    cfoSend($key, '')->assertSessionHasErrors('message-'.$this->case);

    expect(cfoMessages())->toBe(0);
});

it('adds nothing while the first form still holds the key, and goes back to the page', function () {
    config(['gms.sent_once_wait_seconds' => 1]);
    $key = cfoKeys()[url('/en/track/case/'.$this->case.'/message')];
    $fingerprint = hash('sha256', json_encode(['body' => CFO_WORDS], JSON_THROW_ON_ERROR));
    $held = Cache::lock('sent-once:lock:form:en/track/case/'.$this->case.'/message:'.$fingerprint.':'.hash('sha256', $key), 60);
    expect($held->get())->toBeTrue();

    try {
        $this->from('/en/track/case')->post('/en/track/case/'.$this->case.'/message', ['body' => CFO_WORDS, SendFormOnce::FIELD => $key])
            ->assertRedirect('/en/track/case');
    } finally {
        $held->release();
    }

    expect(cfoMessages())->toBe(0);
});

it('gives the receipt copy form a key', function () {
    $this->post('/en/file/online', ['mode' => 'anonymous']);
    $this->post('/en/file/online/what', ['description' => 'Synthetic: the road office did not answer.', 'description_language' => 'en']);
    $this->post('/en/file/online/kind', ['category' => '']);
    $this->post('/en/file/online/where', []);
    $html = (string) $this->get('/en/file/online/review')->getContent();
    preg_match('#name="send_key" value="([0-9a-f]{32})"#', $html, $found);
    $this->post('/en/file/online/send', ['pin' => CFO_PIN, 'pin_confirmation' => CFO_PIN, 'consent' => '1', 'send_key' => $found[1]])
        ->assertRedirect('/en/file/online/receipt');

    expect((string) $this->get('/en/file/online/receipt')->getContent())
        ->toMatch('#data-filing="copy-form">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="form_key" value="[0-9a-f]{32}">#');
});
