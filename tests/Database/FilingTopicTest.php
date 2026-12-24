<?php

use App\Http\Controllers\Citizen\FilingWizard;
use App\Support\Assets;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| What kind of grievance, and the questions its category asks, on the
| citizen site (screens A07, A08; issue #866; Q248). Every request runs as
| gms_citizen; synthetic categories, offices and texts only.
*/

const FTC_GROUP = '0b7c4a10-5d6e-4f70-8a91-000000000c01';

const FTC_WATER = '0b7c4a10-5d6e-4f70-8a91-000000000c02';

const FTC_ROADS = '0b7c4a10-5d6e-4f70-8a91-000000000c03';

const FTC_CLOSED = '0b7c4a10-5d6e-4f70-8a91-000000000c04';

const FTC_OTHER = '0b7c4a10-5d6e-4f70-8a91-000000000c05';

const FTC_OFFICE = '0b7c4a10-5d6e-4f70-8a91-000000000c11';

const FTC_REGION_OFFICE = '0b7c4a10-5d6e-4f70-8a91-000000000c12';

const FTC_CLOSED_OFFICE = '0b7c4a10-5d6e-4f70-8a91-000000000c13';

const FTC_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    $this->granter = $this->staff('Granter Ftc');
    $this->approver = $this->staff('Approver Ftc');
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-FTC', 'Synthetic Jugol woreda', 'urban') RETURNING id");
    DB::insert("INSERT INTO directory.offices (id, code, name, woreda_id) VALUES (?, 'OFF-FTC-W', 'Synthetic woreda water office', ?)", [FTC_OFFICE, $woreda]);
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-FTC-R', 'Synthetic regional water bureau')", [FTC_REGION_OFFICE]);
    DB::insert("INSERT INTO directory.offices (id, code, name, active) VALUES (?, 'OFF-FTC-X', 'Synthetic closed office', false)", [FTC_CLOSED_OFFICE]);

    $questionnaire = (string) DB::scalar(
        "INSERT INTO config.questionnaires (key, name, created_by) VALUES ('ftc_water', 'Synthetic water questions', ?) RETURNING id",
        [$this->granter],
    );
    $this->version = ftcPublish($questionnaire, 1);

    DB::insert("INSERT INTO config.categories (id, key, name, sort_order) VALUES (?, 'ftc_services', 'Synthetic services', 1)", [FTC_GROUP]);
    DB::insert("INSERT INTO config.categories (id, key, name, parent_id, questionnaire_id, sort_order) VALUES (?, 'ftc_water', 'Synthetic water supply', ?, ?, 1)", [FTC_WATER, FTC_GROUP, $questionnaire]);
    DB::insert("INSERT INTO config.categories (id, key, name, parent_id, sort_order) VALUES (?, 'ftc_roads', 'Synthetic roads', ?, 2)", [FTC_ROADS, FTC_GROUP]);
    DB::insert("INSERT INTO config.categories (id, key, name, parent_id, active, sort_order) VALUES (?, 'ftc_closed', 'Synthetic closed kind', ?, false, 3)", [FTC_CLOSED, FTC_GROUP]);
    DB::insert("INSERT INTO config.categories (id, key, name, sort_order) VALUES (?, 'ftc_other', 'Synthetic other matter', 2)", [FTC_OTHER]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** A published version of the synthetic water questions, as the test's superuser. */
function ftcPublish(string $questionnaire, int $version): string
{
    $schema = ['fields' => [
        ['key' => 'service', 'type' => 'choice', 'label' => 'Which service failed?', 'required' => true,
            'options' => [['key' => 'tap', 'label' => 'Tap water'], ['key' => 'tanker', 'label' => 'Water tanker']]],
        ['key' => 'urgent', 'type' => 'yes_no', 'label' => 'Is anyone without water now?', 'required' => true],
        ['key' => 'who', 'type' => 'text', 'label' => 'Who is without water?', 'required' => true,
            'show_if' => ['field' => 'urgent', 'equals' => true]],
        ['key' => 'office', 'type' => 'office', 'label' => 'Which office did you go to?', 'help' => 'Leave it if you went to none.'],
        ['key' => 'since', 'type' => 'date', 'label' => 'Since when?'],
    ]];

    return (string) DB::scalar(
        "INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at)
         VALUES (?, ?, ?::jsonb, 'published', ?, ?, now()) RETURNING id",
        [$questionnaire, $version, json_encode($schema, JSON_THROW_ON_ERROR), test()->granter, test()->granter],
    );
}

function ftcAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** The first two steps, as an anonymous filer. */
function ftcStart(): void
{
    test()->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => 'Synthetic: the tap in our street has been dry for a week.', 'description_language' => 'en'])
        ->assertRedirect('/en/file/online/kind');
}

/** Good answers to the water questions. @return array<string, mixed> */
function ftcAnswers(array $overrides = []): array
{
    return ['answers' => $overrides + [
        'service' => 'tap',
        'urgent' => 'no',
        'who' => 'Synthetic: an answer to a question that is not shown',
        'office' => FTC_OFFICE,
        'since' => ['day' => '1', 'month' => '1', 'year' => '2018'],
    ]];
}

/** The case just filed, as the owner. */
function ftcCase(): object
{
    return ftcAsOwner(fn (): object => DB::selectOne('SELECT id, category_id, questionnaire_version_id FROM cases.cases ORDER BY created_at DESC LIMIT 1'));
}

function ftcSend(): void
{
    test()->post('/en/file/online/send', ['pin' => FTC_PIN, 'pin_confirmation' => FTC_PIN, 'consent' => '1', 'send_key' => ftcKey()])->assertRedirect('/en/file/online/receipt');
}

/** The key the last step gives its send form (A14; Q270). */
function ftcKey(): string
{
    test()->get('/en/file/online/review');

    return (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
}

/** A day by the Ethiopian calendar that has not come yet in Addis Ababa. @return array{day: string, month: string, year: string} */
function ftcTomorrow(): array
{
    $tomorrow = app(EthiopianCalendar::class)->toEthiopian(CarbonImmutable::now('Africa/Addis_Ababa')->addDay());

    return ['day' => (string) $tomorrow->day, 'month' => (string) $tomorrow->month, 'year' => (string) $tomorrow->year];
}

it('comes after what happened, and offers only the categories a case can be filed on', function () {
    $this->get('/en/file/online/kind')->assertRedirect('/en/file/online/what');
    ftcStart();
    $this->get('/en/file/online/where')->assertRedirect('/en/file/online/kind');
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/kind');

    $html = (string) $this->get('/en/file/online/kind')->assertOk()->getContent();

    expect($html)->toContain('<li data-step="kind" aria-current="step">')
        ->toContain('<input type="radio" name="category" value="" checked>')
        ->toContain('value="'.FTC_WATER.'"')
        ->toContain('value="'.FTC_ROADS.'"')
        ->toContain('value="'.FTC_OTHER.'"')
        ->not->toContain('value="'.FTC_GROUP.'"')
        ->toContain('data-kind="group" data-depth="1" lang="en">Synthetic services</p>')
        ->not->toContain('Synthetic closed kind')
        ->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#');
});

it('files on a category that asks no questions, and lets staff choose when the filer is not sure', function (?string $category) {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => $category ?? ''])->assertRedirect('/en/file/online/where');
    $this->get('/en/file/online/questions')->assertRedirect('/en/file/online/where');
    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');

    $review = (string) $this->get('/en/file/online/review')->assertOk()->getContent();
    expect($review)->toContain('data-summary="kind"')
        ->toContain($category === null ? 'Not chosen: staff will choose it' : '<dd lang="en">Synthetic roads</dd>')
        ->not->toContain('Change the answers');

    ftcSend();
    $case = ftcCase();
    expect($case->category_id)->toBe($category)
        ->and($case->questionnaire_version_id)->toBeNull();
})->with([
    'a category' => [FTC_ROADS],
    'not sure' => [null],
]);

it('refuses a group, a closed category or one it does not know', function (string $category) {
    ftcStart();
    $this->from('/en/file/online/kind')->post('/en/file/online/kind', ['category' => $category])->assertRedirect('/en/file/online/kind');

    expect((string) $this->get('/en/file/online/kind')->getContent())->toContain(e('Choose one of the kinds in the list, or let staff choose.'))
        ->and(session(FilingWizard::DRAFT))->not->toHaveKey('kind_done');
})->with([
    'a group' => [FTC_GROUP],
    'closed' => [FTC_CLOSED],
    'unknown' => ['0b7c4a10-5d6e-4f70-8a91-0000000000ff'],
    'not an id' => ['water'],
]);

it('asks the category\'s questions, drops the answer to a hidden one and files the rest as typed', function () {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => FTC_WATER])->assertRedirect('/en/file/online/questions');
    $this->get('/en/file/online/where')->assertRedirect('/en/file/online/questions');

    $html = (string) $this->get('/en/file/online/questions')->assertOk()->getContent();
    expect($html)->toContain('<li data-step="kind" aria-current="step">')
        ->toContain('<legend lang="en">Which service failed? </legend>')
        ->toContain('<span lang="en">Tap water</span>')
        ->toContain(e('Answer this only if you answered “Yes” to “Is anyone without water now?”.'))
        ->toContain('<optgroup label="Regional offices">')
        ->toContain('value="'.FTC_OFFICE.'" lang="en">Synthetic woreda water office</option>')
        ->toContain('value="'.FTC_REGION_OFFICE.'" lang="en">Synthetic regional water bureau</option>')
        ->not->toContain('Synthetic closed office')
        ->toContain('name="answers[since][month]"')
        ->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#');

    $this->post('/en/file/online/questions', ftcAnswers())->assertRedirect('/en/file/online/where');
    expect(session(FilingWizard::DRAFT)['answers'])->toBe(['service' => 'tap', 'urgent' => false, 'office' => FTC_OFFICE, 'since' => '2025-09-11'])
        ->and(session(FilingWizard::DRAFT)['version_id'])->toBe($this->version);

    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    $review = (string) $this->get('/en/file/online/review')->assertOk()->getContent();
    expect($review)->toContain('<dd lang="en">Synthetic water supply</dd>')
        ->toContain('<dt lang="en">Which service failed?</dt>')
        ->toContain('<dd lang="en">Tap water</dd>')
        ->toContain('<dd lang="en">Synthetic woreda water office</dd>')
        ->toContain('Change the answers')
        ->not->toContain('Synthetic: an answer to a question that is not shown');

    ftcSend();
    $case = ftcCase();
    expect($case->category_id)->toBe(FTC_WATER)
        ->and($case->questionnaire_version_id)->toBe($this->version)
        ->and(ftcAsOwner(fn (): array => DB::select('SELECT question_key, value FROM cases.case_answers WHERE case_id = ? ORDER BY question_key', [$case->id])))
        ->toEqual([
            (object) ['question_key' => 'office', 'value' => json_encode(FTC_OFFICE)],
            (object) ['question_key' => 'service', 'value' => '"tap"'],
            (object) ['question_key' => 'since', 'value' => '"2025-09-11"'],
            (object) ['question_key' => 'urgent', 'value' => 'false'],
        ]);
});

it('asks for each required question that is shown, and keeps a shown answer', function () {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => FTC_WATER]);
    $this->from('/en/file/online/questions')->post('/en/file/online/questions', ['answers' => ['urgent' => 'yes']])
        ->assertRedirect('/en/file/online/questions')
        ->assertSessionHasErrors(['answers.service', 'answers.who']);
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('questions_done');

    $this->post('/en/file/online/questions', ftcAnswers(['urgent' => 'yes', 'who' => 'Synthetic: three households']))->assertRedirect('/en/file/online/where');
    expect(session(FilingWizard::DRAFT)['answers'])->toMatchArray(['urgent' => true, 'who' => 'Synthetic: three households']);
});

it('refuses an answer that is not in the list or a day to come', function (Closure $answer, string $field, string $message) {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => FTC_WATER]);
    $this->from('/en/file/online/questions')->post('/en/file/online/questions', ftcAnswers($answer()))
        ->assertRedirect('/en/file/online/questions')
        ->assertSessionHasErrors(['answers.'.$field => $message]);
})->with([
    'an option it lacks' => [fn (): array => ['service' => 'pipeline'], 'service', 'Choose one of the answers in the list.'],
    'a closed office' => [fn (): array => ['office' => FTC_CLOSED_OFFICE], 'office', 'Choose one of the answers in the list.'],
    'part of a day' => [fn (): array => ['since' => ['day' => '', 'month' => '1', 'year' => '2018']], 'since', 'Choose the day, the month and the year, and a day the month has, or leave all three empty.'],
    'a day to come' => [fn (): array => ['since' => ftcTomorrow()], 'since', 'That day has not come yet. Choose today or an earlier day.'],
    'too long a text' => [fn (): array => ['urgent' => 'yes', 'who' => str_repeat('x', 2001)], 'who', 'This answer is too long. Shorten it, or say more in the description.'],
]);

it('forgets the answers when the category changes', function () {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => FTC_WATER]);
    $this->post('/en/file/online/questions', ftcAnswers())->assertRedirect('/en/file/online/where');

    $this->post('/en/file/online/kind', ['category' => FTC_WATER])->assertRedirect('/en/file/online/where');
    expect(session(FilingWizard::DRAFT))->toHaveKey('answers');

    $this->post('/en/file/online/kind', ['category' => FTC_OTHER])->assertRedirect('/en/file/online/where');
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('answers')->not->toHaveKey('questions_done')
        ->and(session(FilingWizard::DRAFT)['version_id'])->toBeNull();

    $this->post('/en/file/online/kind', ['category' => FTC_WATER])->assertRedirect('/en/file/online/questions');
});

it('sends the filer back when the category closed before sending', function () {
    ftcStart();
    $this->post('/en/file/online/kind', ['category' => FTC_ROADS]);
    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    ftcAsOwner(fn () => DB::update('UPDATE config.categories SET active = false WHERE id = ?', [FTC_ROADS]));

    // The refused filing aborts its statement; a savepoint keeps the test's transaction usable.
    DB::beginTransaction();
    $this->post('/en/file/online/send', ['pin' => FTC_PIN, 'pin_confirmation' => FTC_PIN, 'consent' => '1', 'send_key' => ftcKey()])->assertRedirect('/en/file/online/kind');
    DB::rollBack();
    expect((string) $this->get('/en/file/online/kind')->getContent())->toContain(e('That kind of grievance is no longer offered. Choose another, or let staff choose.'))
        ->and(ftcAsOwner(fn (): mixed => DB::scalar('SELECT count(*) FROM cases.cases WHERE category_id = ?', [FTC_ROADS])))->toBe(0);
});

it('lists active offices with translated names, for gms_citizen only', function () {
    ftcAsOwner(fn () => DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.offices', ?, 'name', 'om', 'Synthetic sample: Waajjira bishaanii', 'Synthetic woreda water office', 'approved', ?, ?, now())",
        [FTC_OFFICE, $this->granter, $this->approver],
    ));
    $rows = collect(DB::select("SELECT * FROM citizen.offices('{om}')"))->keyBy('id');

    expect($rows)->toHaveKey(FTC_OFFICE)->toHaveKey(FTC_REGION_OFFICE)->not->toHaveKey(FTC_CLOSED_OFFICE)
        ->and($rows[FTC_OFFICE]->name)->toBe('Synthetic sample: Waajjira bishaanii')
        ->and($rows[FTC_OFFICE]->name_lang)->toBe('om')
        ->and($rows[FTC_OFFICE]->woreda_name)->toBe('Synthetic Jugol woreda')
        ->and($rows[FTC_REGION_OFFICE]->woreda_id)->toBeNull()
        ->and(ftcAsOwner(fn (): array => [
            DB::scalar("SELECT has_function_privilege('public', 'citizen.offices(text[])', 'EXECUTE')"),
            DB::scalar("SELECT has_function_privilege('gms_staff', 'citizen.offices(text[])', 'EXECUTE')"),
            DB::scalar("SELECT has_function_privilege('gms_worker', 'citizen.offices(text[])', 'EXECUTE')"),
            DB::scalar("SELECT has_function_privilege('gms_citizen', 'citizen.offices(text[])', 'EXECUTE')"),
        ]))->toBe([false, false, false, true]);
});
