<?php

use App\Http\Middleware\SetApiLanguage;
use Illuminate\Support\Facades\Route;

/*
| SetApiLanguage (port-list.md part 2; ADR-0021). The /api/v1 routes come
| with the API contract (step 5), so this test registers its own route.
*/

beforeEach(function () {
    Route::middleware(SetApiLanguage::class)->get('/api/v1/test-language', fn () => response()->json([
        'locale' => app()->getLocale(),
        'text' => __('brand.system'),
    ]));
});

it('answers in the language asked for with ?lang=', function () {
    $this->getJson('/api/v1/test-language?lang=om')
        ->assertOk()
        ->assertHeader('Content-Language', 'om')
        ->assertJson(['locale' => 'om', 'text' => 'Waltajjii Komii Uummataa']);
});

it('falls back to Accept-Language, then to the default language', function () {
    $this->getJson('/api/v1/test-language', ['Accept-Language' => 'en-GB'])->assertJson(['locale' => 'en']);
    $this->getJson('/api/v1/test-language', ['Accept-Language' => ''])->assertJson(['locale' => 'am']);
});

it('serves a hidden language to an app that asks for it, with the fallback text', function () {
    $this->getJson('/api/v1/test-language?lang=har')->assertJson(['locale' => 'har', 'text' => 'የሕዝብ ቅሬታ ማቅረቢያ መድረክ']);
});

it('refuses an unknown language with 422, listing the languages', function () {
    $this->getJson('/api/v1/test-language?lang=hr', ['Accept-Language' => 'en'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Unknown language. Use one of: har, om, am, en.');
});

it('sends Ethiopic text as it is, not as \u escapes', function () {
    expect($this->getJson('/api/v1/test-language?lang=am')->getContent())->toContain('የሕዝብ');
});
