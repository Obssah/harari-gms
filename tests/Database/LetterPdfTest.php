<?php

use App\Actions\Letters\IssueLetters;
use App\Support\Letters\LetterComposer;
use App\Support\Letters\LetterPdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Letters, part d: the PDF with its QR code and the public check page it
| opens (C15, E04, FM-059; ADR-0026; Q104; issue #278). Synthetic cases only.
*/

beforeEach(function () {
    config(['gms.citizen_host' => 'gms.example.et']);
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

/** As the owner: closes the case for want of an answer (T20) in the given language and issues its letter; back to gms_citizen. */
function ltdIssue(string $locale = 'en'): object
{
    DB::statement('RESET ROLE');
    DB::update('UPDATE cases.cases SET locale = ? WHERE id = ?', [$locale, test()->case]);
    foreach (["state = 'awaiting_citizen'", "state = 'closed', closure_reason = 'no_response', closed_at = clock_timestamp()"] as $set) {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set}, state_changed_at = clock_timestamp() WHERE id = ?", [test()->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    }
    app(IssueLetters::class)->handle();
    /** @var object{id: string, verify_code: string, content_sha256: string, content: string} $letter */
    $letter = DB::selectOne('SELECT id, verify_code, content_sha256, content::text AS content FROM cases.letters WHERE case_id = ?', [test()->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $letter;
}

function ltdPdf(string $letterId, ?string $proof = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->get('/api/v1/cases/'.test()->case.'/letters/'.$letterId.'/pdf', $headers + ['Accept' => 'application/pdf']);
}

it('gives the filer the letter as a PDF with the fonts embedded, kept by no cache', function () {
    $letter = ltdIssue('am');

    $response = ltdPdf($letter->id)->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'attachment; filename="letter-'.$letter->verify_code.'.pdf"');
    $pdf = (string) $response->getContent();

    expect($pdf)->toStartWith('%PDF-')
        ->and($pdf)->toContain('+NotoSansEthiopic-Regular')
        ->and($pdf)->toContain('+NotoSans-Regular')
        ->and($pdf)->not->toContain('DejaVu')
        ->and($pdf)->toContain('/Title ('."\xFE\xFF".mb_convert_encoding(json_decode($letter->content, true)['reference'], 'UTF-16BE', 'UTF-8').')')
        ->and($pdf)->not->toContain('JavaScript');
});

it('renders with only the bundled fonts: no remote files, no PHP and no JavaScript', function () {
    $options = LetterPdf::options();

    expect($options->getIsRemoteEnabled())->toBeFalse()
        ->and($options->getIsPhpEnabled())->toBeFalse()
        ->and($options->getIsJavascriptEnabled())->toBeFalse()
        ->and($options->getChroot())->toBe([resource_path('fonts')])
        ->and($options->getDefaultPaperSize())->toBe('a4');
});

it('prints every paragraph as issued, the code, the hash, the dates and the QR code to the check page', function () {
    $letter = ltdIssue('am');
    /** @var array{reference: string, date_text: string, locale: string, paragraphs: list<array{text: string, lang: string}>} $content */
    $content = json_decode($letter->content, true);

    $html = app(LetterPdf::class)->html($content, $letter->verify_code, $letter->content_sha256);

    expect($content['locale'])->toBe('am')
        ->and($html)->toContain('<html lang="am">')
        ->and($html)->toContain(e(__('letter.pdf.reference', ['reference' => $content['reference']], 'am')))
        ->and($html)->toContain(e(__('letter.pdf.date', ['date' => $content['date_text']], 'am')))
        ->and($html)->toContain(e(__('letter.pdf.state', [], 'am')))
        ->and($html)->toContain(e(__('letter.pdf.check', ['url' => 'https://gms.example.et/letters/'.$letter->verify_code], 'am')))
        ->and($html)->toContain('>'.$letter->verify_code.'<')
        ->and($html)->toContain(e(__('letter.pdf.hash', ['hash' => $letter->content_sha256], 'am')))
        ->and($html)->toContain('src="data:image/svg+xml;base64,');
    foreach ($content['paragraphs'] as $paragraph) {
        expect($html)->toContain('<p lang="'.$paragraph['lang'].'">'.e($paragraph['text']));
    }

    // The QR code sits in its own cell; the letterhead's emblem is the other SVG image.
    preg_match('/<td class="qr"><img src="data:image\/svg\+xml;base64,([^"]+)"/', $html, $qr);
    expect(base64_decode($qr[1], true))->toStartWith('<?xml')->toContain('<svg');
});

it('says which language a paragraph is in when it is not the letter\'s, and escapes what it prints', function () {
    $content = [
        'reference' => 'GRV-SYNTH-0001', 'kind' => 't20', 'locale' => 'har', 'dated' => '2026-12-11', 'date_text' => 'Synthetic date',
        'paragraphs' => [['text' => 'Synthetic <b>Amharic</b> text.', 'lang' => 'am'], ['text' => 'Synthetic Harari text.', 'lang' => 'har']],
    ];

    $html = app(LetterPdf::class)->html($content, 'ABCDEF0123456789ABCD', str_repeat('a', 64));

    expect($html)->toContain('<p lang="am">Synthetic &lt;b&gt;Amharic&lt;/b&gt; text. <span class="note">'.e(__('letter.pdf.in_language', ['language' => 'አማርኛ'], 'har')).'</span></p>')
        ->and($html)->toContain('<p lang="har">Synthetic Harari text.</p>')
        ->and($html)->not->toContain('<b>Amharic');
});

it('refuses a letter it cannot draw, and a QR code with no citizen site to point to', function (array $change, string $message) {
    $content = array_replace([
        'reference' => 'GRV-SYNTH-0001', 'locale' => 'en', 'date_text' => 'Synthetic date',
        'paragraphs' => [['text' => 'Synthetic text.', 'lang' => 'en']],
    ], $change);
    if (array_key_exists('host', $change)) {
        config(['gms.citizen_host' => $change['host']]);
    }

    expect(fn () => app(LetterPdf::class)->html($content, 'ABCDEF0123456789ABCD', str_repeat('a', 64)))->toThrow(Exception::class, $message);
})->with([
    'no paragraphs' => [['paragraphs' => []], 'The letter has no paragraphs.'],
    'a paragraph that is not an object' => [['paragraphs' => ['Synthetic text.']], 'A letter paragraph is not an object.'],
    'a paragraph without its language' => [['paragraphs' => [['text' => 'Synthetic text.']]], 'The letter has no lang.'],
    'no reference' => [['reference' => ''], 'The letter has no reference.'],
    'no date' => [['date_text' => null], 'The letter has no date_text.'],
    'no citizen site' => [['host' => ''], 'GMS_CITIZEN_HOST is not set, so a letter cannot point to its check page.'],
]);

it('answers 404 for a letter of another case, without the case proof, and once the content is cleared', function () {
    $letter = ltdIssue();

    ltdPdf('00000000-0000-7000-8000-000000000000')->assertNotFound()->assertJsonPath('message', __('api.letter.not_found'));
    ltdPdf($letter->id, '')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    ltdPdf($letter->id, 'not-a-proof')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));

    DB::statement('RESET ROLE');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [test()->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    ltdPdf($letter->id)->assertNotFound()->assertJsonPath('message', __('api.letter.not_found'));
});

it('sends the QR code\'s address to the check page in the reader\'s language', function () {
    $this->get('/letters/ABCDEF0123456789ABCD', ['Accept-Language' => 'en'])
        ->assertRedirect('/en/letters/ABCDEF0123456789ABCD')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Vary', 'Accept-Language, Cookie');
    $this->get('/letters/'.str_repeat('A', 65))->assertNotFound();
});

it('shows anyone the day, the hash and whether the copy is the newest, never the content', function () {
    $letter = ltdIssue();
    $issuedOn = (string) DB::scalar('SELECT issued_on::text FROM citizen.verify_letter(?)', [$letter->verify_code]);
    /** @var array{paragraphs: list<array{text: string}>} $content */
    $content = json_decode($letter->content, true);

    $page = $this->get('/en/letters/'.$letter->verify_code)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee(__('letters.check.found', ['date' => app(LetterComposer::class)->day($issuedOn, 'en')], 'en'))
        ->assertSee(__('letters.check.current', [], 'en'))
        ->assertSee($letter->content_sha256)
        ->assertDontSee(__('letters.check.replaced', [], 'en'))
        ->assertSee('<span class="card-art card-art-gold"><svg class="spot"', escape: false);
    foreach ($content['paragraphs'] as $paragraph) {
        $page->assertDontSee($paragraph['text']);
    }

    $this->get('/en/letters/ABCDEF0123456789ABCD')->assertNotFound()->assertSee(__('api.letter.not_found', [], 'en'))
        ->assertSee('card-icon-warn')->assertDontSee('class="spot"', escape: false);
    $this->get('/en/letters/'.str_repeat('A', 65))->assertNotFound()->assertDontSee(__('api.letter.not_found', [], 'en'));
});

it('tells the reader of an older copy that a newer one was issued', function () {
    $letter = ltdIssue();
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO cases.letters (case_id, kind, occasion_at, reissue_of, reissue_reason, requested_by)
         SELECT case_id, kind, occasion_at, id, 'Synthetic: the filer lost the letter.', ? FROM cases.letters WHERE id = ?",
        [$this->staff('Supervisor LetterPdf'), $letter->id],
    );
    app(IssueLetters::class)->handle();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $this->get('/en/letters/'.$letter->verify_code)->assertOk()
        ->assertSee(__('letters.check.replaced', [], 'en'))
        ->assertDontSee(__('letters.check.current', [], 'en'));
});

it('limits the PDF to the case rate and the check page to the check rate', function () {
    $letter = ltdIssue();
    config(['gms.rate_limits.case_per_minute' => 1, 'gms.rate_limits.letter_check_per_minute' => 1]);

    ltdPdf($letter->id)->assertOk();
    ltdPdf($letter->id)->assertStatus(429);
    $this->get('/en/letters/'.$letter->verify_code)->assertOk();
    $this->get('/en/letters/'.$letter->verify_code)->assertStatus(429);
});
