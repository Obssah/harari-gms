<?php

use App\Actions\Citizen\DataRightsRequests;
use App\Actions\Citizen\FilingQuestions;
use App\Domain\Intake\Submission;
use App\Http\Controllers\Citizen\TrackedCaseActions;
use App\Http\Controllers\Citizen\TrackedCaseMessages;
use App\Http\Support\KeptWords;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
| An expired form gives back the words the citizen wrote in it (A29 "no
| time-outs that lose data", screen A31; issue #902; Q266) to a browser
| that sends no Sec-Fetch-Site (with one, Laravel takes a post from this
| site without its token): typed text only, never a PIN, code, phone, name
| or receipt, only for a post the browser marks as from this site, and
| stored nowhere. Synthetic only.
*/

const CKW_WORDS = 'Synthetic: the kebele office kept my papers for three months.';

/**
 * Posts $fields to a form that has expired, as a browser would say where it came from.
 *
 * @param  array<string, mixed>  $fields
 * @param  array<string, string>  $headers
 */
function ckwPost(array $fields, array $headers = ['Sec-Fetch-Site' => 'same-origin']): TestResponse
{
    return test()->post('/en/ckw-expired', $fields, $headers);
}

beforeEach(function () {
    config(['app.debug' => false]);

    Route::middleware('web')->group(function () {
        Route::post('/en/ckw-expired', fn () => throw new TokenMismatchException('ckw'));
        Route::post('/en/ckw-missing', fn () => abort(404));
    });
});

it('gives back the words of an expired form, to copy', function () {
    $response = ckwPost(['description' => '  '.CKW_WORDS.'  ', 'body' => 'Synthetic <b>reply</b> & more.']);

    expect($response->getStatusCode())->toBe(419)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $response->assertSee('data-error="419"', escape: false)
        ->assertSee('data-kept="words"', escape: false)
        ->assertSee(__('site.error.kept.title', [], 'en'))
        ->assertSee(__('site.error.kept.label', ['number' => 1], 'en'))
        ->assertSee('<textarea id="kept-1" rows="6" readonly>'.CKW_WORDS.'</textarea>', escape: false)
        // Shown as text, never as markup.
        ->assertSee('Synthetic &lt;b&gt;reply&lt;/b&gt; &amp; more.', escape: false)
        ->assertDontSee('<b>reply</b>', escape: false);
    // Nothing kept: no cookie but the session's own.
    expect(collect($response->headers->getCookies())->map->getName()->all())
        ->each->toBeIn([config('session.cookie'), 'XSRF-TOKEN', 'gms_locale']);
});

it('gives back the typed answers of a questionnaire, not the choices', function () {
    $response = ckwPost(['answers' => [
        'service' => 'tap',
        'office' => '0b7c4a10-5d6e-4f70-8a91-00000000e011',
        'who' => 'Synthetic: three households on our street.',
        'when' => 'ባለፈው ሳምንት',
    ]]);

    $response->assertSee('Synthetic: three households on our street.')
        ->assertSee('ባለፈው ሳምንት')
        ->assertDontSee('>tap<', escape: false)
        ->assertDontSee('00000000e011');
    expect(substr_count((string) $response->getContent(), '<textarea'))->toBe(2);
});

it('never gives back a PIN, a code, a phone, a name or a receipt', function () {
    $response = ckwPost([
        'pin' => 'cedar-river-7', 'pin_confirmation' => 'cedar-river-7', 'code' => '482913',
        'phone' => '0911000000', 'name' => 'Synthetic Filer', 'contact' => '0911000001',
        'receipt' => 'HRG-SYNT-HETI-CRCP', '_token' => 'ckw-token',
    ]);

    expect($response->getStatusCode())->toBe(419);
    $response->assertDontSee('data-kept="words"', escape: false);
    foreach (['cedar-river-7', '482913', '0911000000', 'Synthetic Filer', '0911000001', 'HRG-SYNT-HETI-CRCP', 'ckw-token'] as $secret) {
        $response->assertDontSee($secret);
    }
});

it('gives back the words to a browser that says by Origin, not Sec-Fetch-Site, that the post came from this site', function () {
    ckwPost(['description' => CKW_WORDS], ['Origin' => url('/')])
        ->assertStatus(419)
        ->assertSee('data-kept="words"', escape: false)
        ->assertSee(CKW_WORDS);
});

it('gives nothing back for a post from another site or a browser that does not say', function (array $headers) {
    ckwPost(['description' => CKW_WORDS], $headers)
        ->assertStatus(419)
        ->assertDontSee('data-kept="words"', escape: false)
        ->assertDontSee(CKW_WORDS);
})->with([
    'another site' => [['Sec-Fetch-Site' => 'cross-site']],
    'a sibling site' => [['Sec-Fetch-Site' => 'same-site']],
    'a typed address' => [['Sec-Fetch-Site' => 'none']],
    'another site by Origin' => [['Origin' => 'https://elsewhere.example']],
    'another site, though its Origin says this one' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://localhost']],
    'no header' => [[]],
]);

it('gives nothing back for any other error', function () {
    $this->post('/en/ckw-missing', ['description' => CKW_WORDS], ['Sec-Fetch-Site' => 'same-origin'])
        ->assertNotFound()
        ->assertDontSee(CKW_WORDS);
});

it('keeps at most twenty texts, each cut to the longest box a citizen form has', function () {
    $answers = [];
    foreach (range(1, 30) as $n) {
        $answers['q'.$n] = 'Synthetic answer number '.$n.'.';
    }
    $response = ckwPost(['description' => str_repeat('ስ', KeptWords::LENGTH + 50), 'answers' => $answers]);

    $content = (string) $response->getContent();
    expect(substr_count($content, '<textarea'))->toBe(KeptWords::MOST)
        ->and($content)->toContain(str_repeat('ስ', KeptWords::LENGTH).'</textarea>')
        ->and($content)->not->toContain(str_repeat('ስ', KeptWords::LENGTH + 1))
        ->and($content)->toContain('Synthetic answer number 19.')
        ->and($content)->not->toContain('Synthetic answer number 20.');
});

it('gives back a grievance at the length its box takes whole (#920; Q268)', function () {
    $limits = [
        Submission::DESCRIPTION_MAX,
        TrackedCaseMessages::MAX,
        TrackedCaseActions::COMMENT_MAX,
        DataRightsRequests::SUMMARY_MAX,
        FilingQuestions::TEXT_MAX,
    ];
    expect(KeptWords::LENGTH)->toBe(max($limits));

    $words = str_repeat('ስ', Submission::DESCRIPTION_MAX - 1).'.';
    expect((string) ckwPost(['description' => $words])->getContent())->toContain($words.'</textarea>');
});
