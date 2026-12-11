<?php

use App\Actions\Intake\AnswerErrors;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Questionnaires, part c: a case's answers are checked against the version
| it is filed with (D04; issue #260; Q97). Synthetic questions, offices and
| complaints only. Filings run as gms_citizen through
| citizen.register_case, as on the citizen site.
*/

const QAN_WOREDA = '00000000-0000-7000-8000-0000000260a1';

/** A questionnaire, as the test's superuser. */
function qanQuestionnaire(string $key): string
{
    return (string) DB::scalar(
        "INSERT INTO config.questionnaires (key, name, created_by) VALUES (?, 'Synthetic questions', ?) RETURNING id",
        [$key, test()->granter],
    );
}

/** A version of $questionnaire with the test schema. */
function qanVersion(string $questionnaire, int $version, string $status): string
{
    $schema = ['fields' => [
        ['key' => 'kind', 'type' => 'choice', 'label' => 'Which service?', 'required' => true,
            'options' => [['key' => 'water', 'label' => 'Water'], ['key' => 'roads', 'label' => 'Roads']]],
        ['key' => 'office', 'type' => 'office', 'label' => 'Which office?'],
        ['key' => 'since', 'type' => 'date', 'label' => 'Since when?'],
        ['key' => 'urgent', 'type' => 'yes_no', 'label' => 'Is it urgent?', 'required' => true],
        ['key' => 'detail', 'type' => 'text', 'label' => 'Why is it urgent?', 'required' => true,
            'show_if' => ['field' => 'urgent', 'equals' => true]],
        ['key' => 'water_area', 'type' => 'text', 'label' => 'Which area has no water?',
            'show_if' => ['field' => 'kind', 'equals' => 'water']],
        ['key' => 'note', 'type' => 'text', 'label' => 'Anything else?', 'required' => false],
    ]];
    $published = $status === 'draft' ? null : '2026-01-01';

    return (string) DB::scalar(
        'INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at, retired_at)
         VALUES (?, ?, ?::jsonb, ?, ?, ?, ?::timestamptz, ?::timestamptz) RETURNING id',
        [$questionnaire, $version, json_encode($schema, JSON_THROW_ON_ERROR), $status, test()->granter,
            $published === null ? null : test()->granter, $published, $status === 'retired' ? '2026-02-01' : null],
    );
}

function qanCategory(string $key, ?string $questionnaire, bool $active = true): string
{
    return (string) DB::scalar(
        'INSERT INTO config.categories (key, name, active, questionnaire_id) VALUES (?, ?, ?, ?) RETURNING id',
        [$key, 'Synthetic '.$key, $active, $questionnaire],
    );
}

/** The answers that fit the published version, as a map. */
function qanAnswers(array $overrides = []): array
{
    return array_filter($overrides + [
        'kind' => 'water',
        'office' => test()->office,
        'since' => '2026-10-01',
        'urgent' => true,
        'detail' => 'No water for three weeks.',
        'water_area' => 'Synthetic kebele 01',
    ], fn (mixed $v): bool => $v !== '__omit');
}

/** A filing payload for citizen.register_case. */
function qanPayload(array $answers, array $overrides = []): array
{
    $list = [];
    foreach ($answers as $key => $value) {
        $list[] = ['key' => $key, 'value' => $value];
    }

    return $overrides + [
        'identity_mode' => 'anonymous', 'channel' => 'web', 'locale' => 'en',
        'description' => 'Synthetic test complaint.', 'description_language' => 'en',
        'woreda_id' => QAN_WOREDA,
        'category_id' => test()->category, 'questionnaire_version_id' => test()->version,
        'answers' => $list,
    ];
}

/**
 * File $payload as gms_citizen in a savepoint that is always rolled back.
 * Returns the SQLSTATE and message ('' when filed) and what $then returns
 * after a filing, as the superuser.
 *
 * @return array{code: string, message: string, then: mixed}
 */
function qanFile(array $payload, ?Closure $then = null): array
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        $row = DB::selectOne('SELECT case_id FROM citizen.register_case(?::jsonb, ?, ?)', [
            json_encode($payload, JSON_THROW_ON_ERROR), 'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
        ]);
        DB::statement('RESET ROLE');
        $result = ['code' => '', 'message' => '', 'then' => $then === null ? null : $then((string) $row->case_id)];
    } catch (QueryException $e) {
        $result = ['code' => (string) $e->getCode(), 'message' => (string) AnswerErrors::reason($e), 'then' => null];
    }
    DB::rollBack();

    return $result;
}

/** The SQLSTATE and reason of a statement as the superuser, in a savepoint; '' when it passes. */
function qanState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();

    try {
        DB::statement($sql, $bindings);
        $state = '';
    } catch (QueryException $e) {
        $state = $e->getCode().' '.AnswerErrors::reason($e);
    }
    DB::rollBack();

    return $state;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qan');
    $this->approver = $this->staff('Approver Qan');
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-QAN', 'Synthetic woreda', 'urban')", [QAN_WOREDA]);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-QAN-A', 'Synthetic office A') RETURNING id");
    $this->closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-QAN-B', 'Synthetic office B', false) RETURNING id");

    $this->questionnaire = qanQuestionnaire('qan_water');
    $this->retired = qanVersion($this->questionnaire, 1, 'retired');
    $this->version = qanVersion($this->questionnaire, 2, 'published');
    $this->draft = qanVersion($this->questionnaire, 3, 'draft');
    $this->category = qanCategory('qan_water', $this->questionnaire);

    $this->other = qanQuestionnaire('qan_other');
    $this->otherVersion = qanVersion($this->other, 1, 'published');
    $this->unpublished = qanQuestionnaire('qan_unpublished');
    qanVersion($this->unpublished, 1, 'draft');
});

it('files a case whose answers fit the published version, and keeps them as given', function () {
    $filed = qanFile(qanPayload(qanAnswers(['note' => 'Synthetic note.'])), fn (string $case) => [
        DB::scalar('SELECT questionnaire_version_id FROM cases.cases WHERE id = ?', [$case]),
        DB::select('SELECT question_key, value FROM cases.case_answers WHERE case_id = ? ORDER BY question_key', [$case]),
    ]);

    expect($filed['code'])->toBe('')
        ->and($filed['then'][0])->toBe($this->version)
        ->and(array_map(fn (object $a): array => [$a->question_key, json_decode($a->value, true)], $filed['then'][1]))->toBe([
            ['detail', 'No water for three weeks.'],
            ['kind', 'water'],
            ['note', 'Synthetic note.'],
            ['office', $this->office],
            ['since', '2026-10-01'],
            ['urgent', true],
            ['water_area', 'Synthetic kebele 01'],
        ]);
});

it('accepts each type at its limits', function () {
    $today = (string) DB::scalar("SELECT (now() AT TIME ZONE 'Africa/Addis_Ababa')::date");

    foreach ([
        ['since' => $today],
        ['since' => '1990-02-28'],
        ['detail' => str_repeat('x', 2000)],
        ['detail' => 'x'],
        ['detail' => 'ውሃ የለም።'],
        ['kind' => 'roads', 'water_area' => '__omit'],
    ] as $answers) {
        expect(qanFile(qanPayload(qanAnswers($answers)))['code'])->toBe('', json_encode($answers, JSON_THROW_ON_ERROR));
    }
});

it('refuses an answer that does not fit its question', function (Closure $answers, string $reason) {
    $filed = qanFile(qanPayload(qanAnswers($answers())));

    expect($filed)->toBe(['code' => '23514', 'message' => 'answers: '.$reason, 'then' => null]);
})->with([
    'an unknown question' => [fn () => ['colour' => 'red'], 'colour is not a question of this questionnaire'],
    'a dotted key' => [fn () => ['service.kind' => 'water'], 'service.kind is not a question of this questionnaire'],
    'a null' => [fn () => ['note' => null], 'note needs a trimmed text of 1 to 2000 characters'],
    'an untrimmed text' => [fn () => ['detail' => ' No water. '], 'detail needs a trimmed text of 1 to 2000 characters'],
    'an empty text' => [fn () => ['detail' => ''], 'detail needs a trimmed text of 1 to 2000 characters'],
    'a long text' => [fn () => ['detail' => str_repeat('x', 2001)], 'detail needs a trimmed text of 1 to 2000 characters'],
    'a number for a text' => [fn () => ['detail' => 12], 'detail needs a trimmed text of 1 to 2000 characters'],
    'an unknown option' => [fn () => ['kind' => 'power'], 'kind needs one of its options'],
    'an option label' => [fn () => ['kind' => 'Water'], 'kind needs one of its options'],
    'a list for a choice' => [fn () => ['kind' => ['water']], 'kind needs one of its options'],
    'a text for yes or no' => [fn () => ['urgent' => 'true'], 'urgent needs yes or no'],
    'a number for yes or no' => [fn () => ['urgent' => 1], 'urgent needs yes or no'],
    'a future date' => [fn () => ['since' => (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1)::text")], 'since needs a date that is not in the future'],
    'an impossible date' => [fn () => ['since' => '2026-02-30'], 'since needs a date that is not in the future'],
    'a month out of range' => [fn () => ['since' => '2026-13-01'], 'since needs a date that is not in the future'],
    'another date format' => [fn () => ['since' => '30/11/2026'], 'since needs a date that is not in the future'],
    'a date with a time' => [fn () => ['since' => '2026-10-01T10:00'], 'since needs a date that is not in the future'],
    'a number for a date' => [fn () => ['since' => 20261001], 'since needs a date that is not in the future'],
    'a closed office' => [fn () => ['office' => test()->closedOffice], 'office needs an office from the list'],
    'an unknown office' => [fn () => ['office' => '00000000-0000-7000-8000-0000000260ff'], 'office needs an office from the list'],
    'not an office id' => [fn () => ['office' => 'OFF-QAN-A'], 'office needs an office from the list'],
    'an office id in capitals' => [fn () => ['office' => strtoupper(test()->office)], 'office needs an office from the list'],
    'an office id with more' => [fn () => ['office' => test()->office.'0'], 'office needs an office from the list'],
]);

it('needs every required question that is shown, and none that is hidden', function (array $answers, string $code, string $reason) {
    $filed = qanFile(qanPayload(qanAnswers($answers)));

    expect([$filed['code'], $filed['message']])->toBe([$code, $reason === '' ? '' : 'answers: '.$reason]);
})->with([
    'a required choice left out' => [['kind' => '__omit', 'water_area' => '__omit'], '23514', 'kind needs an answer'],
    'a required yes or no left out' => [['urgent' => '__omit', 'detail' => '__omit'], '23514', 'urgent needs an answer'],
    'a required text shown by yes' => [['detail' => '__omit'], '23514', 'detail needs an answer'],
    'a text hidden by no' => [['urgent' => false], '23514', 'detail is not asked with these answers'],
    'no text when hidden by no' => [['urgent' => false, 'detail' => '__omit'], '', ''],
    'a text hidden by another option' => [['kind' => 'roads'], '23514', 'water_area is not asked with these answers'],
    'an optional text shown and left out' => [['water_area' => '__omit'], '', ''],
    'optional questions left out' => [['office' => '__omit', 'since' => '__omit'], '', ''],
]);

it('refuses a hidden answer when the question it hangs on is not answered', function () {
    // A schema where the choice is optional: its dependant is hidden while it is unanswered.
    DB::update('UPDATE config.questionnaire_versions SET schema = jsonb_set(schema, \'{fields,0,required}\', \'false\') WHERE id = ?', [$this->draft]);
    DB::update("UPDATE config.questionnaire_versions SET status = 'retired', retired_at = now() WHERE id = ?", [$this->version]);
    DB::update("UPDATE config.questionnaire_versions SET status = 'published', published_by = ?, published_at = now() WHERE id = ?", [$this->granter, $this->draft]);

    $payload = qanPayload(qanAnswers(['kind' => '__omit']), ['questionnaire_version_id' => $this->draft]);
    expect(qanFile($payload)['message'])->toBe('answers: water_area is not asked with these answers')
        ->and(qanFile(qanPayload(qanAnswers(['kind' => '__omit', 'water_area' => '__omit']), ['questionnaire_version_id' => $this->draft]))['code'])->toBe('');
});

it('files with the published version of the category\'s questionnaire only', function (Closure $overrides, string $reason) {
    $filed = qanFile(qanPayload(qanAnswers(), $overrides()));

    expect($filed)->toBe(['code' => '23514', 'message' => 'questionnaire: '.$reason, 'then' => null]);
})->with([
    'no category' => [fn () => ['category_id' => null], 'a case with a questionnaire needs a known category'],
    'an unknown category' => [fn () => ['category_id' => '00000000-0000-7000-8000-0000000260c9'], 'a case with a questionnaire needs a known category'],
    'a closed category' => [fn () => ['category_id' => qanCategory('qan_closed', test()->questionnaire, false)], 'this category is no longer offered'],
    'a category without questions' => [fn () => ['category_id' => qanCategory('qan_none', null)], 'this is not the questionnaire of the category'],
    'another questionnaire' => [fn () => ['questionnaire_version_id' => test()->otherVersion], 'this is not the questionnaire of the category'],
    'an unknown version' => [fn () => ['questionnaire_version_id' => '00000000-0000-7000-8000-0000000260d9'], 'this is not the questionnaire of the category'],
    'a retired version' => [fn () => ['questionnaire_version_id' => test()->retired], 'the questions have changed; load them again'],
    'a draft' => [fn () => ['questionnaire_version_id' => test()->draft], 'the questions have changed; load them again'],
    'no version where one is published' => [fn () => ['questionnaire_version_id' => null, 'answers' => []], 'this category asks questions; answer its published version'],
]);

it('files without a version where the category asks no published questions, unchecked as before', function (Closure $category) {
    $filed = qanFile(qanPayload(['service.kind' => 'water', 'service.months' => 3], [
        'category_id' => $category(), 'questionnaire_version_id' => null,
    ]), fn (string $case) => DB::scalar('SELECT count(*) FROM cases.case_answers WHERE case_id = ?', [$case]));

    expect($filed['code'])->toBe('')->and($filed['then'])->toBe(2);
})->with([
    'no category' => [fn () => null],
    'a category not yet in the list' => [fn () => '00000000-0000-7000-8000-0000000260c8'],
    'a category without questions' => [fn () => qanCategory('qan_plain', null)],
    'a questionnaire only in draft' => [fn () => qanCategory('qan_draft', test()->unpublished)],
    'a closed category without questions' => [fn () => qanCategory('qan_old', null, false)],
]);

it('keeps the version a case was filed with, and its answers as filed', function () {
    $case = qanFile(qanPayload(qanAnswers()), function (string $case) {
        return [
            qanState('UPDATE cases.cases SET questionnaire_version_id = ? WHERE id = ?', [$this->otherVersion, $case]),
            qanState('UPDATE cases.cases SET questionnaire_version_id = NULL WHERE id = ?', [$case]),
            qanState('UPDATE cases.cases SET questionnaire_version_id = questionnaire_version_id, category_id = NULL WHERE id = ?', [$case]),
            qanState("INSERT INTO cases.case_answers (case_id, question_key, value) VALUES (?, 'note', '\"Later.\"')", [$case]),
            qanState("UPDATE cases.case_answers SET value = '\"roads\"' WHERE case_id = ? AND question_key = 'kind'", [$case]),
            qanState("UPDATE cases.case_answers SET value = value WHERE case_id = ? AND question_key = 'kind'", [$case]),
            qanState('DELETE FROM cases.case_answers WHERE case_id = ?', [$case]),
        ];
    });

    $refusedLater = "23514 answers: a case's answers are given when it is filed";
    expect($case['then'])->toBe([
        '23514 questionnaire: a case keeps the version it was filed with',
        '23514 questionnaire: a case keeps the version it was filed with',
        '',
        $refusedLater,
        $refusedLater,
        $refusedLater,
        '',
    ]);

    // A case filed without a version is not held to it.
    $plain = qanFile(qanPayload(['service.kind' => 'water'], ['category_id' => null, 'questionnaire_version_id' => null]), fn (string $case) => [
        qanState("INSERT INTO cases.case_answers (case_id, question_key, value) VALUES (?, 'service.more', '1')", [$case]),
        qanState("UPDATE cases.case_answers SET value = '\"roads\"' WHERE case_id = ?", [$case]),
    ]);
    expect($plain['then'])->toBe(['', '']);
});

it('checks the answers of a case filed at a desk the same way', function () {
    $clerk = test()->staff('Clerk Qan');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'intake_clerk', 'office', ?, ?, ?)",
        [$clerk, $this->office, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$clerk, $this->office]);
    $form = fn (array $answers): Submission => new Submission(
        channel: 'assisted', locale: 'om', description: 'Synthetic complaint taken at the desk.', descriptionLanguage: 'om',
        categoryId: $this->category, questionnaireVersionId: $this->version, answers: $answers, atDesk: true,
    );
    $file = fn (array $answers) => app(RegisterAssistedCase::class)->handle(
        StaffUser::query()->findOrFail($clerk), $form($answers), '492107', $this->office, true, null, '192.0.2.126',
    );

    $thrown = null;
    try {
        DB::transaction(fn () => $file(qanAnswers(['urgent' => false])));
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }
    expect($thrown?->getMessage())->toBe('The answers do not fit the questionnaire (answers: detail is not asked with these answers).');

    $registered = $file(qanAnswers());
    expect(DB::scalar('SELECT count(*) FROM cases.case_answers WHERE case_id = ?', [$registered->caseId]))->toBe(6);
});

it('answers a citizen whose answers do not fit with an error on answers, in their language', function () {
    $body = fn (array $answers): array => [
        'description' => 'Synthetic test complaint: the water office has not answered for three months.',
        'description_language' => 'en', 'pin' => '492107', 'woreda_id' => QAN_WOREDA,
        'category_id' => $this->category, 'questionnaire_version_id' => $this->version, 'answers' => $answers,
    ];

    $closedCategory = qanCategory('qan_api_closed', $this->questionnaire, false);

    // Each in its own transaction: a refused filing aborts the one it runs in.
    $post = fn (string $lang, array $body) => $this->asRole('gms_citizen', null, fn () => $this->postJson("/api/v1/cases?lang={$lang}", $body));
    $bad = $post('am', $body(qanAnswers(['kind' => 'power'])));
    $closed = $post('en', ['category_id' => $closedCategory] + $body(qanAnswers()));
    $good = $post('en', $body(qanAnswers()));

    $bad->assertStatus(422)->assertJsonPath('errors.answers.0', json_decode((string) file_get_contents(lang_path('am.json')), true)['api.filing.answers']);
    $closed->assertStatus(422)->assertJsonPath('errors.answers.0', 'Some answers do not fit the questions. Load the questions again and check your answers.');
    $good->assertStatus(201);
});

it('reads only the questionnaire refusals out of a database error', function () {
    $error = fn (string $state, string $message): QueryException => new QueryException(
        'pgsql', 'SELECT 1', [], new class($state, $message) extends PDOException
        {
            public function __construct(string $state, string $message)
            {
                parent::__construct($message);
                $this->code = $state;
                $this->errorInfo = [$state, 7, $message];
            }
        },
    );

    expect(AnswerErrors::reason($error('23514', "ERROR:  answers: kind needs an answer\nCONTEXT:  PL/pgSQL function")))->toBe('answers: kind needs an answer')
        ->and(AnswerErrors::reason($error('23514', 'ERROR:  questionnaire: this category is no longer offered')))->toBe('questionnaire: this category is no longer offered')
        ->and(AnswerErrors::reason($error('23514', 'ERROR:  new row violates check constraint "case_answers_question_key_check"')))->toBeNull()
        ->and(AnswerErrors::reason($error('22023', 'ERROR:  answers must be a list')))->toBeNull()
        ->and(AnswerErrors::reason($error('22023', 'ERROR:  answers: kind needs an answer')))->toBeNull();
});
