<?php

use App\Actions\Config\CitizenPages;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| gms:pages:draft (issue #1112): the English texts in
| resources/content/citizen-pages/en saved as drafts by a content owner,
| shown to citizens only once a different language reviewer approves them.
| Synthetic staff only.
*/

beforeEach(function () {
    // Without the built-in texts, so a page is there only once its draft is approved.
    config(['gms.built_in_pages' => false]);
    $this->granter = $this->staff('Granter Pdr');
    $this->approver = $this->staff('Approver Pdr');
});

function pdrStaff(string $name, string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

it('saves every English page as a draft for the content owner, and shows none until a reviewer approves it', function () {
    $owner = pdrStaff('Content Owner Pdr', 'content_owner');

    $this->artisan('gms:pages:draft', ['email' => $owner->email])
        ->expectsOutputToContain('Saved 6 draft(s).')
        ->assertSuccessful();

    expect((int) DB::scalar("SELECT count(*) FROM config.citizen_pages WHERE locale = 'en' AND approved_at IS NULL"))->toBe(count(CitizenPages::PAGES));
    $this->get('/en/pages/rights')->assertNotFound();

    $reviewer = pdrStaff('Reviewer Pdr', 'language_reviewer', 'en');
    app(CitizenPages::class)->approve($reviewer, 'rights', 'en');

    $html = (string) $this->get('/en/pages/rights')->assertOk()->getContent();
    expect($html)->toContain('<h1>Your rights</h1>')
        ->and($html)->toContain('<h2>Your rights under the Constitution</h2>')
        ->and($html)->toContain('<li>Petition: everyone has the right to petition (Article 30).</li>')
        ->and($html)->toContain('Proclamation No. 1321/2024')
        ->and($html)->not->toMatch('/\sstyle="/');
    expect((string) $this->get('/en/rights')->getContent())->toContain(route('citizen.page', ['page' => 'rights']));
});

it('saves only the pages asked for, and refuses an unknown page, an unknown address and a staff member who is not a content owner', function () {
    $owner = pdrStaff('Content Owner Pdr Two', 'content_owner');

    $this->artisan('gms:pages:draft', ['email' => $owner->email, '--page' => ['help']])
        ->expectsOutputToContain('Saved 1 draft(s).')
        ->assertSuccessful();
    expect(DB::scalar("SELECT string_agg(page, ',') FROM config.citizen_pages WHERE locale = 'en'"))->toBe('help');

    $this->artisan('gms:pages:draft', ['email' => $owner->email, '--page' => ['nonsense']])->assertFailed();
    $this->artisan('gms:pages:draft', ['email' => 'nobody@staff.gms.invalid'])->assertFailed();

    $officer = pdrStaff('Officer Pdr', 'case_officer');
    $this->artisan('gms:pages:draft', ['email' => $officer->email])->assertFailed();
});
