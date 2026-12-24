<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screens A02 ("Is this the right place?") and A03 (where else to go) of
| the citizen site (issue #852; Q241). The referral rows and the hotline
| number are synthetic, added as the test's own role and rolled back.
*/

function ptrGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

/** Add a referral destination; returns its id. */
function ptrReferral(string $code, string $kind, string $name, string $contact, ?string $hours = null, bool $active = true): string
{
    $row = DB::selectOne(
        'INSERT INTO directory.referral_destinations (code, kind, name, contact, hours, active) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
        [$code, $kind, $name, $contact, $hours, $active],
    );

    return (string) $row->id;
}

function ptrDirectory(): void
{
    ptrReferral('R-TEST-COURT', 'court', 'Synthetic High Court', 'Synthetic street 1, Harar', 'Mon to Fri, 8:30 to 17:30');
    ptrReferral('R-TEST-POLICE', 'police', 'Synthetic Police Station', '+251 25 000 0001');
    ptrReferral('R-TEST-OMBUD', 'ombudsman', 'Synthetic Ombudsman Branch', '+251 25 000 0002');
    ptrReferral('R-TEST-ANTI', 'anti_corruption', 'Synthetic Ethics Commission', 'ethics@example.invalid');
    ptrReferral('R-TEST-OLD', 'court', 'Synthetic Closed Court', 'Nowhere', null, false);
}

it('starts filing from one button, then lists six matters for elsewhere, each leading somewhere, in the page language (ADR-0042; audit F3)', function (string $locale) {
    $html = (string) ptrGet("/{$locale}/file")->assertOk()->getContent();

    // The common case first: one primary button, the only one on the page.
    expect($html)->toContain('<section class="start" data-file="start" aria-labelledby="start-title">')
        ->and($html)->toContain('<a class="button" href="'.route('citizen.filing.what', ['locale' => $locale]).'" data-way="online">'.e(__('file.start.button', [], $locale)).'</a>')
        ->and(substr_count($html, 'class="button"'))->toBe(1)
        ->and(strpos($html, 'data-file="start"'))->toBeLessThan((int) strpos($html, 'data-file="elsewhere"'));

    $expected = [
        'danger' => url("/{$locale}/emergency"),
        'court' => url("/{$locale}/where-else?kind=court"),
        'federal' => url("/{$locale}/where-else?kind=ombudsman"),
        'rights' => url("/{$locale}/where-else?kind=human_rights"),
        'corruption' => url("/{$locale}/where-else?kind=anti_corruption"),
        'unsure' => url("/{$locale}/where-else"),
    ];
    $last = 0;
    foreach ($expected as $code => $href) {
        $at = strpos($html, '<li data-choice="'.$code.'"><a href="'.$href.'">'.e(__('file.choice.'.$code, [], $locale)).'</a>');
        expect($at)->toBeGreaterThan($last);
        $last = (int) $at;
    }

    expect(substr_count($html, '<li data-choice="'))->toBe(6)
        ->and($html)->toContain('<html lang="'.$locale.'">')
        ->and($html)->toContain(e(__('file.choice.corruption.else', [], $locale)))
        ->and($html)->not->toContain('route-icon')
        ->and($html)->not->toContain('way-icon');
})->with(['en', 'am', 'har']);

it('lists the other ways to file: the grievance hotline only while there is a number, and the paper form in the page language', function () {
    $html = (string) ptrGet('/am/file')->assertOk()->getContent();

    // A way that cannot be shown is left out (audit F3).
    expect($html)->toContain('<section id="ways" class="ways" data-file="ways" aria-labelledby="ways-title">')
        ->and($html)->not->toContain('data-way="hotline"')
        ->and($html)->not->toContain(e(__('file.ways.hotline_none', [], 'am')))
        ->and($html)->toContain('<a href="'.url('/api/v1/paper-form?lang=am').'">'.e(__('file.ways.paper_link', [], 'am')).'</a>')
        ->and($html)->not->toContain('href="tel:');

    DB::insert("INSERT INTO config.hotlines (kind, number, confirmed) VALUES ('gms', '6060', false)");
    $html = (string) ptrGet('/am/file')->assertOk()->getContent();

    expect($html)->toContain('<a class="way-number" href="tel:6060">6060</a> <span class="hint">('.e(__('emergency.unconfirmed', [], 'am')).')</span>')
        ->and($html)->toContain('<li data-way="hotline">')
        ->and($html)->not->toContain('tel:991');

    DB::update("UPDATE config.hotlines SET confirmed = true WHERE kind = 'gms'");
    $html = (string) ptrGet('/am/file')->getContent();
    expect($html)->toMatch('#<a class="way-number" href="tel:6060">6060</a>\s*</li>#')
        ->and($html)->not->toContain(e(__('emergency.unconfirmed', [], 'am')));
});

it('lists the active referral destinations grouped by kind, in the directory order', function () {
    ptrDirectory();

    $html = (string) ptrGet('/en/where-else')->assertOk()->getContent();

    $anti = strpos($html, 'data-kind="anti_corruption"');
    $ombudsman = strpos($html, 'data-kind="ombudsman"');
    $police = strpos($html, 'data-kind="police"');
    $court = strpos($html, 'data-kind="court"');

    expect($anti)->toBeInt()
        ->and($ombudsman)->toBeGreaterThan($anti)
        ->and($police)->toBeGreaterThan($ombudsman)
        ->and($court)->toBeGreaterThan($police)
        ->and($html)->not->toContain('data-kind="human_rights"')
        ->and($html)->not->toContain('Synthetic Closed Court')
        ->and($html)->toContain('<h3 lang="en">Synthetic High Court</h3>')
        ->and($html)->toContain('<dd>Synthetic street 1, Harar</dd>')
        ->and($html)->toContain('<dd lang="en">Mon to Fri, 8:30 to 17:30</dd>')
        ->and($html)->toContain(e(__('referrals.kind.court.text', [], 'en')))
        ->and($html)->toContain('<a href="'.url('/en/where-else').'" aria-current="true">'.e(__('referrals.all', [], 'en')).'</a>')
        ->and($html)->toContain('<a href="'.url('/en/file').'">'.e(__('referrals.here_link', [], 'en')).'</a>');
});

it('keeps one kind, and ignores a kind it does not know', function () {
    ptrDirectory();

    $html = (string) ptrGet('/en/where-else?kind=court')->assertOk()->getContent();
    expect($html)->toContain('Synthetic High Court')
        ->and($html)->not->toContain('Synthetic Police Station')
        ->and($html)->toContain('<input type="hidden" name="kind" value="court">')
        ->and($html)->toContain('<a href="'.url('/en/where-else?kind=court').'" aria-current="true">'.e(__('referrals.kind.court', [], 'en')).'</a>');

    $html = (string) ptrGet('/en/where-else?kind=nonsense')->assertOk()->getContent();
    expect($html)->toContain('Synthetic High Court')
        ->and($html)->toContain('Synthetic Police Station')
        ->and($html)->not->toContain('name="kind"');

    expect((string) ptrGet('/en/where-else?kind=human_rights')->getContent())->toContain('data-referrals="none"');
});

it('searches the names and contacts on the server, without case, and says when nothing matches', function () {
    ptrDirectory();

    $html = (string) ptrGet('/en/where-else?q=OMBUDSMAN')->assertOk()->getContent();
    expect($html)->toContain('Synthetic Ombudsman Branch')
        ->and($html)->not->toContain('Synthetic High Court')
        ->and($html)->toContain('value="OMBUDSMAN"')
        ->and($html)->toContain('<a href="'.url('/en/where-else?kind=court&amp;q=OMBUDSMAN').'" aria-current="false">');

    expect((string) ptrGet('/en/where-else?q=example.invalid')->getContent())->toContain('Synthetic Ethics Commission');

    $html = (string) ptrGet('/en/where-else?q='.urlencode('<b>nothing</b>'))->assertOk()->getContent();
    expect($html)->toContain('data-referrals="none"')
        ->and($html)->toContain('value="&lt;b&gt;nothing&lt;/b&gt;"')
        ->and($html)->not->toContain('<b>nothing</b>');

    $long = str_repeat('a', 150);
    expect((string) ptrGet('/en/where-else?q='.$long)->getContent())->toContain('value="'.str_repeat('a', 100).'"');
});

it('marks each name and opening time with its own language, which may not be the page\'s', function () {
    ptrDirectory();

    $html = (string) ptrGet('/am/where-else?kind=court')->assertOk()->getContent();

    expect($html)->toContain('<h3 lang="en">Synthetic High Court</h3>')
        ->and($html)->toContain('<dd lang="en">Mon to Fri, 8:30 to 17:30</dd>')
        ->and($html)->toContain(e(__('referrals.kind.court', [], 'am')));
});
