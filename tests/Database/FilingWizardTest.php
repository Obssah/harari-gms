<?php

use App\Actions\Citizen\ProofOfWork;
use App\Domain\Intake\ReceiptCode;
use App\Http\Controllers\Citizen\FilingWizard;
use App\Support\Assets;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Filing a grievance on the citizen site (screens A04, A06, A11, A13-A15;
| issue #862; Q246): the steps in the redesign's order (ADR-0042: the story
| first, who the filer is after it), the draft in the session, the check,
| the PIN on the last step and the receipt. Every request runs as gms_citizen; the case rows are
| read back as the owner. Synthetic texts, names and contacts only.
*/

const FWZ_PIN = '492107';

const FWZ_TEXT = 'Synthetic: the permit office kept my papers for three months without an answer.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Reads as the owner, then goes back to gms_citizen. */
function fwzAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Fills every step before the check. How to be known is sent first here; a step takes its answer in any order. @param array<string, string> $how */
function fwzDraft(array $how = ['mode' => 'anonymous'], string $text = FWZ_TEXT, bool $urgent = false): void
{
    test()->post('/en/file/online', $how)->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => $text, 'description_language' => 'om'] + ($urgent ? ['is_urgent' => '1'] : []))
        ->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    test()->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
}

function fwzSend(array $extra = []): TestResponse
{
    return test()->post('/en/file/online/send', ['pin' => FWZ_PIN, 'pin_confirmation' => FWZ_PIN, 'consent' => '1', 'send_key' => fwzKey()] + $extra);
}

/** The key the last step gives its send form (A14; Q270). */
function fwzKey(): string
{
    test()->get('/en/file/online/review');

    return (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
}

function fwzCases(): int
{
    return (int) fwzAsOwner(fn (): mixed => DB::scalar('SELECT count(*) FROM cases.cases'));
}

it('starts with what happened, and sends a filer with nothing written back to it (ADR-0042; audit F4)', function () {
    $page = $this->get('/en/file/online/what')->assertOk();
    $html = (string) $page->getContent();

    expect($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('<li data-step="what" aria-current="step">')
        ->toContain('<li data-step="how" aria-current="false">')
        ->toContain('<p class="step-now" aria-hidden="true">'.e(__('filing.step_of', ['n' => 1, 'total' => 6], 'en')).'</p>')
        ->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#');

    // Every later step sends the filer back to the first one they have not done.
    $this->get('/en/file/online')->assertRedirect('/en/file/online/what');
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/what');
    $this->get('/en/file/online/pin')->assertRedirect('/en/file/online/what');
    $this->post('/en/file/online/send', ['pin' => FWZ_PIN, 'pin_confirmation' => FWZ_PIN, 'consent' => '1'])->assertRedirect('/en/file/online/what');
    $this->get('/en/file/online/receipt')->assertRedirect('/en/file/online/what');

    // The file page leads here.
    expect((string) $this->get('/en/file')->getContent())->toContain('<a class="button" href="'.route('citizen.filing.what').'" data-way="online">');
});

it('asks how to be known after the story: two choices, the name fields under "Confidential", signing in as a quiet link', function () {
    $this->post('/en/file/online/what', ['description' => FWZ_TEXT, 'description_language' => 'om'])->assertRedirect('/en/file/online/kind');
    $this->get('/en/file/online')->assertRedirect('/en/file/online/kind');
    $this->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online');

    $page = $this->get('/en/file/online')->assertOk();
    $html = (string) $page->getContent();

    expect($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('<input type="radio" name="mode" value="anonymous" required')
        ->toContain('<input type="radio" name="mode" value="confidential" required')
        ->not->toContain('value="identified"')
        ->not->toContain('mode-later')
        ->toContain('<p class="hint" data-mode="identified">')
        ->toContain('<li data-step="how" aria-current="step">')
        ->toContain('<li data-step="what" aria-current="false" class="done">')
        ->toMatch('#<label class="mode" data-mode="confidential">.*?</label>\s*<fieldset class="field confidential" data-filing="confidential">#s')
        ->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#');

    $this->get('/en/file/online/review')->assertRedirect('/en/file/online');
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/review');
});

it('files an anonymous grievance on the web and gives the receipt once, never the PIN', function () {
    $before = fwzCases();
    fwzDraft(urgent: true);

    $review = (string) $this->get('/en/file/online/review')->assertOk()->getContent();
    expect($review)->toContain('<p class="summary-text" lang="om">'.e(FWZ_TEXT).'</p>')
        ->toContain('<dd>Anonymous</dd>')
        ->toContain('<dd>Afaan Oromoo</dd>')
        ->toContain('<dd>Yes</dd>')
        ->toContain('<li data-step="review" aria-current="step">')
        ->toContain('<a class="button" href="'.route('citizen.filing.pin').'" data-filing="continue">')
        ->not->toContain('name="pin"')
        ->not->toContain('name="consent"');

    // The last step: the PIN, the agreement and the one button that sends.
    $last = (string) $this->get('/en/file/online/pin')->assertOk()->getContent();
    expect($last)->toContain('<li data-step="send" aria-current="step">')
        ->toContain('<input id="pin" name="pin" type="password" required')
        ->toContain('<input type="hidden" name="send_key" value="'.session(FilingWizard::DRAFT)['send_key'].'">')
        ->toContain('href="'.route('citizen.page', ['page' => 'privacy']).'"')
        ->not->toContain(e(FWZ_TEXT));

    fwzSend()->assertRedirect('/en/file/online/receipt');
    expect(fwzCases())->toBe($before + 1)
        ->and(session(FilingWizard::DRAFT))->toBeNull();

    $case = fwzAsOwner(fn (): object => DB::selectOne('SELECT * FROM cases.cases ORDER BY created_at DESC LIMIT 1'));
    expect($case->channel)->toBe('web')
        ->and($case->identity_mode)->toBe('anonymous')
        ->and($case->filer_ref)->toBeNull()
        ->and($case->description_language)->toBe('om')
        ->and($case->is_urgent)->toBeTrue();

    $page = $this->get('/en/file/online/receipt')->assertOk();
    $html = (string) $page->getContent();
    preg_match('#<code class="receipt-code" translate="no">([^<]+)</code>#', $html, $found);
    expect($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($found[1] ?? null)->not->toBeNull()
        ->and(ReceiptCode::fromInput($found[1]))->not->toBeNull()
        ->and($html)->toContain('<code translate="no">'.$case->notice_tag.'</code>')
        // One thing to keep: the grievance number is on the PDF and the track page, not here (ADR-0042; audit F6).
        ->not->toContain($case->reference)
        ->toContain(e(__('filing.receipt.keep', ['minutes' => FilingWizard::RECEIPT_MINUTES], 'en')))
        ->toContain('<a href="'.url('/en/track/case').'" data-filing="add-files">'.e(__('filing.receipt.files', [], 'en')).'</a>')
        ->not->toContain(FWZ_PIN);

    // The new case opens on the track pages with the proof the filing gave.
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->toContain($case->reference);

    // The receipt and PIN open it as any other: the receipt shown is the real one.
    $this->post('/en/track/leave');
    $this->post('/en/track', ['receipt' => $found[1], 'pin' => FWZ_PIN])->assertRedirect('/en/track/case');
});

it('files a confidential grievance with the name and contact sealed, and asks again for what is missing', function () {
    fwzDraft();
    $this->from('/en/file/online')->post('/en/file/online', ['mode' => 'confidential'])->assertRedirect('/en/file/online');
    expect((string) $this->get('/en/file/online')->getContent())->toContain(e(__('filing.how.name_needed')));

    $this->from('/en/file/online')->post('/en/file/online', ['mode' => 'confidential', 'name' => 'Synthetic Filer', 'contact_channel' => 'sms', 'contact' => 'not a phone'])
        ->assertRedirect('/en/file/online');
    $html = (string) $this->get('/en/file/online')->getContent();
    expect($html)->toContain(e(__('api.filing.identity')))
        ->toContain('value="Synthetic Filer"');

    $this->post('/en/file/online', ['mode' => 'confidential', 'name' => 'Synthetic Filer', 'represented' => 'Synthetic Relative', 'contact_channel' => 'sms', 'contact' => '0911000000'])
        ->assertRedirect('/en/file/online/review');
    expect((string) $this->get('/en/file/online/review')->getContent())->toContain('<dd>Synthetic Filer</dd>')
        ->toContain('<dd>Synthetic Relative</dd>')
        ->toContain('<dd>Phone (SMS): 0911000000</dd>');

    fwzSend()->assertRedirect('/en/file/online/receipt');
    $case = fwzAsOwner(fn (): object => DB::selectOne('SELECT * FROM cases.cases ORDER BY created_at DESC LIMIT 1'));
    expect($case->identity_mode)->toBe('confidential')
        ->and($case->filer_ref)->not->toBeNull()
        ->and(fwzAsOwner(fn (): mixed => DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE case_id = ? AND represented_person_enc IS NOT NULL', [$case->id])))->toBe(1)
        ->and(fwzAsOwner(fn (): mixed => DB::scalar("SELECT count(*) FROM identity.vault_entries WHERE name_enc LIKE '%Synthetic%'")))->toBe(0);

    // Choosing anonymous afterwards keeps no name in the draft.
    $this->post('/en/file/online/done');
    fwzDraft(['mode' => 'anonymous', 'name' => 'Synthetic Filer']);
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('name')
        ->and((string) $this->get('/en/file/online/review')->getContent())->not->toContain('Synthetic Filer');
});

it('files nothing without the consent, two matching PINs and an acceptable PIN, and never puts the PIN back', function (array $input, string $message) {
    fwzDraft();
    $before = fwzCases();

    $this->from('/en/file/online/pin')->post('/en/file/online/send', $input + ['send_key' => fwzKey()])->assertRedirect('/en/file/online/pin');
    $html = (string) $this->get('/en/file/online/pin')->getContent();

    expect(fwzCases())->toBe($before)
        ->and($html)->toContain(e($message))
        ->not->toContain('value="'.($input['pin'] ?? FWZ_PIN).'"')
        ->and(session(FilingWizard::DRAFT))->toHaveKey('description', FWZ_TEXT);
})->with([
    'no consent' => [['pin' => FWZ_PIN, 'pin_confirmation' => FWZ_PIN], 'Tick the box to say you have read how your information is used.'],
    'PINs differ' => [['pin' => FWZ_PIN, 'pin_confirmation' => '492108', 'consent' => '1'], 'The two PINs are not the same. Type them again.'],
    'a simple run' => [['pin' => '123456', 'pin_confirmation' => '123456', 'consent' => '1'], 'Choose a PIN of 6 to 64 characters that is not a simple run or repeat, such as 123456 or 111111.'],
]);

it('lets the filer go back and change a step, keeping the rest of the draft', function () {
    fwzDraft();
    $this->get('/en/file/online/what')->assertOk()->assertSee(FWZ_TEXT);

    // Changing how to be known goes straight back to the check: the text is kept.
    $this->post('/en/file/online', ['mode' => 'confidential', 'name' => 'Synthetic Filer'])->assertRedirect('/en/file/online/review');
    expect(session(FilingWizard::DRAFT))->toMatchArray(['mode' => 'confidential', 'name' => 'Synthetic Filer', 'description' => FWZ_TEXT, 'description_language' => 'om']);

    // Stopping forgets the draft.
    $this->post('/en/file/online/done')->assertRedirect('/en');
    expect(session(FilingWizard::DRAFT))->toBeNull();
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/what');
});

it('asks for the proof-of-work check while it is on, then files with a solved one', function () {
    config(['gms.proof_of_work.mode' => 'on', 'gms.proof_of_work.maxnumber' => 200]);
    fwzDraft();
    $before = fwzCases();

    fwzSend()->assertRedirect('/en/file/online/pin');
    $html = (string) $this->get('/en/file/online/pin')->getContent();
    expect(fwzCases())->toBe($before)
        ->and($html)->toContain('data-proof-of-work="'.url('api/v1/challenge').'"')
        ->toContain('<input type="hidden" name="altcha" value="">')
        ->toMatch('#<script src="'.preg_quote(Assets::url('js/proof-of-work.js'), '#').'" nonce="[A-Za-z0-9]+" defer></script>#');

    $challenge = app(ProofOfWork::class)->challenge();
    $solved = null;
    for ($n = 0; $n <= $challenge['maxnumber'] && $solved === null; $n++) {
        if (hash('sha256', $challenge['salt'].$n) === $challenge['challenge']) {
            $solved = base64_encode(json_encode([...$challenge, 'number' => $n], JSON_THROW_ON_ERROR));
        }
    }

    fwzSend(['altcha' => (string) $solved])->assertRedirect('/en/file/online/receipt');
    expect(fwzCases())->toBe($before + 1);
});

it('gives the receipt as a PDF from the session, and forgets it once saved or after 30 minutes', function () {
    fwzDraft();
    fwzSend()->assertRedirect('/en/file/online/receipt');

    $pdf = $this->post('/en/file/online/receipt')->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-');

    $this->travel(FilingWizard::RECEIPT_MINUTES + 1)->minutes();
    $this->get('/en/file/online/receipt')->assertRedirect('/en/file/online/what');
    $this->post('/en/file/online/receipt')->assertRedirect('/en/file/online/what');
    $this->travelBack();

    fwzDraft();
    fwzSend()->assertRedirect('/en/file/online/receipt');
    $this->post('/en/file/online/done')->assertRedirect('/en');
    $this->get('/en/file/online/receipt')->assertRedirect('/en/file/online/what');
});
