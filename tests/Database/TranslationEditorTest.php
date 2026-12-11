<?php

use App\Actions\Translation\TranslationEditor;
use App\Domain\Translation\TranslationAccessRefused;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The read side of the translation editor, screen D14 (issue #299;
| i18n.md §4; Q110). Synthetic strings and staff only: the "translations"
| here are marked placeholders, not text in any language.
*/

/** A staff member holding $role for each of $locales (or $role in the region when $locales is empty). */
function tedStaff(string $name, string $role, array $locales = []): StaffUser
{
    $id = test()->staff($name);
    foreach ($locales as $locale) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', ?, ?, ?)",
            [$id, $role, $locale, test()->granter, test()->approver],
        );
    }
    if ($locales === []) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** As the worker's sync would: the English source of every key in use. */
function tedSync(array $strings): void
{
    DB::select('SELECT * FROM config.sync_ui_source_strings(?::jsonb)', [json_encode((object) $strings)]);
}

function tedEdit(StaffUser $by, string $key, string $locale, string $text): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$by->id]);
    DB::select('SELECT config.edit_ui_translation(?, ?, ?, NULL)', [$key, $locale, $text]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

function tedApprove(StaffUser $by, string $key, string $locale): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$by->id]);
    DB::select('SELECT config.approve_ui_translation(?, ?, NULL)', [$key, $locale]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
}

/** @return list<array<string, mixed>> */
function tedStrings(StaffUser $user, string $locale, ?string $state = null, ?string $search = null, int $limit = 100, int $offset = 0): array
{
    return test()->asRole('gms_staff', null, fn () => app(TranslationEditor::class)->strings($user, $locale, $state, $search, $limit, $offset));
}

/** @return array<string, array<string, mixed>> by locale */
function tedCoverage(StaffUser $user): array
{
    return array_column(test()->asRole('gms_staff', null, fn () => app(TranslationEditor::class)->coverage($user)), null, 'locale');
}

/** What $callback throws, or null. */
function tedThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

const TED_ENGLISH = [
    'api.case_missing' => 'No such case.',
    'citizen.file_title' => 'File a grievance',
    'common.yes' => 'Yes',
    'letter.greeting' => 'Dear :name,',
    'staff.queue_title' => 'Your queue',
];

beforeEach(function () {
    $this->granter = $this->staff('Granter Ted');
    $this->approver = $this->staff('Approver Ted');
    $this->translator = tedStaff('Translator Ted', 'translator', ['am']);
    $this->reviewer = tedStaff('Reviewer Ted', 'language_reviewer', ['am']);
    $this->omTranslator = tedStaff('Om Translator Ted', 'translator', ['om']);
    $this->officer = tedStaff('Officer Ted', 'case_officer');

    tedSync(TED_ENGLISH);
    tedEdit($this->translator, 'common.yes', 'am', '[am] synthetic yes');
    tedApprove($this->reviewer, 'common.yes', 'am');
    tedEdit($this->translator, 'api.case_missing', 'am', '[am] synthetic no such case');
    tedEdit($this->translator, 'citizen.file_title', 'am', '[am] synthetic file title');
    tedApprove($this->reviewer, 'citizen.file_title', 'am');
    tedEdit($this->reviewer, 'staff.queue_title', 'am', '[am] synthetic queue title');
    tedApprove(tedStaff('Reviewer Two Ted', 'language_reviewer', ['am']), 'staff.queue_title', 'am');
    tedSync(array_merge(TED_ENGLISH, ['citizen.file_title' => 'File a complaint']));
});

it('lists a language\'s strings with their English and state', function () {
    $rows = tedStrings($this->translator, 'am');

    expect(array_column($rows, 'state', 'key'))->toBe([
        'api.case_missing' => 'draft',
        'citizen.file_title' => 'stale',
        'common.yes' => 'approved',
        'letter.greeting' => 'missing',
        'staff.queue_title' => 'approved',
    ])->and($rows[1])->toMatchArray([
        'key' => 'citizen.file_title',
        'english' => 'File a complaint',
        'text' => '[am] synthetic file title',
        'translated_by_name' => 'Translator Ted',
        'approved_by_name' => 'Reviewer Ted',
    ])->and($rows[3])->toMatchArray(['text' => null, 'translated_by_name' => null, 'approved_by_name' => null, 'updated_at' => null])
        ->and($rows[0]['approved_by_name'])->toBeNull()
        ->and($rows[2]['updated_at'])->toBeString();
});

it('filters by state and searches the key, the English and the translation', function () {
    $keys = fn (?string $state, ?string $search = null, int $limit = 100, int $offset = 0): array => array_column(tedStrings($this->reviewer, 'am', $state, $search, $limit, $offset), 'key');

    expect($keys('stale'))->toBe(['citizen.file_title'])
        ->and($keys('missing'))->toBe(['letter.greeting'])
        ->and($keys('draft'))->toBe(['api.case_missing'])
        ->and($keys('approved'))->toBe(['common.yes', 'staff.queue_title'])
        ->and($keys(null, 'COMPLAINT'))->toBe(['citizen.file_title'])
        ->and($keys(null, 'Letter.'))->toBe(['letter.greeting'])
        ->and($keys(null, 'synthetic queue'))->toBe(['staff.queue_title'])
        ->and($keys(null, '  '))->toHaveCount(5)
        ->and($keys('approved', 'queue'))->toBe(['staff.queue_title'])
        ->and($keys(null, null, 2, 1))->toBe(['citizen.file_title', 'common.yes']);
});

it('leaves retired keys out', function () {
    tedSync(array_diff_key(TED_ENGLISH, ['staff.queue_title' => true]));

    expect(array_column(tedStrings($this->translator, 'am'), 'key'))->not->toContain('staff.queue_title')
        ->and(tedCoverage($this->officer)['am']['keys'])->toBe(4);
});

it('counts each language\'s strings, over all keys and over the citizen set', function () {
    tedEdit($this->translator, 'letter.greeting', 'am', '[am] synthetic dear :name,');
    $coverage = tedCoverage($this->officer);

    expect(array_keys($coverage))->toBe(['har', 'om', 'am'])
        ->and($coverage['am'])->toBe([
            'locale' => 'am', 'keys' => 5, 'missing' => 0, 'draft' => 2, 'stale' => 1, 'approved' => 2,
            'citizen_keys' => 3, 'citizen_approved' => 1, 'citizen_ready' => false,
        ])
        ->and($coverage['har'])->toBe([
            'locale' => 'har', 'keys' => 5, 'missing' => 5, 'draft' => 0, 'stale' => 0, 'approved' => 0,
            'citizen_keys' => 3, 'citizen_approved' => 0, 'citizen_ready' => false,
        ]);
});

it('is ready for citizens once every citizen key is approved, whatever the staff and letter keys', function () {
    tedApprove($this->reviewer, 'api.case_missing', 'am');
    tedEdit($this->translator, 'citizen.file_title', 'am', '[am] synthetic file title, checked');
    $before = tedCoverage($this->officer)['am'];
    tedApprove($this->reviewer, 'citizen.file_title', 'am');
    $after = tedCoverage($this->officer)['am'];

    expect($before['citizen_ready'])->toBeFalse()
        ->and($before['citizen_approved'])->toBe(2)
        ->and($after)->toMatchArray(['missing' => 1, 'approved' => 4, 'citizen_approved' => 3, 'citizen_ready' => true]);
});

it('is not ready when there are no citizen keys at all', function () {
    tedSync(['staff.queue_title' => 'Your queue']);

    expect(tedCoverage($this->officer)['am'])->toMatchArray(['keys' => 1, 'citizen_keys' => 0, 'citizen_ready' => false])
        ->and(tedCoverage($this->officer)['har']['keys'])->toBe(1);
});

it('shows every language even with no keys', function () {
    DB::update('UPDATE config.ui_source_strings SET retired_at = now()');

    expect(array_column(tedCoverage($this->officer), 'keys', 'locale'))->toBe(['har' => 0, 'om' => 0, 'am' => 0]);
});

it('shows a language\'s strings only to its translators and reviewers', function () {
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->reviewer->id]);

    expect(tedThrown(fn () => tedStrings($this->omTranslator, 'am')))->toBeInstanceOf(TranslationAccessRefused::class)
        ->and(tedThrown(fn () => tedStrings($this->officer, 'am')))->toBeInstanceOf(TranslationAccessRefused::class)
        ->and(tedThrown(fn () => tedStrings($this->reviewer, 'am')))->toBeInstanceOf(TranslationAccessRefused::class)
        ->and(tedThrown(fn () => tedCoverage($this->reviewer)))->toBeInstanceOf(TranslationAccessRefused::class)
        ->and(tedStrings($this->omTranslator, 'om'))->toHaveCount(5);
});

it('refuses a language, state or page it does not know', function (Closure $call, string $message) {
    $thrown = tedThrown(fn () => $call->call($this));

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($thrown?->getMessage())->toBe($message);
})->with([
    'English' => [fn () => tedStrings($this->translator, 'en'), 'The language is har, om or am.'],
    'Somali' => [fn () => tedStrings($this->translator, 'so'), 'The language is har, om or am.'],
    'a state' => [fn () => tedStrings($this->translator, 'am', 'retired'), 'The state is missing, draft, stale or approved.'],
    'no strings' => [fn () => tedStrings($this->translator, 'am', null, null, 0), 'Ask for 1 to 500 strings from a position of 0 or more.'],
    'too many' => [fn () => tedStrings($this->translator, 'am', null, null, 501), 'Ask for 1 to 500 strings from a position of 0 or more.'],
    'before the start' => [fn () => tedStrings($this->translator, 'am', null, null, 10, -1), 'Ask for 1 to 500 strings from a position of 0 or more.'],
]);

it('takes exactly 1 and 500 strings', function () {
    expect(tedStrings($this->translator, 'am', null, null, 1))->toHaveCount(1)
        ->and(tedStrings($this->translator, 'am', null, null, 500))->toHaveCount(5);
});
