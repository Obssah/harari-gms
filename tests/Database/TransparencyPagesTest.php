<?php

use App\Actions\Analytics\OpenData;
use App\Actions\Analytics\PublicStories;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The stories and open-data pages of screen A28 (issue #860; Q245), run as
| gms_citizen. Synthetic offices, staff, actions, facts and texts only; the
| Amharic stands in for a translator's approved work.
*/

/** A staff member with one role, scoped to an office, a language or the region. */
function tppStaff(string $name, string $role, ?string $office, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $role, match (true) {
            $locale !== null => 'locale', $office !== null => 'office', default => 'region'
        }, $office, $locale, test()->granter, test()->approver],
    );
    if ($office !== null) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);
    }

    return StaffUser::query()->findOrFail($id);
}

/**
 * Publishes a story of a done corrective action with $cases cases behind
 * it, its "we did" text translated into Amharic and approved when given;
 * returns its id.
 */
function tppStory(string $title, string $said, string $did, int $cases = 0, ?string $amDid = null): string
{
    static $n = 0;
    $action = (string) DB::scalar(
        "INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, opened_by, status, outcome, closed_by, closed_at)
         VALUES (?, 'late_service', ?, 'Synthetic: details.', ?, '2026-11-30', ?, 'done', 'Synthetic: done.', ?, '2026-11-20 08:00:00+03') RETURNING id",
        [test()->office, $title, test()->manager->id, test()->manager->id, test()->manager->id],
    );
    for ($i = 0; $i < $cases; $i++) {
        $n++;
        $case = test()->case(sprintf('HR-2026-TPP%03d', $n), test()->office);
        DB::insert('INSERT INTO cases.corrective_action_cases (action_id, case_id, linked_by) VALUES (?, ?, ?)', [$action, $case, test()->manager->id]);
    }
    $stories = app(PublicStories::class);
    $story = tppAsStaff(fn (): string => $stories->draft(test()->manager, $action, $said, $did));
    if ($amDid !== null) {
        $manage = app(ManageReferenceTranslations::class);
        $manage->edit(tppStaff('Translator Tpp', 'translator', null, 'am'), 'cases.public_stories', $story, 'we_did', 'am', $amDid, null);
        $manage->approve(tppStaff('Reviewer Tpp', 'language_reviewer', null, 'am'), 'cases.public_stories', $story, 'we_did', 'am', null);
    }
    tppAsStaff(fn () => $stories->publish(test()->dpo, $story));

    return $story;
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function tppAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** $count facts in $month, all filed on the web. */
function tppFacts(int $count, string $month): void
{
    for ($i = 0; $i < $count; $i++) {
        DB::insert(
            "INSERT INTO analytics.case_facts (case_key, month, state, closed, appealed, at_l3, channel) VALUES (?, ?, 'registered', false, false, false, 'web')",
            [bin2hex(random_bytes(32)), $month],
        );
    }
}

function tppGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn (): TestResponse => test()->get($uri));
}

/** Turns public.statistics on, as an administrator does in D13: the flag is off at launch (Q93). */
function tppFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'public.statistics'",
        [test()->staff('Administrator Tpp')],
    );
}

beforeEach(function () {
    tppFlagOn();
    $this->granter = $this->staff('Granter Tpp');
    $this->approver = $this->staff('Approver Tpp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-TPP', 'Synthetic land office') RETURNING id");
    $this->manager = tppStaff('Supervisor Tpp', 'supervisor', $this->office);
    $this->dpo = tppStaff('Dpo Tpp', 'dpo', null);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('late_service', 'service', 'Synthetic: the service came late')");
});

it('says so when no story is published yet, and links the other A28 pages', function () {
    $page = tppGet('/en/stories')->assertOk()->getContent();

    expect($page)->toContain('data-stories="none"')
        ->not->toContain('data-stories="story"')
        ->toContain('href="'.route('citizen.statistics').'"')
        ->toContain('href="'.route('citizen.open-data').'"');
});

it('shows the published stories newest first, each text in its own language, the cases count from 5', function () {
    $older = tppStory('Synthetic: post the hours', 'Synthetic: many of you said the land office posted no opening hours.', 'Synthetic: the office now posts its hours at the counter.', 5);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE cases.public_stories SET published_at = '2026-12-01 09:00:00+03' WHERE id = ?", [$older]);
    DB::statement('SET LOCAL session_replication_role = origin');
    tppStory('Synthetic: answer the phone', 'Synthetic: you said nobody answered the office phone.', 'Synthetic: a named officer now answers it every morning.', 2,
        'ሰው ሠራሽ፦ የተሰየመ ሠራተኛ አሁን በየጠዋቱ ይመልሳል።');

    $page = tppGet('/am/stories')->assertOk()->getContent();

    expect(substr_count($page, 'data-stories="story"'))->toBe(2)
        ->and(strpos($page, 'nobody answered'))->toBeLessThan(strpos($page, 'posted no opening hours'))
        ->and($page)->toContain('<h2 lang="en">Synthetic land office</h2>')
        ->toContain('<dd lang="en">Synthetic: you said nobody answered the office phone.</dd>')
        ->toContain('<dd lang="am">ሰው ሠራሽ፦ የተሰየመ ሠራተኛ አሁን በየጠዋቱ ይመልሳል።</dd>')
        ->toContain('<dd lang="en">Synthetic: the office now posts its hours at the counter.</dd>')
        ->toContain('<dd data-stories="cases">5</dd>')
        ->toContain('<dd data-stories="cases-hidden">'.__('stories.cases_hidden', ['k' => 5], 'am').'</dd>')
        ->not->toContain('data-stories="none"');
});

it('says so when no month is released yet, and still says what each column holds', function () {
    $page = tppGet('/en/open-data')->assertOk()->getContent();

    expect($page)->toContain('data-open-data="none"')
        ->toContain('data-open-data="columns"')
        ->and(substr_count($page, '<dt><code>'))->toBe(count(OpenData::COLUMNS))
        ->and($page)->toContain('<code>on_time_rate</code>')
        ->toContain('href="'.route('citizen.stories').'"');
});

it('lists the released months newest first, each with its CSV and JSON files', function () {
    tppFacts(6, '2026-01-01');
    DB::insert(
        "INSERT INTO analytics.facts_built (built_at, facts) VALUES ('2026-03-02 06:00:00+03', 0) ON CONFLICT (singleton) DO UPDATE SET built_at = EXCLUDED.built_at",
    );
    expect(app(OpenData::class)->releaseDue())->toBe(2);

    $page = tppGet('/en/open-data')->assertOk()->getContent();
    $csv = route('api.v1.open-data.month', ['month' => '2026-01', 'format' => 'csv']);

    expect(strpos($page, 'data-open-data="2026-02"'))->toBeLessThan(strpos($page, 'data-open-data="2026-01"'))
        ->and($page)->toContain('<h2>Jan 2026</h2>')
        ->toContain('href="'.$csv.'" download>Download Jan 2026 as CSV</a>')
        ->toContain('href="'.route('api.v1.open-data.month', ['month' => '2026-01']).'">Jan 2026 as JSON</a>')
        ->not->toContain('data-open-data="none"');

    $file = tppGet($csv)->assertOk();
    expect($file->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($file->getContent())->toStartWith(implode(',', OpenData::COLUMNS)."\r\nregion,region,,6,");
});

it('links the stories and open data from the statistics page', function () {
    $page = tppGet('/en/statistics')->assertOk()->getContent();

    expect($page)->toContain('data-stats="more"')
        ->toContain('href="'.route('citizen.stories').'"')
        ->toContain('href="'.route('citizen.open-data').'"');
});
