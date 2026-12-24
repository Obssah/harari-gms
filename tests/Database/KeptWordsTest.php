<?php

use App\Http\Controllers\Citizen\FilingWizard;
use App\Http\Support\KeptWords;
use Illuminate\Support\Facades\DB;

/*
| Words are not lost when the citizen's time on the site ends (A29 "no
| time-outs that lose data"; issue #902; Q266): a filing step posted after
| the draft ended with the session, or a case form posted after the
| receipt's time to view ran out, gives back the typed words once, on the
| page the citizen lands on, to copy. Nothing is sent or stored.
| Synthetic cases and texts only.
*/

const KPW_PIN = '583016';

const KPW_WORDS = 'Synthetic: the woreda office has not answered my letter for two months.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** The case's messages as stored. */
function kpwMessages(string $case): int
{
    DB::statement('RESET ROLE');
    $count = (int) DB::scalar('SELECT count(*) FROM messaging.messages WHERE case_id = ?', [$case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $count;
}

it('starts a new draft with the description when the old one ended with the session: what happened is the first step (ADR-0042)', function () {
    // Nothing in the session: the draft is gone. The first step needs none, so the words are kept where they belong.
    $this->post('/en/file/online/what', ['description' => KPW_WORDS, 'description_language' => 'en'])
        ->assertRedirect('/en/file/online/kind');

    expect(session(FilingWizard::DRAFT))->toMatchArray(['description' => KPW_WORDS, 'description_language' => 'en'])
        ->and(session(KeptWords::SESSION))->toBeNull();
    $this->get('/en/file/online/kind')->assertOk()->assertDontSee('data-kept="words"', escape: false);
});

it('gives back typed answers, not choices, when the draft ended before the questions were sent', function () {
    $this->post('/en/file/online/questions', ['answers' => ['service' => 'tap', 'who' => 'Synthetic: three households.']])
        ->assertRedirect('/en/file/online/what');
    expect(session(FilingWizard::DRAFT))->toBeNull();

    $this->get('/en/file/online/what')->assertOk()
        ->assertSee('data-kept="words"', escape: false)
        ->assertSee(__('site.error.kept.title', [], 'en'))
        ->assertSee('<textarea id="kept-1" rows="6" readonly>Synthetic: three households.</textarea>', escape: false)
        ->assertDontSee('>tap</textarea>', escape: false);

    // Shown once: gone on the next page, and never in the draft.
    $this->get('/en/file/online/what')->assertOk()->assertDontSee('data-kept="words"', escape: false);
    expect(session(KeptWords::SESSION))->toBeNull()
        ->and(session(FilingWizard::DRAFT))->toBeNull();
});

it('gives nothing back on a step whose draft is there', function () {
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    $this->post('/en/file/online/what', ['description' => KPW_WORDS, 'description_language' => 'en'])
        ->assertRedirect('/en/file/online/kind');

    $this->get('/en/file/online/kind')->assertOk()->assertDontSee('data-kept="words"', escape: false);
    expect(session(KeptWords::SESSION))->toBeNull();
});

it('gives back a message written after the receipt\'s time to view ran out, and sends nothing', function () {
    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => KPW_PIN,
    ])->assertCreated();
    $case = (string) $filed->json('case_id');
    $this->flushHeaders();
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => KPW_PIN])->assertRedirect('/en/track/case');

    $this->travel(16)->minutes();
    $this->post('/en/track/case/'.$case.'/message', ['body' => KPW_WORDS])->assertRedirect('/en/track/case');
    // The case page sends the filer on to the track form, with the words.
    $this->get('/en/track/case')->assertRedirect('/en/track');

    $this->get('/en/track')->assertOk()
        ->assertSee(__('track.ended', [], 'en'))
        ->assertSee('data-kept="words"', escape: false)
        ->assertSee(e(KPW_WORDS), escape: false)
        ->assertDontSee(KPW_PIN);
    $this->travelBack();

    expect(kpwMessages($case))->toBe(0);
});
