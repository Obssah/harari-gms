<?php

use App\Http\Controllers\Citizen\FilingWizard;
use App\Http\Controllers\Citizen\OpenTrackedReceipt;
use App\Http\Support\SentOnce;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| A grievance sent twice is filed once (screen A14 "retries never
| duplicate"; issue #930; Q270). The review page gives its send form a key;
| a repeat of the form, because the answer to the first one was lost on the
| way, gets the same receipt back instead of a second case. Every request
| runs as gms_citizen; the case rows are read back as the owner. Synthetic
| texts only.
*/

const SND_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

function sndCases(): int
{
    DB::statement('RESET ROLE');
    try {
        return (int) DB::scalar('SELECT count(*) FROM cases.cases');
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Fills the steps up to the check and opens the last step; returns the key its form carries. */
function sndReview(): string
{
    test()->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => 'Synthetic: the water office did not answer my letter.', 'description_language' => 'om'])
        ->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    test()->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    test()->get('/en/file/online/review')->assertOk();
    $html = (string) test()->get('/en/file/online/pin')->assertOk()->getContent();

    expect(preg_match('#<input type="hidden" name="send_key" value="([0-9a-f]{32})">#', $html, $found))->toBe(1);

    return $found[1];
}

/** @param array<string, string> $extra */
function sndSend(string $key, array $extra = []): TestResponse
{
    return test()->post('/en/file/online/send', $extra + ['pin' => SND_PIN, 'pin_confirmation' => SND_PIN, 'consent' => '1', 'send_key' => $key]);
}

it('gives the send form one key that stays the same while the check and the last step are opened again', function () {
    $key = sndReview();
    $this->get('/en/file/online/review')->assertOk();
    $again = (string) $this->get('/en/file/online/pin')->getContent();

    expect($again)->toContain('name="send_key" value="'.$key.'"')
        ->and(session(FilingWizard::DRAFT)['send_key'])->toBe($key);
});

it('files once when the same form comes again from the old session, and shows the same receipt', function () {
    $key = sndReview();
    $draft = session(FilingWizard::DRAFT);
    $before = sndCases();

    sndSend($key)->assertRedirect('/en/file/online/receipt');
    $filed = session(FilingWizard::FILED);
    $tracked = session(OpenTrackedReceipt::SESSION);

    // The answer was lost: the browser sends the same form with the cookie of the session that still holds the draft.
    session()->forget([FilingWizard::FILED, OpenTrackedReceipt::SESSION]);
    session()->put(FilingWizard::DRAFT, $draft);
    sndSend($key)->assertRedirect('/en/file/online/receipt');

    expect(sndCases())->toBe($before + 1)
        ->and(session(FilingWizard::FILED))->toBe($filed)
        ->and(session(OpenTrackedReceipt::SESSION))->toBe($tracked)
        ->and(session(FilingWizard::DRAFT))->toBeNull();
    $this->get('/en/file/online/receipt')->assertOk()->assertSee($filed['receipt']);
});

it('gives the same receipt to a repeat that comes with no session at all, and only with the same PIN', function () {
    $key = sndReview();
    sndSend($key)->assertRedirect('/en/file/online/receipt');
    $filed = session(FilingWizard::FILED);
    $count = sndCases();

    session()->flush();
    sndSend($key, ['pin' => '730581', 'pin_confirmation' => '730581'])->assertRedirect('/en/file/online/pin')
        ->assertSessionHasErrors(['pin' => __('filing.review.page_old')]);
    expect(session(FilingWizard::FILED))->toBeNull();

    session()->flush();
    sndSend($key)->assertRedirect('/en/file/online/receipt');
    expect(session(FilingWizard::FILED))->toBe($filed)
        ->and(sndCases())->toBe($count);
});

it('files nothing from a form without the last step\'s key', function (?string $key) {
    sndReview();
    $before = sndCases();

    $this->post('/en/file/online/send', ['pin' => SND_PIN, 'pin_confirmation' => SND_PIN, 'consent' => '1'] + ($key === null ? [] : ['send_key' => $key]))
        ->assertRedirect('/en/file/online/pin')
        ->assertSessionHasErrors(['pin' => __('filing.review.page_old')]);

    expect(sndCases())->toBe($before)
        ->and(session(FilingWizard::DRAFT))->toHaveKey('description');
})->with([
    'no key' => [null],
    'another key' => [str_repeat('ab', 16)],
    'not a key' => ['<script>'],
]);

it('keeps what a repeat gets back encrypted, and not the PIN', function () {
    $key = sndReview();
    sndSend($key)->assertRedirect('/en/file/online/receipt');
    $receipt = session(FilingWizard::FILED)['receipt'];

    $stored = Cache::get('sent-once:done:citizen-filing:'.hash('sha256', $key));
    expect($stored)->toBeString()
        ->and($stored)->not->toContain($receipt)
        ->and($stored)->not->toContain(SND_PIN)
        ->and(SentOnce::earlier('citizen-filing', $key))->toHaveKeys(['filed', 'tracked', 'pin'])
        ->and(SentOnce::earlier('citizen-filing', $key)['pin'])->not->toContain(SND_PIN);
});

it('runs the first request once and gives later ones what it kept', function () {
    $key = SentOnce::key();
    $runs = 0;
    $first = function () use (&$runs): array {
        $runs++;

        return ['first', ['n' => $runs]];
    };

    expect(SentOnce::run('snd', $key, 60, 1, $first, fn (array $kept): string => 'again '.$kept['n'], fn (): string => 'busy'))->toBe('first')
        ->and(SentOnce::run('snd', $key, 60, 1, $first, fn (array $kept): string => 'again '.$kept['n'], fn (): string => 'busy'))->toBe('again 1')
        ->and($runs)->toBe(1);
});

it('runs again when the first request kept nothing, and says busy while the first still runs', function () {
    $key = SentOnce::key();
    $runs = 0;
    $failing = function () use (&$runs): array {
        $runs++;

        return ['refused', null];
    };

    SentOnce::run('snd', $key, 60, 1, $failing, fn (): string => 'again', fn (): string => 'busy');
    SentOnce::run('snd', $key, 60, 1, $failing, fn (): string => 'again', fn (): string => 'busy');
    expect($runs)->toBe(2);

    $held = Cache::lock('sent-once:lock:snd:'.hash('sha256', $key), 10);
    expect($held->get())->toBeTrue();
    try {
        expect(SentOnce::run('snd', $key, 60, 1, $failing, fn (): string => 'again', fn (): string => 'busy'))->toBe('busy')
            ->and($runs)->toBe(2);
    } finally {
        $held->release();
    }
});

it('takes only a key of 32 hex characters', function () {
    expect(SentOnce::valid(SentOnce::key()))->toBeTrue()
        ->and(SentOnce::valid(str_repeat('A', 32)))->toBeFalse()
        ->and(SentOnce::valid(str_repeat('a', 31)))->toBeFalse()
        ->and(SentOnce::valid(null))->toBeFalse()
        ->and(SentOnce::valid(['a']))->toBeFalse();
});
