<?php

use App\Actions\Config\CreateQuestionnaire;
use App\Actions\Config\ListQuestionnaires;
use App\Actions\Config\PublishQuestionnaire;
use App\Actions\Config\SaveQuestionnaireDraft;
use App\Actions\Config\UpdateCategory;
use App\Actions\Directory\CitizenDirectory;
use App\Domain\Config\NoQuestionnaireDraft;
use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireKeyTaken;
use App\Domain\Config\QuestionnaireNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Questionnaires, part a (D04; issue #256; screen-index.md A08; Q95).
| Synthetic questions only.
*/

function qstStaff(string $name, ?string $role): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** What $callback throws, or null. */
function qstThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** As gms_staff acting as $user; rolled back at the end. */
function qstAs(StaffUser $user, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, $callback);
}

/** @return array{fields: list<array<string, mixed>>} */
function qstSchema(string $label = 'Which office did you visit?'): array
{
    return ['fields' => [
        ['key' => 'office', 'type' => 'office', 'label' => $label, 'required' => true],
        ['key' => 'visited', 'type' => 'yes_no', 'label' => 'Did you go in person?'],
        ['key' => 'visit_date', 'type' => 'date', 'label' => 'When?', 'show_if' => ['field' => 'visited', 'equals' => true]],
        ['key' => 'delay', 'type' => 'choice', 'label' => 'How long did you wait?', 'help' => 'Count working days.', 'options' => [
            ['key' => 'days', 'label' => 'Some days'], ['key' => 'weeks', 'label' => 'Some weeks'],
        ]],
        ['key' => 'detail', 'type' => 'text', 'label' => 'What happened?', 'show_if' => ['field' => 'delay', 'equals' => 'weeks']],
    ]];
}

/** The problem the database names for $schema, or null. */
function qstProblem(mixed $schema): ?string
{
    $problem = DB::scalar('SELECT config.questionnaire_schema_problem(?::jsonb)', [json_encode($schema, JSON_THROW_ON_ERROR)]);

    return $problem === null ? null : (string) $problem;
}

/** Reads after RESET ROLE, inside the caller's transaction. */
function qstOwnerRead(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    return $callback();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qst');
    $this->approver = $this->staff('Approver Qst');
    $this->owner = qstStaff('Owner Qst', 'content_owner');
    $this->officer = qstStaff('Officer Qst', 'case_officer');
});

it('makes, publishes and replaces a questionnaire, each step on the audit chain', function () {
    $outcome = qstAs($this->owner, function () {
        $q = app(CreateQuestionnaire::class)->handle($this->owner, 'service_delay', ' Delay of service ', qstSchema(), '192.0.2.10');
        $v1 = app(PublishQuestionnaire::class)->handle($this->owner, $q);
        $v2 = app(SaveQuestionnaireDraft::class)->handle($this->owner, $q, qstSchema('Which office was it?'));
        $v2again = app(SaveQuestionnaireDraft::class)->handle($this->owner, $q, qstSchema('Which office was it, please?'));
        $published = app(PublishQuestionnaire::class)->handle($this->owner, $q);
        $v3 = app(SaveQuestionnaireDraft::class)->handle($this->owner, $q, qstSchema());

        return qstOwnerRead(fn () => [
            [$q, $v1, $v2, $v2again, $published, $v3],
            DB::selectOne('SELECT key, name, created_by FROM config.questionnaires WHERE id = ?', [$q]),
            DB::select('SELECT id, version, status, saved_by, published_by IS NOT NULL AS named, retired_at IS NOT NULL AS dated, schema FROM config.questionnaire_versions WHERE questionnaire_id = ? ORDER BY version', [$q]),
            DB::select("SELECT action, actor_ref, actor_role, subject, data, source_ip::text AS ip FROM audit.events WHERE action LIKE 'config.questionnaire_%' ORDER BY id"),
        ]);
    });
    [$ids, $questionnaire, $versions, $events] = $outcome;
    [$q, $v1, $v2, $v2again, $published, $v3] = $ids;

    expect($questionnaire)->toEqual((object) ['key' => 'service_delay', 'name' => 'Delay of service', 'created_by' => $this->owner->id])
        ->and($v2again)->toBe($v2)
        ->and($published)->toBe($v2)
        ->and(array_map(fn (object $v) => [$v->id, $v->version, $v->status, $v->named, $v->dated], $versions))->toBe([
            [$v1, 1, 'retired', true, true], [$v2, 2, 'published', true, false], [$v3, 3, 'draft', false, false]])
        ->and(json_decode($versions[1]->schema, true)['fields'][0]['label'])->toBe('Which office was it, please?')
        ->and(array_column($events, 'action'))->toBe(['config.questionnaire_created', 'config.questionnaire_published',
            'config.questionnaire_draft_saved', 'config.questionnaire_draft_saved', 'config.questionnaire_published', 'config.questionnaire_draft_saved'])
        ->and(array_unique(array_column($events, 'actor_ref')))->toBe([$this->owner->id])
        ->and(array_unique(array_column($events, 'actor_role')))->toBe(['content_owner'])
        ->and(array_unique(array_column($events, 'subject')))->toBe(['config.questionnaires:'.$q])
        ->and($events[0]->ip)->toBe('192.0.2.10/32')
        ->and(json_decode($events[0]->data, true))->toBe(['key' => 'service_delay', 'version_id' => $v1])
        ->and(json_decode($events[2]->data, true))->toBe(['version' => 2, 'version_id' => $v2])
        ->and(json_decode($events[4]->data, true))->toBe(['version' => 2, 'version_id' => $v2, 'retired_version_id' => $v1])
        ->and(json_decode($events[1]->data, true))->toBe(['version' => 1, 'version_id' => $v1, 'retired_version_id' => null]);
});

it('names the first problem with a schema', function () {
    // $extra first: its keys win over the defaults
    $choice = fn (array $extra = []) => $extra + ['key' => 'pick', 'type' => 'choice', 'label' => 'Pick one', 'options' => [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B']]];
    $yes = ['key' => 'yes', 'type' => 'yes_no', 'label' => 'Yes?'];
    $text = fn (array $extra = []) => $extra + ['key' => 'words', 'type' => 'text', 'label' => 'Words'];
    $fields = fn (array ...$f) => ['fields' => $f];
    $many = array_map(fn (int $i) => ['key' => "f{$i}", 'type' => 'text', 'label' => "Field {$i}"], range(1, 51));

    $cases = [
        [qstSchema(), null],
        [['fields' => array_slice($many, 0, 50)], null],
        [[], 'the schema is an object with a list of fields'],
        [['fields' => 'x'], 'the schema is an object with a list of fields'],
        [['fields' => [$text()], 'title' => 'x'], 'the schema has only fields'],
        [['fields' => []], 'a questionnaire has 1 to 50 fields'],
        [['fields' => $many], 'a questionnaire has 1 to 50 fields'],
        [['fields' => ['x']], 'field 1 is not an object'],
        [$fields($text(['colour' => 'red'])), 'field 1 has an unknown property'],
        [$fields($text(['key' => 'Words'])), 'field 1 needs a key'],
        [$fields($text(['key' => 'w'.str_repeat('x', 40)])), 'field 1 needs a key'],
        [$fields($text(['key' => 7])), 'field 1 needs a key'],
        [$fields($text(), $text()), 'field 2 repeats the key words'],
        [$fields($text(['type' => 'file'])), 'field 1 needs a type'],
        [$fields($text(['label' => ' Words'])), 'field 1 needs a trimmed label'],
        [$fields($text(['label' => ''])), 'field 1 needs a trimmed label'],
        [$fields($text(['label' => str_repeat('w', 201)])), 'field 1 needs a trimmed label'],
        [$fields($text(['label' => str_repeat('w', 200)])), null],
        [$fields($text(['help' => ''])), 'field 1 has help'],
        [$fields($text(['help' => str_repeat('h', 501)])), 'field 1 has help'],
        [$fields($text(['help' => str_repeat('h', 500)])), null],
        [$fields($text(['help' => ' Help'])), 'field 1 has help'],
        [$fields($choice(['options' => [['key' => 'true', 'label' => 'Yes'], ['key' => 'b', 'label' => 'B']]]), $text(['show_if' => ['field' => 'pick', 'equals' => true]])), 'field 2 depends on an option the earlier field does not have'],
        [$fields($choice(['options' => [['key' => 'true', 'label' => 'Yes'], ['key' => 'b', 'label' => 'B']]]), $text(['show_if' => ['field' => 'pick', 'equals' => 'true']])), null],
        [$fields($text(['required' => 'yes'])), 'field 1 has required'],
        [$fields($text(['options' => []])), 'field 1 has options but is not a choice'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A']]])), 'field 1, a choice, needs 2 to 30 options'],
        [$fields($choice(['options' => array_map(fn (int $i) => ['key' => "o{$i}", 'label' => "O{$i}"], range(1, 31))])), 'field 1, a choice, needs 2 to 30 options'],
        [$fields($choice(['options' => array_map(fn (int $i) => ['key' => "o{$i}", 'label' => "O{$i}"], range(1, 30))])), null],
        [$fields(['key' => 'pick', 'type' => 'choice', 'label' => 'Pick one']), 'field 1, a choice, needs 2 to 30 options'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A'], ['key' => 'B', 'label' => 'B']]])), 'field 1 has an option without'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => ' B']]])), 'field 1 has an option without'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B', 'x' => 1]]])), 'field 1 has an option without'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A'], 'b']])), 'field 1 has an option without'],
        [$fields($choice(['options' => [['key' => 'a', 'label' => 'A'], ['key' => 'a', 'label' => 'B']]])), 'field 1 repeats the option a'],
        [$fields($text(['show_if' => ['field' => 'pick', 'equals' => 'a']]), $choice()), 'field 1 shows only after an earlier field'],
        [$fields($choice(), $text(['show_if' => ['field' => 'pick', 'equals' => 'a']])), null],
        [$fields($choice(), $text(['show_if' => ['field' => 'pick', 'equals' => 'c']])), 'field 2 depends on an option the earlier field does not have'],
        [$fields($choice(), $text(['show_if' => ['field' => 'pick', 'equals' => true]])), 'field 2 depends on an option the earlier field does not have'],
        [$fields($choice(), $text(['show_if' => ['field' => 'pick']])), 'field 2 has a show_if without exactly a field and a value'],
        [$fields($choice(), $text(['show_if' => ['field' => 'pick', 'equals' => 'a', 'or' => 'b']])), 'field 2 has a show_if without'],
        [$fields($choice(), $text(['show_if' => 'pick'])), 'field 2 has a show_if without'],
        [$fields($yes, $text(['show_if' => ['field' => 'yes', 'equals' => 'yes']])), 'field 2 depends on a yes/no field and needs true or false'],
        [$fields($yes, $text(['show_if' => ['field' => 'yes', 'equals' => false]])), null],
        [$fields($text(), $text(['key' => 'more', 'show_if' => ['field' => 'words', 'equals' => 'x']])), 'field 2 can depend only on a choice or a yes/no field'],
        [$fields($text(['show_if' => ['field' => 'words', 'equals' => 'x']])), 'field 1 shows only after an earlier field'],
    ];

    foreach ($cases as $i => [$schema, $problem]) {
        $found = qstProblem($schema);
        if ($problem === null) {
            expect($found)->toBeNull("case {$i}");
        } else {
            expect($found)->toBeString("case {$i}")->toStartWith($problem, "case {$i}");
        }
    }
    expect(DB::scalar('SELECT config.questionnaire_schema_problem(NULL)'))->toBe('the schema is an object with a list of fields')
        ->and(qstProblem([1, 2]))->toBe('the schema is an object with a list of fields');
});

it('refuses an unsound schema through the actions, in the database\'s words', function () {
    $outcome = qstAs($this->owner, function () {
        $created = qstThrown(fn () => app(CreateQuestionnaire::class)->handle($this->owner, 'broken', 'Broken one', ['fields' => []]));
        $q = app(CreateQuestionnaire::class)->handle($this->owner, 'sound', 'Sound one', qstSchema());
        $saved = qstThrown(fn () => app(SaveQuestionnaireDraft::class)->handle($this->owner, $q, ['fields' => [['key' => 'x', 'type' => 'file', 'label' => 'File']]]));
        $direct = qstThrown(fn () => DB::transaction(fn () => qstOwnerRead(fn () => DB::update("UPDATE config.questionnaire_versions SET schema = '{\"fields\": []}' WHERE questionnaire_id = ?", [$q]))));

        return [$created, $saved, $direct];
    });

    expect($outcome[0])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[0]->getMessage())->toBe('The questionnaire is not sound: a questionnaire has 1 to 50 fields.')
        ->and($outcome[1])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[1]->getMessage())->toBe('The questionnaire is not sound: field 1 needs a type of text, choice, date, yes_no or office.')
        ->and($outcome[2])->toBeInstanceOf(QueryException::class)
        ->and($outcome[2]->getMessage())->toContain('questionnaire_versions_schema_sound');
});

it('refuses staff who are not content owners, and names what is missing', function () {
    $former = qstStaff('Former Owner Qst', null);
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'content_owner', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$former->id, $this->granter, $this->approver]);
    $existing = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('existing', 'Existing one', ?) RETURNING id", [$this->owner->id]);

    foreach ([$this->officer, $former] as $user) {
        $thrown = qstAs($user, fn () => [
            qstThrown(fn () => app(CreateQuestionnaire::class)->handle($user, 'other', 'Other one', qstSchema())),
            qstThrown(fn () => app(SaveQuestionnaireDraft::class)->handle($user, $existing, qstSchema())),
            qstThrown(fn () => app(PublishQuestionnaire::class)->handle($user, $existing)),
            qstThrown(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('raw', 'Raw one', ?)", [$user->id]))),
            qstThrown(fn () => DB::transaction(fn () => DB::insert('INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by) VALUES (?, 1, ?::jsonb, ?)', [$existing, json_encode(qstSchema()), $user->id]))),
        ]);
        expect(array_map(fn (?Throwable $e) => $e === null ? null : $e::class, $thrown))->toBe([
            QuestionnaireChangeRefused::class, QuestionnaireChangeRefused::class, QuestionnaireChangeRefused::class,
            QueryException::class, QueryException::class,
        ]);
    }

    $missing = (string) DB::scalar('SELECT gen_random_uuid()');
    $outcome = qstAs($this->owner, fn () => [
        qstThrown(fn () => app(SaveQuestionnaireDraft::class)->handle($this->owner, $missing, qstSchema())),
        qstThrown(fn () => app(PublishQuestionnaire::class)->handle($this->owner, $missing)),
        qstThrown(fn () => app(PublishQuestionnaire::class)->handle($this->owner, $existing)),
        qstThrown(fn () => app(CreateQuestionnaire::class)->handle($this->owner, 'existing', 'Existing again', qstSchema())),
        qstThrown(fn () => app(CreateQuestionnaire::class)->handle($this->owner, 'Bad-Key', 'Bad key', qstSchema())),
        qstThrown(fn () => app(CreateQuestionnaire::class)->handle($this->owner, 'short_name', 'X', qstSchema())),
    ]);

    expect($outcome[0])->toBeInstanceOf(QuestionnaireNotFound::class)
        ->and($outcome[1])->toBeInstanceOf(QuestionnaireNotFound::class)
        ->and($outcome[2])->toBeInstanceOf(NoQuestionnaireDraft::class)
        ->and($outcome[3])->toBeInstanceOf(QuestionnaireKeyTaken::class)
        ->and($outcome[4])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[5])->toBeInstanceOf(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM config.questionnaire_versions'))->toBe(0);
});

it('never changes a published or retired version, and keeps one draft and one published', function () {
    $q = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('kept', 'Kept one', ?) RETURNING id", [$this->owner->id]);
    $schema = json_encode(qstSchema(), JSON_THROW_ON_ERROR);
    $insert = fn (int $version, string $status, ?string $published = null, ?string $retired = null): string => (string) DB::scalar(
        'INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at, retired_at)
         VALUES (?, ?, ?::jsonb, ?, ?, ?, ?::timestamptz, ?::timestamptz) RETURNING id',
        [$q, $version, $schema, $status, $this->owner->id, $published === null ? null : $this->owner->id, $published, $retired],
    );
    $retired = $insert(1, 'retired', '2026-01-01', '2026-02-01');
    $published = $insert(2, 'published', '2026-02-01');
    $draft = $insert(3, 'draft');
    $other = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('other_kept', 'Other one', ?) RETURNING id", [$this->owner->id]);

    $code = fn (string $sql, array $bindings = []): ?string => qstThrown(fn () => DB::transaction(fn () => DB::statement($sql, $bindings)))?->getCode();
    $changed = "jsonb_set(schema, '{fields,0,label}', '\"Changed\"')";

    expect($code("UPDATE config.questionnaire_versions SET schema = {$changed} WHERE id = ?", [$published]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET saved_at = now() WHERE id = ?', [$published]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET saved_by = ? WHERE id = ?', [$this->approver, $published]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET published_at = now() WHERE id = ?', [$published]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET published_by = ? WHERE id = ?', [$this->approver, $published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'draft', published_by = NULL, published_at = NULL WHERE id = ?", [$published]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET version = 9 WHERE id = ?', [$draft]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET questionnaire_id = ? WHERE id = ?', [$other, $draft]))->toBe('55000')
        ->and($code('UPDATE config.questionnaire_versions SET id = gen_random_uuid() WHERE id = ?', [$draft]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now(), schema = {$changed} WHERE id = ?", [$published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now(), saved_at = now() - interval '1 day' WHERE id = ?", [$published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now(), saved_by = ? WHERE id = ?", [$this->approver, $published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now(), published_at = now() WHERE id = ?", [$published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now(), published_by = ? WHERE id = ?", [$this->approver, $published]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'published', retired_at = NULL WHERE id = ?", [$retired]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET schema = {$changed} WHERE id = ?", [$retired]))->toBe('55000')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now() WHERE id = ?", [$draft]))->toBe('55000')
        ->and($code('DELETE FROM config.questionnaire_versions WHERE id = ?', [$published]))->toBe('55000')
        ->and($code('DELETE FROM config.questionnaire_versions WHERE id = ?', [$retired]))->toBe('55000')
        ->and($code('INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by) VALUES (?, 4, ?::jsonb, ?)', [$q, $schema, $this->owner->id]))->toBe('23505')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'published', published_by = saved_by, published_at = now() WHERE id = ?", [$draft]))->toBe('23505')
        ->and($code('INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by) VALUES (?, 2, ?::jsonb, ?)', [$other, '{}', $this->owner->id]))->toBe('23514')
        ->and($code('INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, saved_by) VALUES (?, 0, ?::jsonb, ?)', [$other, $schema, $this->owner->id]))->toBe('23514')
        ->and($code("INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by) VALUES (?, 1, ?::jsonb, 'published', ?)", [$other, $schema, $this->owner->id]))->toBe('23514')
        ->and($code("INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by) VALUES (?, 1, ?::jsonb, 'published', ?, ?)", [$other, $schema, $this->owner->id, $this->owner->id]))->toBe('23514')
        ->and($code("INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at) VALUES (?, 1, ?::jsonb, 'retired', ?, ?, now())", [$other, $schema, $this->owner->id, $this->owner->id]))->toBe('23514')
        ->and($code("INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, retired_at) VALUES (?, 1, ?::jsonb, 'draft', ?, now())", [$other, $schema, $this->owner->id]))->toBe('23514')
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired' WHERE id = ?", [$published]))->toBe('23514')
        ->and($code("UPDATE config.questionnaire_versions SET schema = {$changed}, saved_at = now() WHERE id = ?", [$draft]))->toBeNull()
        ->and($code("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now() WHERE id = ?", [$published]))->toBeNull()
        ->and($code('DELETE FROM config.questionnaire_versions WHERE id = ?', [$draft]))->toBeNull();
});

it('gives the citizen site the published version of an active category\'s questionnaire', function () {
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('asks', 'Asks questions') RETURNING id");
    $closed = (string) DB::scalar("INSERT INTO config.categories (key, name, active) VALUES ('closed_asks', 'Closed one', false) RETURNING id");
    $under = (string) DB::scalar("INSERT INTO config.categories (key, name, parent_id) VALUES ('under_closed', 'Under a closed one', ?) RETURNING id", [$closed]);
    $plain = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('plain', 'Asks nothing') RETURNING id");

    $outcome = qstAs($this->owner, function () use ($category, $closed, $under, $plain) {
        $q = app(CreateQuestionnaire::class)->handle($this->owner, 'asked', 'Asked one', qstSchema());
        foreach ([$category, $closed, $under] as $id) {
            app(UpdateCategory::class)->handle($this->owner, $id, ['questionnaire_id' => $q]);
        }
        $citizen = fn (string $id) => qstOwnerRead(function () use ($id) {
            DB::statement('SET LOCAL ROLE gms_citizen');
            $found = app(CitizenDirectory::class)->categoryQuestionnaire($id);
            DB::statement('SET LOCAL ROLE gms_staff');

            return $found;
        });
        $draftOnly = $citizen($category);
        $v1 = app(PublishQuestionnaire::class)->handle($this->owner, $q);
        $first = $citizen($category);
        app(SaveQuestionnaireDraft::class)->handle($this->owner, $q, qstSchema('Which office was it?'));
        $stillFirst = $citizen($category);
        $v2 = app(PublishQuestionnaire::class)->handle($this->owner, $q);

        return [$draftOnly, $v1, $first, $stillFirst, $v2, $citizen($category), $citizen($closed), $citizen($under),
            $citizen($plain), $citizen((string) DB::scalar('SELECT gen_random_uuid()'))];
    });

    expect($outcome[0])->toBeNull()
        ->and($outcome[2])->toEqual(['version_id' => $outcome[1], 'schema' => qstSchema()])
        ->and($outcome[3]['version_id'])->toBe($outcome[1])
        ->and($outcome[5]['version_id'])->toBe($outcome[4])
        ->and($outcome[5]['schema']['fields'][0]['label'])->toBe('Which office was it?')
        ->and($outcome[6])->toBeNull()
        ->and($outcome[7])->toBeNull()
        ->and($outcome[8])->toBeNull()
        ->and($outcome[9])->toBeNull();
});

it('lists each questionnaire with its versions and the categories that ask it', function () {
    $list = qstAs($this->owner, function () {
        $b = app(CreateQuestionnaire::class)->handle($this->owner, 'b_second', 'Second one', qstSchema());
        $a = app(CreateQuestionnaire::class)->handle($this->owner, 'a_first', 'First one', qstSchema());
        app(PublishQuestionnaire::class)->handle($this->owner, $a);
        app(SaveQuestionnaireDraft::class)->handle($this->owner, $a, qstSchema('Which office was it?'));
        foreach (['zeta', 'alpha'] as $key) {
            $id = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES (?, 'Synthetic category') RETURNING id", [$key]);
            app(UpdateCategory::class)->handle($this->owner, $id, ['questionnaire_id' => $a]);
        }

        return app(ListQuestionnaires::class)->handle($this->officer);
    });

    expect(array_column($list, 'key'))->toBe(['a_first', 'b_second'])
        ->and($list[0]['name'])->toBe('First one')
        ->and(array_map(fn (array $v) => [$v['version'], $v['status'], $v['published_at'] !== null, $v['retired_at']], $list[0]['versions']))
        ->toBe([[2, 'draft', false, null], [1, 'published', true, null]])
        ->and($list[0]['category_keys'])->toBe(['alpha', 'zeta'])
        ->and($list[1]['category_keys'])->toBe([])
        ->and(array_column($list[1]['versions'], 'status'))->toBe(['draft']);
});

it('lets staff and the worker read questionnaires, and writes go only through the functions', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $table = fn (string $role, string $table, string $privilege): bool => (bool) DB::scalar('SELECT has_table_privilege(?, ?, ?)', [$role, $table, $privilege]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        foreach (['config.create_questionnaire(text, text, jsonb, inet)', 'config.save_questionnaire_draft(uuid, jsonb, inet)',
            'config.publish_questionnaire(uuid, inet)', 'config.questionnaire_schema_problem(jsonb)'] as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        expect($can($role, 'citizen.category_questionnaire(uuid)'))->toBe($role === 'gms_citizen', $role);
        foreach (['config.questionnaires', 'config.questionnaire_versions'] as $name) {
            expect($table($role, $name, 'SELECT'))->toBe(in_array($role, ['gms_staff', 'gms_worker'], true), "{$role} {$name}");
            foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
                expect($table($role, $name, $privilege))->toBeFalse("{$role} {$privilege} {$name}");
            }
        }
        expect((bool) DB::scalar("SELECT has_column_privilege(?, 'config.categories', 'questionnaire_id', 'UPDATE')", [$role]))->toBe($role === 'gms_staff', $role);
    }

    $q = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('seen', 'Seen one', ?) RETURNING id", [$this->owner->id]);
    expect(test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT key FROM config.questionnaires WHERE id = ?', [$q])))->toBe('seen')
        ->and(qstAs($this->officer, fn () => DB::scalar('SELECT count(*) FROM config.questionnaires')))->toBe(1);
});
