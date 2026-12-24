<?php

use App\Actions\Config\CitizenPages;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screens A27 and A29 on the citizen site: the rights and policy pages and
| help, as approved in the admin console (issue #854; Q131, Q242).
| Synthetic staff and texts; the Amharic stands in for a human
| translator's work, and none of it is legal advice.
*/

function rgpStaff(string $name, string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Save and approve a page in a language, by two different people. */
function rgpApproved(string $page, string $locale, string $title, string $body): void
{
    $pages = app(CitizenPages::class);
    $pages->save($locale === 'en' ? test()->owner : test()->translator, $page, $locale, $title, $body);
    $pages->approve($locale === 'en' ? test()->enReviewer : test()->amReviewer, $page, $locale);
}

function rgpGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

beforeEach(function () {
    // Only what staff approved; the built-in texts have their own file (BuiltInPagesTest).
    config(['gms.built_in_pages' => false]);
    $this->granter = $this->staff('Granter Rtp');
    $this->approver = $this->staff('Approver Rtp');
    $this->owner = rgpStaff('Content Owner Rtp', 'content_owner');
    $this->enReviewer = rgpStaff('Reviewer En Rtp', 'language_reviewer', 'en');
    $this->translator = rgpStaff('Translator Am Rtp', 'translator', 'am');
    $this->amReviewer = rgpStaff('Reviewer Am Rtp', 'language_reviewer', 'am');
});

it('says the pages are not there yet until an English is approved, and links the tasks', function () {
    $html = (string) rgpGet('/en/rights')->assertOk()->getContent();

    expect($html)->toContain('data-pages="none"')
        ->and($html)->toContain(e(__('rights.none', [], 'en')))
        ->and($html)->not->toContain('data-pages="list"')
        ->and($html)->toContain('<a href="'.url('/en/file').'">'.e(__('rights.file_link', [], 'en')).'</a>');

    rgpGet('/en/pages/rights')->assertNotFound()
        ->assertSee('data-page="missing"', escape: false)
        ->assertSee(__('api.pages.not_found', [], 'en'));
});

it('lists the approved pages in the site order, each in the page language where translated', function () {
    rgpApproved('help', 'en', 'Help', 'How to use this site.');
    rgpApproved('rights', 'en', 'Your rights', 'You may complain without giving your name.');
    rgpApproved('rights', 'am', 'መብቶችዎ', 'ስምዎን ሳይሰጡ ቅሬታ ማቅረብ ይችላሉ።');

    $html = (string) rgpGet('/am/rights')->assertOk()->getContent();

    $rights = strpos($html, 'data-page="rights"');
    $help = strpos($html, 'data-page="help"');
    expect($rights)->toBeInt()
        ->and($help)->toBeGreaterThan($rights)
        ->and($html)->toContain('<a href="'.url('/am/pages/rights').'" lang="am">መብቶችዎ</a>')
        ->and($html)->toContain('<a href="'.url('/am/pages/help').'" lang="en">Help</a>')
        ->and($html)->not->toContain('data-page="privacy"');
});

it('shows a page as plain text in paragraphs, with the day it was approved and the other pages', function () {
    rgpApproved('rights', 'en', 'Your rights', "You may complain without giving your name.\nOn any day.\n\n  \n\nNobody may punish you for <b>complaining</b>.");
    rgpApproved('privacy', 'en', 'Privacy notice', 'We keep your data in Ethiopia.');

    $html = (string) rgpGet('/en/pages/rights')->assertOk()->getContent();

    expect($html)->toContain('<article class="page-text" lang="en" data-page="rights">')
        ->and($html)->toContain('<h1>Your rights</h1>')
        ->and($html)->toContain("<p>You may complain without giving your name.\nOn any day.</p>")
        ->and($html)->toContain('<p>Nobody may punish you for &lt;b&gt;complaining&lt;/b&gt;.</p>')
        ->and(substr_count($html, '<p>', (int) strpos($html, '<article')) - substr_count($html, '<p>', (int) strpos($html, '</article>')))->toBe(2)
        ->and($html)->toContain('data-page="approved"')
        ->and($html)->toContain('<a href="'.url('/en/pages/privacy').'" lang="en">Privacy notice</a>')
        ->and($html)->not->toContain('<a href="'.url('/en/pages/rights').'" lang="en">')
        ->and($html)->not->toContain('data-page="language"')
        ->and($html)->toContain('<title>Your rights · ');
});

it('shows the English with its language and says so when the page language has no approved translation', function () {
    rgpApproved('rights', 'en', 'Your rights', 'You may complain without giving your name.');

    $html = (string) rgpGet('/am/pages/rights')->assertOk()->getContent();
    expect($html)->toContain('<article class="page-text" lang="en" data-page="rights">')
        ->and($html)->toContain(e(__('rights.not_translated', [], 'am')))
        ->and($html)->toContain('<html lang="am">');

    rgpApproved('rights', 'am', 'መብቶችዎ', 'ስምዎን ሳይሰጡ ቅሬታ ማቅረብ ይችላሉ።');
    $html = (string) rgpGet('/am/pages/rights')->assertOk()->getContent();
    expect($html)->toContain('<article class="page-text" lang="am" data-page="rights">')
        ->and($html)->toContain('<p>ስምዎን ሳይሰጡ ቅሬታ ማቅረብ ይችላሉ።</p>')
        ->and($html)->not->toContain('data-page="language"');

    // A new English makes the old translation stale: back to the English.
    rgpApproved('rights', 'en', 'Your rights', 'You may complain without giving your name, by phone too.');
    expect((string) rgpGet('/am/pages/rights')->getContent())->toContain('lang="en" data-page="rights"');
});

it('is a 404 for an unknown page, and for a page whose English is still a draft', function () {
    rgpApproved('help', 'en', 'Help', 'How to use this site.');
    app(CitizenPages::class)->save($this->owner, 'privacy', 'en', 'Privacy notice', 'A draft.');

    rgpGet('/en/pages/privacy')->assertNotFound()->assertSee(__('api.pages.not_found', [], 'en'))
        ->assertSee('<a href="'.url('/en/pages/help').'" lang="en">Help</a>', escape: false);
    rgpGet('/en/pages/nonsense')->assertNotFound();
    rgpGet('/en/pages/Rights')->assertNotFound();
});

it('links the rights, privacy, help and accessibility pages from every page footer, and home rights is a task', function () {
    $html = (string) rgpGet('/om/emergency')->assertOk()->getContent();

    expect($html)->toContain('<ul class="footer-links">')
        ->and($html)->toContain('<a href="'.url('/om/rights').'">')
        ->and($html)->toContain('<a href="'.url('/om/pages/privacy').'">')
        ->and($html)->toContain('<a href="'.url('/om/pages/help').'">')
        ->and($html)->toContain('<a href="'.url('/om/pages/accessibility').'">');

    expect((string) rgpGet('/en')->getContent())->toContain('<a href="'.url('/en/rights').'">'.e(__('home.rights', [], 'en')).'</a>');
});
