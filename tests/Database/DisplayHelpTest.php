<?php

use App\Actions\Config\CitizenPages;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Screen A29 (issue #900; Q265): larger text and stronger contrast come
| from the device's own settings, which the stylesheet follows, and the
| accessibility page says how to use them. The site keeps no display
| setting: no cookie, no session value. Synthetic staff and texts.
*/

function dhpStaff(string $name, string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

function dhpGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->get($uri));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dhp');
    $this->approver = $this->staff('Approver Dhp');
    $owner = dhpStaff('Content Owner Dhp', 'content_owner');
    $reviewer = dhpStaff('Reviewer En Dhp', 'language_reviewer', 'en');

    $pages = app(CitizenPages::class);
    foreach (['accessibility' => 'Accessibility', 'help' => 'Help'] as $page => $title) {
        $pages->save($owner, $page, 'en', $title, 'Synthetic text for the '.$page.' page.');
        $pages->approve($reviewer, $page, 'en');
    }
});

it('says on the accessibility page how to make text larger and contrast stronger', function () {
    $response = dhpGet('/en/pages/accessibility')->assertOk();

    $response->assertSee('data-page="display"', escape: false)
        ->assertSee(__('rights.display.title', [], 'en'))
        ->assertSee(__('rights.display.zoom', [], 'en'))
        ->assertSee(__('rights.display.contrast', [], 'en'));
    // No display setting is kept: nothing but the usual cookies.
    expect(collect($response->headers->getCookies())->map->getName()->all())
        ->each->toBeIn([config('session.cookie'), 'XSRF-TOKEN', 'gms_locale']);
});

it('shows the hint on the accessibility page only', function () {
    dhpGet('/en/pages/help')->assertOk()->assertDontSee('data-page="display"', escape: false);
});

it('follows the device\'s contrast and forced-colour settings in the stylesheet', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    expect($css)->toContain('@media (prefers-contrast: more) {')
        ->and($css)->toContain('@media (prefers-contrast: more) and (prefers-color-scheme: dark) {')
        ->and($css)->toContain('@media (forced-colors: active) {')
        ->and($css)->toContain('@media (prefers-reduced-motion: reduce) {');
});

it('lets the card grids and the date row reflow when the text is made larger', function () {
    $css = (string) file_get_contents(public_path('css/citizen.css'));

    // A grid column's least width never passes the screen's width, so
    // text at 200% on a 320 px screen does not scroll sideways.
    expect(substr_count($css, 'minmax(min('))->toBe(1)
        ->and($css)->not->toMatch('/minmax\(\d+(\.\d+)?rem,/')
        ->and($css)->toContain('.date-row { display: flex; flex-wrap: wrap;')
        ->and($css)->toContain('.field { display: grid; grid-template-columns: minmax(0, 1fr);');
});
