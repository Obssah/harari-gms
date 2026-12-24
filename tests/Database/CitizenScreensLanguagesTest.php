<?php

use App\Http\Controllers\Citizen\FilingWizard;
use Illuminate\Support\Facades\DB;

/*
| The screen check of i18n.md §8 on the Laravel citizen site (issue
| #1036): every citizen screen, in each of the four languages, answers,
| says its language on <html>, and shows no language-file key as text, in
| a readable attribute or in a page title. Until the translators write
| them, om and har screens show their fallback (Q03, Q28). The Gate D
| prototype keeps its own check (CI job `prototype`). Synthetic data only.
*/

const CSL_LOCALES = ['en', 'am', 'om', 'har'];

const CSL_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off', 'gms.hidden_locales' => []]);

    // Every request runs as gms_citizen, in one savepoint per test, with the
    // statistics an administrator turns on in D13 (off at launch, Q93).
    DB::beginTransaction();
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'public.statistics'",
        [test()->staff('Administrator Csl')],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Every key of the language files, as a set. @return array<string, true> */
function cslKeys(): array
{
    static $keys = null;

    return $keys ??= array_fill_keys(array_keys((array) json_decode((string) file_get_contents(lang_path('en.json')), true)), true);
}

/**
 * The language-file keys a page shows: in its text, in a readable
 * attribute or in its title. Scripts, styles and markup are left out.
 *
 * @return list<string>
 */
function cslLeakedKeys(string $html): array
{
    $dom = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $xpath = new DOMXPath($dom);
    $shown = [];
    foreach ($xpath->query('//text()[not(ancestor::script) and not(ancestor::style)]') ?: [] as $node) {
        $shown[] = $node->textContent;
    }
    foreach ($xpath->query('//@alt | //@title | //@aria-label | //@placeholder | //@data-checking | //meta[@name="description"]/@content') ?: [] as $node) {
        $shown[] = $node->textContent;
    }

    preg_match_all('/[a-z0-9_]+(?:\.[a-z0-9_]+)+/', implode("\n", $shown), $tokens);

    return array_values(array_unique(array_filter($tokens[0], fn (string $token): bool => isset(cslKeys()[$token]))));
}

/** Checks one screen in one language; the HTML. */
function cslCheck(string $lang, string $path, int $status = 200): string
{
    $html = (string) test()->get("/{$lang}{$path}")->assertStatus($status)->getContent();

    expect($html)->toContain('<html lang="'.$lang.'"')
        ->and(cslLeakedKeys($html))->toBe([], "{$lang}{$path} shows a language-file key");

    return $html;
}

it('finds a key shown as text, in an attribute or in a title, and nothing in markup or scripts', function () {
    expect(cslLeakedKeys('<html><head><title>track.title</title></head><body><p>Hello</p></body></html>'))->toBe(['track.title'])
        ->and(cslLeakedKeys('<html><body><button aria-label="site.home">x</button></body></html>'))->toBe(['site.home'])
        ->and(cslLeakedKeys('<html><body><p class="track.title" data-x="track.title">Received</p><script>var k = "track.title";</script></body></html>'))->toBe([])
        ->and(cslLeakedKeys('<html><body><p>Visit gms.example.gov.et or call 9.1.1</p></body></html>'))->toBe([]);
});

it('shows every public screen in each language with no key', function (string $path, int $status) {
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, $path, $status);
    }
})->with([
    'home A01' => ['', 200],
    'emergency A02b' => ['/emergency', 200],
    'file A03' => ['/file', 200],
    'where else A04' => ['/where-else', 200],
    'how to file A05' => ['/file/online', 200],
    'track A16' => ['/track', 200],
    'sign in' => ['/sign-in', 200],
    'forgot password' => ['/forgot-password', 200],
    'rights A27' => ['/rights', 200],
    'walk-in A29' => ['/walk-in', 200],
    'offline A30' => ['/offline', 200],
    'statistics A28' => ['/statistics', 200],
    'stories A28b' => ['/stories', 200],
    'open data A28c' => ['/open-data', 200],
    'photo credits' => ['/photo-credits', 200],
    'letter check, unknown code' => ['/letters/NOSUCHLETTER', 404],
    'not found A31' => ['/no-such-page', 404],
]);

it('shows every filing step and the receipt in each language with no key', function () {
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/file/online/what');
    }

    $this->post('/en/file/online/what', ['description' => 'Synthetic: the permit office kept my papers without an answer.', 'description_language' => 'en'])->assertRedirect('/en/file/online/kind');
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/file/online/kind');
    }

    $this->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/file/online/where');
    }

    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/file/online/review');
    }

    $key = (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
    $this->post('/en/file/online/send', ['pin' => CSL_PIN, 'pin_confirmation' => CSL_PIN, 'consent' => '1', 'send_key' => $key])->assertRedirect('/en/file/online/receipt');
    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/file/online/receipt');
    }
});

it('shows the tracked case in each language with no key', function () {
    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => CSL_PIN,
    ])->assertCreated();

    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => CSL_PIN])->assertRedirect('/en/track/case');

    foreach (CSL_LOCALES as $lang) {
        cslCheck($lang, '/track/case');
    }
});
