<?php

use App\Actions\Citizen\ProofOfWork;
use App\Domain\Cases\CaseState;
use App\Domain\Cases\PublicStage;
use App\Domain\Intake\ReceiptCode;
use App\Http\Controllers\Citizen\OpenTrackedReceipt;
use App\Support\Assets;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Illuminate\Support\Facades\DB;

/*
| Tracking a grievance on the citizen site (screens A16, A16b, A17; issue
| #846; Q238): the receipt and PIN form, the case view from the proofs in
| the session, the lockout and the "Leave now" button. Synthetic cases only.
*/

const TRP_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** A filed case: its receipt code and reference. @return array{receipt: string, reference: string} */
function trpFile(): array
{
    $filed = test()->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TRP_PIN,
    ])->assertCreated();

    $reference = (string) DB::scalar('SELECT reference FROM citizen.case_view(?, ?)', [$filed->json('case_id'), $filed->json('proof')]);

    return ['receipt' => (string) $filed->json('receipt'), 'reference' => $reference];
}

/** A solved proof-of-work challenge, as the page's script sends it. */
function trpSolved(): string
{
    $challenge = app(ProofOfWork::class)->challenge();
    for ($n = 0; $n <= $challenge['maxnumber']; $n++) {
        if (hash('sha256', $challenge['salt'].$n) === $challenge['challenge']) {
            return base64_encode(json_encode([...$challenge, 'number' => $n], JSON_THROW_ON_ERROR));
        }
    }

    throw new RuntimeException('No solution.');
}

it('asks for the receipt code and PIN, with no script and nothing cached', function () {
    $html = (string) $this->get('/en/track')->assertOk()
        ->assertHeader('Pragma', 'no-cache')
        ->getContent();

    expect($html)->toContain('<form class="form" method="post" action="'.url('/en/track').'"')
        ->and($html)->toContain('name="_token"')
        ->and($html)->toContain('<input id="receipt" name="receipt" type="text"')
        ->and($html)->toContain('<input id="pin" name="pin" type="password"')
        ->and($html)->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#')
        ->and($html)->not->toContain('name="altcha"');
});

it('draws a picture above the track form, hidden from screen readers (ADR-0044)', function () {
    $html = (string) $this->get('/am/track')->assertOk()->getContent();

    expect($html)->toContain('<span class="card-art"><svg class="spot" viewBox="0 0 120 96" width="120" height="96" aria-hidden="true" focusable="false">')
        ->and($html)->not->toMatch('/\sstyle="/');
});

it('opens the case with the right PIN and shows its stage, never the receipt or the PIN', function () {
    $filed = trpFile();

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track/case');

    expect(session(OpenTrackedReceipt::SESSION)['proofs'])->toHaveCount(1);

    $html = (string) $this->get('/en/track/case')->assertOk()
        ->assertHeader('Pragma', 'no-cache')
        ->assertSee(__('track.reference', ['reference' => $filed['reference']], 'en'))
        ->assertSee(__('track.stage.received', [], 'en'))
        ->assertSee(__('track.leave', [], 'en'))
        ->assertDontSee(__('api.receipt.failed_since_open', [], 'en'))
        ->getContent();

    expect($html)->not->toContain($filed['receipt'])
        ->and($html)->not->toContain(TRP_PIN)
        ->and($html)->toContain('data-stage="received"');
});

it('shows the case in the page language, the stage date in the citizen calendar', function () {
    $filed = trpFile();

    $this->post('/am/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/am/track/case');

    $this->get('/am/track/case')->assertOk()
        ->assertSee('<html lang="am">', escape: false)
        ->assertSee(__('track.stage.received', [], 'am'))
        ->assertSee(__('track.stage_since', ['date' => app(LetterComposer::class)->day(now(EthiopianCalendar::timezone())->format('Y-m-d'), 'am')], 'am'));
});

it('gives an unknown receipt and a wrong PIN the same answer, and puts neither back in the form', function () {
    $filed = trpFile();

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => '000999'])->assertRedirect('/en/track');
    $wrongPin = (string) $this->get('/en/track')->assertOk()->getContent();

    $this->post('/en/track', ['receipt' => ReceiptCode::generate()->display(), 'pin' => TRP_PIN])->assertRedirect('/en/track');
    $unknown = (string) $this->get('/en/track')->assertOk()->getContent();

    foreach ([$wrongPin, $unknown] as $html) {
        expect($html)->toContain(e(__('api.receipt.refused', [], 'en')))
            ->and($html)->not->toContain($filed['receipt'])
            ->and($html)->not->toContain('value="'.TRP_PIN.'"');
    }
    expect(session(OpenTrackedReceipt::SESSION))->toBeNull();
});

it('tells the filer when a wrong PIN was tried since they last opened the receipt', function () {
    $filed = trpFile();

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => '000999']);
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track/case');

    $this->get('/en/track/case')->assertOk()->assertSee(__('api.receipt.failed_since_open', [], 'en'));
});

it('locks the receipt after too many wrong PINs and says when to try again (A16b)', function () {
    $filed = trpFile();

    for ($i = 0; $i < 5; $i++) {
        $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => '000999']);
    }
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track');

    // The time the API's locked_until gives, read as the owner (#922).
    DB::statement('RESET ROLE');
    $until = DB::scalar('SELECT locked_until FROM identity.receipts WHERE locked_until IS NOT NULL ORDER BY locked_until DESC LIMIT 1');
    DB::statement('SET LOCAL ROLE gms_citizen');
    $at = app(EthiopianCalendar::class)->format(new DateTimeImmutable((string) $until), 'en', true);
    $this->get('/en/track')->assertOk()->assertSee(__('track.locked_until', ['at' => $at], 'en'));
    expect(session(OpenTrackedReceipt::SESSION))->toBeNull();
});

it('refuses a mistyped receipt before any lookup', function () {
    $filed = trpFile();
    $mistyped = substr($filed['receipt'], 0, -1).(str_ends_with($filed['receipt'], 'A') ? 'B' : 'A');

    $this->post('/en/track', ['receipt' => $mistyped, 'pin' => TRP_PIN])->assertRedirect('/en/track');
    $this->get('/en/track')->assertSee(__('api.receipt.mistyped', [], 'en'));
});

it('sends the filer back to the form once the proofs end, or with none at all', function () {
    $this->get('/en/track/case')->assertRedirect('/en/track');
    $this->get('/en/track')->assertSee(__('track.ended', [], 'en'));

    $filed = trpFile();
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN]);
    $this->travel(16)->minutes();

    $this->get('/en/track/case')->assertRedirect('/en/track');
    expect(session(OpenTrackedReceipt::SESSION))->toBeNull();
});

it('ends the session at once with "Leave now" and goes to the home page', function () {
    $filed = trpFile();
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN]);
    expect($this->get('/en/track/case')->assertOk()->headers->has('Clear-Site-Data'))->toBeFalse();

    $this->post('/en/track/leave')->assertRedirect('/en')
        ->assertHeader('Clear-Site-Data', '"cache"');

    expect(session(OpenTrackedReceipt::SESSION))->toBeNull();
    $this->get('/en/track/case')->assertRedirect('/en/track');
});

it('asks for the proof-of-work check while it is on, then opens with a solved one', function () {
    $filed = trpFile();
    config(['gms.proof_of_work.mode' => 'on', 'gms.proof_of_work.maxnumber' => 200]);

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track');
    $html = (string) $this->get('/en/track')->assertOk()
        ->assertSee(__('track.check_needed', [], 'en'))
        ->getContent();
    expect($html)->toContain('data-proof-of-work="'.url('api/v1/challenge').'"')
        ->and($html)->toContain('<input type="hidden" name="altcha" value="">')
        ->and($html)->toMatch('#<script src="'.preg_quote(Assets::url('js/proof-of-work.js'), '#').'" nonce="[A-Za-z0-9]+" defer></script>#');

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN, 'altcha' => 'not-a-solution'])->assertRedirect('/en/track');
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN, 'altcha' => trpSolved()])->assertRedirect('/en/track/case');
});

it('links the home page task to the track form', function () {
    $this->get('/en')->assertOk()
        ->assertSee('<a href="'.url('/en/track').'">'.e(__('home.track', [], 'en')).'</a>', escape: false);
});

it('shows each public stage with its sub-note and closure reason in all four languages (domain model 1.5, rule 6)', function () {
    config(['gms.hidden_locales' => []]);
    $filed = trpFile();
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track/case');
    DB::statement('RESET ROLE');
    $case = (string) DB::scalar('SELECT id FROM cases.cases WHERE reference = ?', [$filed['reference']]);

    // Every row of the §1.5 table but a merged case, which shows its primary case.
    $rows = ['registered', 'triage', 'assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'resolved', 'appeal',
        'closed resolved', 'closed appeal_dismissed', 'closed redirected', 'closed not_accepted', 'closed withdrawn', 'closed no_response'];
    $text = fn (string $html, string $pattern): ?string => preg_match($pattern, $html, $m) === 1 ? html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5) : null;

    $seen = [];
    foreach ($rows as $row) {
        [$state, $reason] = array_pad(explode(' ', $row), 2, null);
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update('UPDATE cases.cases SET state = ?, closure_reason = ?, closed_at = ? WHERE id = ?', [$state, $reason, $reason === null ? null : now(), $case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
        DB::statement('SET LOCAL ROLE gms_citizen');

        foreach (['en', 'am', 'om', 'har'] as $lang) {
            $html = (string) $this->get("/{$lang}/track/case")->assertOk()->getContent();
            $shown = array_filter([
                'stage' => $text($html, '#<p class="stage-name">(.*?)</p>#s'),
                'text' => $text($html, '#<p class="stage-name">.*?</p>\s*<p>(.*?)</p>#s'),
                'note' => $text($html, '#data-case="note">(.*?)</p>#s'),
                'closure' => $text($html, '#data-case="closure">(.*?)</p>#s'),
            ], fn (?string $line): bool => $line !== null);

            // Each line is the page language's own text, or its fallback, never empty or a key.
            foreach ($shown as $line) {
                expect($line)->not->toBe('')->and($line)->not->toMatch('/^track\./');
            }
            $seen[$row][$lang] = $shown;
        }

        $en = $seen[$row]['en'];
        expect(isset($en['note']))->toBe(in_array($state, ['awaiting_citizen', 'on_hold'], true))
            ->and(isset($en['closure']))->toBe($reason !== null)
            ->and($en['stage'])->toBe(__('track.stage.'.PublicStage::of(CaseState::from($state))->value, [], 'en'));
    }

    // A changed text in any language changes this snapshot: update it with --update-snapshots once the change is meant.
    expect(json_encode($seen, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toMatchSnapshot();
});

it('draws the follow-it picture on the case\'s header card, hidden from screen readers (ADR-0044)', function () {
    $filed = trpFile();
    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => TRP_PIN])->assertRedirect('/en/track/case');

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<span class="case-head-art"><svg class="spot" viewBox="0 0 120 96" width="120" height="96" aria-hidden="true" focusable="false">')
        ->and(substr_count($html, 'class="spot"'))->toBe(1)
        ->and($html)->not->toMatch('/\sstyle="/');
});
