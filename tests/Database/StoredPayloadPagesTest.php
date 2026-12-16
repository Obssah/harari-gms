<?php

use Illuminate\Support\Facades\DB;
use Tests\HtmlSafety;

/*
| Stored text never turns into markup or a link on the citizen site (issue
| #1052; ASVS 5.0 V1.2, V3.2). A filer writes script, event handlers, a
| javascript: address and Blade braces into the description and a
| message; the office's message and question carry the same. The case
| page shows every one as text. Synthetic cases and texts only.
*/

const SPP_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic complaint. '.HtmlSafety::PAYLOAD,
        'description_language' => 'en',
        'pin' => SPP_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => SPP_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

it('the checker finds a payload that got out of its text', function () {
    expect(HtmlSafety::problems('<p>'.HtmlSafety::PAYLOAD.'</p>'))->toContain(
        'element <img> made from the payload',
        'element <svg> made from the payload',
        'script from the payload',
        'handler onerror from the payload',
    )
        ->and(HtmlSafety::problems('<a href=" JaVa&#x09;script:gmsXss(5)">x</a><a href="https://evil.example/">y</a>'))
        ->toBe(['href to javascript:gmsxss(5) from the payload', 'href to https://evil.example/ from the payload'])
        ->and(HtmlSafety::problems('<p>gmsEvaluated</p>'))->toBe(['a Blade expression from the payload was worked out'])
        ->and(HtmlSafety::problems('<p>'.e(HtmlSafety::PAYLOAD).'</p>'))->toBe([]);
});

it('shows the filer\'s and the office\'s text on the case page as text, never as markup or a link', function () {
    $this->post('/en/track/case/'.$this->case.'/message', ['body' => HtmlSafety::PAYLOAD])->assertSessionHasNoErrors();

    DB::statement('RESET ROLE');
    DB::select("SELECT messaging.append(c, 'system', NULL, NULL, ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?", [HtmlSafety::PAYLOAD, $this->case]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    // a refused message comes back in the form, past its closing tag
    $this->post('/en/track/case/'.$this->case.'/message', ['body' => HtmlSafety::PAYLOAD.str_repeat('a', 4001)])->assertSessionHasErrors();

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect(HtmlSafety::problems($html))->toBe([])
        ->and(substr_count($html, e(HtmlSafety::PAYLOAD)))->toBeGreaterThanOrEqual(3);
});
