<?php

use App\Actions\Config\CitizenPages;
use App\Actions\Config\PublishedPages;
use App\Models\StaffUser;
use App\Support\Letters\LetterComposer;
use App\Support\Text\BuiltInPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The citizen site's own pages before staff have approved any (issue
| #1116; Q301): the English texts that ship with the code are shown, an
| approved version replaces its page, and the setting turns them off.
| Synthetic staff only.
*/

function bipStaff(string $name, string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

function bipGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

function bipJson(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->getJson($uri));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Bip');
    $this->approver = $this->staff('Approver Bip');
});

it('lists all six pages with their built-in titles when staff have approved none', function () {
    $html = (string) bipGet('/en/rights')->assertOk()->getContent();

    expect($html)->toContain('data-pages="list"')->not->toContain('data-pages="none"');
    $at = 0;
    foreach (CitizenPages::PAGES as $page) {
        $next = strpos($html, '<li class="route" data-page="'.$page.'">', $at);
        expect($next)->toBeInt("{$page} is listed, in the site's order");
        $at = (int) $next;
    }
    expect($html)->toContain('<a href="'.url('/en/pages/rights').'" lang="en">Your rights</a>');
});

it('shows a built-in page with its headings and lists and the day it was checked, not as approved', function () {
    $html = (string) bipGet('/en/pages/rights')->assertOk()->getContent();
    $checked = app(LetterComposer::class)->day(BuiltInPages::CHECKED_ON, 'en');

    expect($html)->toContain('<article class="page-text" lang="en" data-page="rights">')
        ->and($html)->toContain('<h1>Your rights</h1>')
        ->and($html)->toContain('<h2>Your rights under the Constitution</h2>')
        ->and($html)->toContain('<li>Petition: everyone has the right to petition (Article 30).</li>')
        ->and($html)->toContain('data-page="built-in"')
        ->and($html)->toContain(e(__('rights.built_in', ['date' => $checked], 'en')))
        ->and($html)->not->toContain('data-page="approved"')
        ->and($html)->toContain('<a href="'.url('/en/pages/privacy').'" lang="en">')
        ->and($html)->not->toContain('data-page="language"');
});

it('shows the built-in English in another language of the site, and says it is not translated', function () {
    $html = (string) bipGet('/am/pages/help')->assertOk()->getContent();

    expect($html)->toContain('<html lang="am">')
        ->and($html)->toContain('<article class="page-text" lang="en" data-page="help">')
        ->and($html)->toContain(e(__('rights.not_translated', [], 'am')))
        ->and($html)->toContain('data-page="built-in"');
});

it('lets an approved version replace the built-in text of its page only', function () {
    $pages = app(CitizenPages::class);
    $pages->save(bipStaff('Content Owner Bip', 'content_owner'), 'rights', 'en', 'Rights, as approved', 'The office wrote this text itself.');
    $pages->approve(bipStaff('Reviewer En Bip', 'language_reviewer', 'en'), 'rights', 'en');

    $html = (string) bipGet('/en/pages/rights')->assertOk()->getContent();
    expect($html)->toContain('<h1>Rights, as approved</h1>')
        ->and($html)->toContain('<p>The office wrote this text itself.</p>')
        ->and($html)->toContain('data-page="approved"')
        ->and($html)->not->toContain('data-page="built-in"')
        ->and($html)->not->toContain('Your rights under the Constitution');

    $list = app(PublishedPages::class);
    $shown = test()->asRole('gms_citizen', null, fn (): array => $list->list('en'));
    expect(array_column($shown, 'page'))->toBe(CitizenPages::PAGES)
        ->and(array_column($shown, 'built_in'))->toBe([false, true, true, true, true, true])
        ->and($shown[0]['title'])->toBe('Rights, as approved')
        ->and($shown[1]['approved_on'])->toBe(BuiltInPages::CHECKED_ON);
});

it('serves the built-in pages on the citizen API, marked as built in', function () {
    $list = bipJson('/api/v1/pages?lang=en')->assertOk();
    expect($list->json('pages'))->toHaveCount(count(CitizenPages::PAGES))
        ->and($list->json('pages.0'))->toBe(['page' => 'rights', 'title' => 'Your rights', 'lang' => 'en', 'approved_on' => BuiltInPages::CHECKED_ON, 'built_in' => true]);

    $page = bipJson('/api/v1/pages/privacy?lang=am')->assertOk();
    expect($page->json('built_in'))->toBeTrue()
        ->and($page->json('lang'))->toBe('en')
        ->and($page->json('approved_on'))->toBe(BuiltInPages::CHECKED_ON)
        ->and($page->json('body'))->toContain('Proclamation No. 1321/2024')
        ->and($page->headers->get('Cache-Control'))->toContain('public');

    bipJson('/api/v1/pages/faq')->assertNotFound();
});

it('shows only approved pages when the built-in texts are turned off, and never an unknown page', function () {
    bipGet('/en/pages/nonsense')->assertNotFound();
    bipGet('/en/pages/Rights')->assertNotFound();

    config(['gms.built_in_pages' => false]);

    bipGet('/en/pages/rights')->assertNotFound()->assertSee('data-page="missing"', escape: false);
    expect((string) bipGet('/en/rights')->assertOk()->getContent())->toContain('data-pages="none"');
    bipJson('/api/v1/pages?lang=en')->assertOk()->assertExactJson(['pages' => []]);
    bipJson('/api/v1/pages/rights')->assertNotFound();
});
