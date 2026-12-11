<?php

use App\Actions\Directory\CitizenDirectory;
use App\Actions\Translation\ManageQuestionnaireTexts;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Questionnaires, part b: translated texts (D04; issue #258; Q96).
| Synthetic texts only; the Harari strings stand in for a human
| translator's work.
*/

function qtxStaff(string $name, ?string $role, ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $role, $locale === null ? 'region' : 'locale', $locale, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** A questionnaire version as the test's superuser. */
function qtxVersion(string $status = 'published', string $label = 'Which office?', int $version = 1, ?string $questionnaire = null): string
{
    $questionnaire ??= (string) DB::scalar(
        "INSERT INTO config.questionnaires (key, name, created_by) VALUES ('q_'||substr(md5(random()::text), 1, 8), 'Synthetic questions', ?) RETURNING id",
        [test()->granter],
    );
    $schema = ['fields' => [
        ['key' => 'office', 'type' => 'office', 'label' => $label, 'help' => 'Pick from the list.'],
        ['key' => 'delay', 'type' => 'choice', 'label' => 'How long?', 'options' => [['key' => 'days', 'label' => 'Days'], ['key' => 'weeks', 'label' => 'Weeks']]],
    ]];
    $published = $status === 'draft' ? null : '2026-01-01';

    return (string) DB::scalar(
        'INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at, retired_at)
         VALUES (?, ?, ?::jsonb, ?, ?, ?, ?::timestamptz, ?::timestamptz) RETURNING id',
        [$questionnaire, $version, json_encode($schema, JSON_THROW_ON_ERROR), $status, test()->granter,
            $published === null ? null : test()->granter, $published, $status === 'retired' ? '2026-02-01' : null],
    );
}

/** The SQLSTATE $callback raises, or null. */
function qtxCode(Closure $callback): ?string
{
    try {
        DB::transaction($callback);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

/** A translation stored directly by the test's superuser. */
function qtxStore(string $version, string $key, string $locale, string $text, string $source, ?string $approver = null): void
{
    DB::insert(
        'INSERT INTO config.questionnaire_texts (version_id, text_key, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ?::uuid IS NULL THEN NULL ELSE now() END)',
        [$version, $key, $locale, $text, $source, $approver === null ? 'draft' : 'approved', test()->granter, $approver, $approver],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qtx');
    $this->approver = $this->staff('Approver Qtx');
    $this->translator = qtxStaff('Translator Am Qtx', 'translator', 'am');
    $this->reviewer = qtxStaff('Reviewer Am Qtx', 'language_reviewer', 'am');
    $this->omTranslator = qtxStaff('Translator Om Qtx', 'translator', 'om');
    $this->officer = qtxStaff('Officer Qtx', 'case_officer');
});

it('lists every text of a version in form order, each missing at first', function () {
    $version = qtxVersion();

    $states = test()->asRole('gms_staff', $this->officer->id, fn () => app(ManageQuestionnaireTexts::class)->states($this->officer, $version, 'am'));

    expect($states)->toBe([
        ['key' => 'office.label', 'english' => 'Which office?', 'text' => null, 'state' => 'missing'],
        ['key' => 'office.help', 'english' => 'Pick from the list.', 'text' => null, 'state' => 'missing'],
        ['key' => 'delay.label', 'english' => 'How long?', 'text' => null, 'state' => 'missing'],
        ['key' => 'delay.option.days', 'english' => 'Days', 'text' => null, 'state' => 'missing'],
        ['key' => 'delay.option.weeks', 'english' => 'Weeks', 'text' => null, 'state' => 'missing'],
    ]);
});

it('takes a translator\'s draft and a second reviewer\'s approval, each on the audit chain', function () {
    $version = qtxVersion();
    $texts = app(ManageQuestionnaireTexts::class);

    $outcome = test()->asRole('gms_staff', $this->translator->id, function () use ($texts, $version) {
        $id = $texts->edit($this->translator, $version, 'office.label', 'am', '  የትኛው ቢሮ?  ', '192.0.2.20');
        $same = $texts->edit($this->translator, $version, 'office.label', 'am', 'የትኛው ቢሮ?');
        $draft = $texts->states($this->translator, $version, 'am')[0];
        $approved = $texts->approve($this->reviewer, $version, 'office.label', 'am');
        $again = $texts->approve($this->reviewer, $version, 'office.label', 'am');
        $afterApproval = $texts->states($this->reviewer, $version, 'am')[0];
        $texts->edit($this->reviewer, $version, 'delay.option.days', 'am', 'ቀናት');
        $reedited = $texts->edit($this->translator, $version, 'office.label', 'am', 'የትኛው ጽሕፈት ቤት?');
        DB::statement('RESET ROLE');

        return [$id, $same, $draft, $approved, $again, $afterApproval, $reedited,
            DB::selectOne('SELECT status, translated_by, approved_by FROM config.questionnaire_texts WHERE id = ?', [$id]),
            DB::select("SELECT action, actor_ref, actor_role, subject, data, source_ip::text AS ip FROM audit.events WHERE action LIKE 'translation.questionnaire_%' ORDER BY id")];
    });
    [$id, $same, $draft, $approved, $again, $afterApproval, $reedited, $row, $events] = $outcome;

    expect($same)->toBe($id)->and($approved)->toBe($id)->and($again)->toBe($id)->and($reedited)->toBe($id)
        ->and($draft)->toBe(['key' => 'office.label', 'english' => 'Which office?', 'text' => 'የትኛው ቢሮ?', 'state' => 'draft'])
        ->and($afterApproval['state'])->toBe('approved')
        ->and($row)->toEqual((object) ['status' => 'draft', 'translated_by' => $this->translator->id, 'approved_by' => null])
        ->and(array_map(fn (object $e) => [$e->action, $e->actor_ref, $e->actor_role], $events))->toBe([
            ['translation.questionnaire_edited', $this->translator->id, 'translator'],
            ['translation.questionnaire_approved', $this->reviewer->id, 'language_reviewer'],
            ['translation.questionnaire_edited', $this->reviewer->id, 'language_reviewer'],
            ['translation.questionnaire_edited', $this->translator->id, 'translator'],
        ])
        ->and($events[0]->subject)->toBe('config.questionnaire_texts:'.$id)
        ->and($events[0]->ip)->toBe('192.0.2.20/32')
        ->and(json_decode($events[0]->data, true))->toBe(['key' => 'office.label', 'locale' => 'am', 'version_id' => $version]);
});

it('refuses the wrong person, language, version or text', function () {
    $version = qtxVersion();
    $missing = (string) DB::scalar('SELECT gen_random_uuid()');
    $texts = app(ManageQuestionnaireTexts::class);
    $code = fn (StaffUser $user, Closure $call): ?string => test()->asRole('gms_staff', $user->id, fn () => qtxCode($call));
    $former = qtxStaff('Former Translator Qtx', null);
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'translator', 'locale', 'am', ?, ?, '2020-01-01', '2021-01-01')",
        [$former->id, $this->granter, $this->approver]);

    expect($code($this->officer, fn () => $texts->edit($this->officer, $version, 'office.label', 'am', 'ቢሮ')))->toBe('42501')
        ->and($code($former, fn () => $texts->edit($former, $version, 'office.label', 'am', 'ቢሮ')))->toBe('42501')
        ->and($code($this->omTranslator, fn () => $texts->edit($this->omTranslator, $version, 'office.label', 'am', 'ቢሮ')))->toBe('42501')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $version, 'office.label', 'en', 'Office')))->toBe('22023')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $version, 'office.title', 'am', 'ቢሮ')))->toBe('P0002')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $version, 'delay.option.months', 'am', 'ወራት')))->toBe('P0002')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $version, 'delay.help', 'am', 'እርዳታ')))->toBe('P0002')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $missing, 'office.label', 'am', 'ቢሮ')))->toBe('P0002')
        ->and($code($this->translator, fn () => $texts->edit($this->translator, $version, 'office.label', 'am', '   ')))->toBe('23514')
        ->and($code($this->reviewer, fn () => $texts->approve($this->reviewer, $version, 'office.label', 'am')))->toBe('P0002');

    qtxStore($version, 'office.label', 'am', 'ቢሮ', 'Which office?');
    DB::update('UPDATE config.questionnaire_texts SET translated_by = ? WHERE version_id = ?', [$this->reviewer->id, $version]);

    expect($code($this->translator, fn () => $texts->approve($this->translator, $version, 'office.label', 'am')))->toBe('42501')
        ->and($code($this->omTranslator, fn () => $texts->approve($this->omTranslator, $version, 'office.label', 'am')))->toBe('42501')
        ->and($code($this->reviewer, fn () => $texts->approve($this->reviewer, $version, 'office.label', 'am')))->toBe('42501')
        ->and($code($this->reviewer, fn () => DB::select("SELECT config.approve_questionnaire_text(?, 'office.label', NULL, NULL)", [$version])))->toBe('42501');
});

it('shows a translation only while its English is current', function () {
    $draft = qtxVersion('draft');
    $texts = app(ManageQuestionnaireTexts::class);

    $outcome = test()->asRole('gms_staff', $this->translator->id, function () use ($texts, $draft) {
        $texts->edit($this->translator, $draft, 'office.label', 'am', 'የትኛው ቢሮ?');
        DB::statement('RESET ROLE');
        DB::update("UPDATE config.questionnaire_versions SET schema = jsonb_set(schema, '{fields,0,label}', '\"Which office was it?\"') WHERE id = ?", [$draft]);
        DB::statement('SET LOCAL ROLE gms_staff');
        $state = $texts->states($this->reviewer, $draft, 'am')[0];
        $refused = qtxCode(fn () => $texts->approve($this->reviewer, $draft, 'office.label', 'am'));
        $redone = $texts->edit($this->translator, $draft, 'office.label', 'am', 'የትኛው ቢሮ ነበር?');
        $approved = $texts->approve($this->reviewer, $draft, 'office.label', 'am');

        return [$state, $refused, $redone, $approved, $texts->states($this->reviewer, $draft, 'am')[0]['state']];
    });

    expect($outcome[0])->toBe(['key' => 'office.label', 'english' => 'Which office was it?', 'text' => 'የትኛው ቢሮ?', 'state' => 'stale'])
        ->and($outcome[1])->toBe('22023')
        ->and($outcome[3])->toBe($outcome[2])
        ->and($outcome[4])->toBe('approved');
});

it('gives the citizen site the approved, current texts of a published or retired version in the visitor\'s language', function () {
    $published = qtxVersion();
    $questionnaire = (string) DB::scalar('SELECT questionnaire_id FROM config.questionnaire_versions WHERE id = ?', [$published]);
    $retired = qtxVersion('retired', 'Which office, then?', 2, $questionnaire);
    $draft = qtxVersion('draft', 'Which office?', 3, $questionnaire);
    $reviewer = $this->reviewer->id;

    qtxStore($published, 'office.label', 'am', 'የትኛው ቢሮ?', 'Which office?', $reviewer);
    qtxStore($published, 'delay.label', 'am', 'ምን ያህል?', 'How long?', $reviewer);
    qtxStore($published, 'office.label', 'har', 'Synthetic har office', 'Which office?', $reviewer);
    qtxStore($published, 'delay.option.days', 'har', 'Synthetic har days', 'Days');
    qtxStore($published, 'office.help', 'am', 'ከዝርዝሩ ይምረጡ', 'Pick from the old list.', $reviewer);
    qtxStore($published, 'delay.option.weeks', 'om', 'Torbanoota', 'Weeks', $reviewer);
    qtxStore($retired, 'office.label', 'am', 'የትኛው ቢሮ ታዲያ?', 'Which office, then?', $reviewer);
    qtxStore($draft, 'office.label', 'am', 'የትኛው ቢሮ?', 'Which office?', $reviewer);

    $read = fn (string $version, string $locale) => test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->questionnaireTexts($version, $locale));

    expect($read($published, 'am'))->toBe([
        'delay.label' => ['text' => 'ምን ያህል?', 'lang' => 'am'],
        'office.label' => ['text' => 'የትኛው ቢሮ?', 'lang' => 'am'],
    ])
        ->and($read($published, 'har'))->toBe([
            'delay.label' => ['text' => 'ምን ያህል?', 'lang' => 'am'],
            'office.label' => ['text' => 'Synthetic har office', 'lang' => 'har'],
        ])
        ->and($read($published, 'om'))->toBe(['delay.option.weeks' => ['text' => 'Torbanoota', 'lang' => 'om']])
        ->and($read($published, 'en'))->toBe([])
        ->and($read($retired, 'am'))->toBe(['office.label' => ['text' => 'የትኛው ቢሮ ታዲያ?', 'lang' => 'am']])
        ->and($read($draft, 'am'))->toBe([])
        ->and($read((string) DB::scalar('SELECT gen_random_uuid()'), 'am'))->toBe([]);
});

it('keeps each translation whole and second-person approved', function () {
    $version = qtxVersion();
    $insert = fn (string $key, string $locale, string $text, string $status, ?string $by, ?string $approver, ?string $at) => qtxCode(fn () => DB::insert(
        'INSERT INTO config.questionnaire_texts (version_id, text_key, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
        [$version, $key, $locale, $text, 'x', $status, $by ?? $this->translator->id, $approver, $at],
    ));
    $t = $this->translator->id;
    $r = $this->reviewer->id;

    expect($insert('office.label', 'am', 'ቢሮ', 'approved', $t, $r, '2026-01-01'))->toBeNull()
        ->and($insert('office.label', 'am', 'ቢሮ', 'draft', $t, null, null))->toBe('23505')
        ->and($insert('delay.option.days', 'am', 'ቀናት', 'draft', $t, null, null))->toBeNull()
        ->and($insert('delay.option.days', 'om', 'Guyyaa', 'approved', $t, $t, '2026-01-01'))->toBe('23514')
        ->and($insert('delay.option.days', 'om', 'Guyyaa', 'approved', $t, null, null))->toBe('23514')
        ->and($insert('delay.option.days', 'om', 'Guyyaa', 'draft', $t, $r, '2026-01-01'))->toBe('23514')
        ->and($insert('delay.option.days', 'om', 'Guyyaa', 'approved', $t, $r, null))->toBe('23514')
        ->and($insert('delay.option.days', 'en', 'Days', 'draft', $t, null, null))->toBe('23514')
        ->and($insert('delay.option.days', 'om', ' Guyyaa', 'draft', $t, null, null))->toBe('23514')
        ->and($insert('delay.option.days', 'om', str_repeat('g', 501), 'draft', $t, null, null))->toBe('23514')
        ->and($insert('delay.title', 'om', 'Guyyaa', 'draft', $t, null, null))->toBe('23514')
        ->and($insert('Delay.label', 'om', 'Guyyaa', 'draft', $t, null, null))->toBe('23514')
        ->and($insert('delay.option.', 'om', 'Guyyaa', 'draft', $t, null, null))->toBe('23514')
        ->and($insert('delay.label', 'om', str_repeat('g', 500), 'draft', $t, null, null))->toBeNull();
});

it('lets staff and the worker read the texts, the citizen site only its own, and nobody write them directly', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $table = fn (string $role, string $privilege): bool => (bool) DB::scalar("SELECT has_table_privilege(?, 'config.questionnaire_texts', ?)", [$role, $privilege]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        foreach (['config.edit_questionnaire_text(uuid, text, text, text, inet)', 'config.approve_questionnaire_text(uuid, text, text, inet)',
            'config.questionnaire_text_states(uuid, text)'] as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        expect($can($role, 'config.questionnaire_text_keys(uuid)'))->toBeFalse($role)
            ->and($can($role, 'citizen.questionnaire_texts(uuid, text[])'))->toBe($role === 'gms_citizen', $role)
            ->and($table($role, 'SELECT'))->toBe(in_array($role, ['gms_staff', 'gms_worker'], true), $role);
        foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            expect($table($role, $privilege))->toBeFalse("{$role} {$privilege}");
        }
    }

    $version = qtxVersion();
    qtxStore($version, 'office.label', 'am', 'ቢሮ', 'Which office?');
    expect(test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT text FROM config.questionnaire_texts')))->toBe('ቢሮ')
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM config.questionnaire_texts')))->toBe(1);
});

it('keeps each language, text and translator apart', function () {
    $version = qtxVersion('draft');
    $texts = app(ManageQuestionnaireTexts::class);

    $outcome = test()->asRole('gms_staff', $this->translator->id, function () use ($texts, $version) {
        $otherLanguage = qtxCode(fn () => $texts->edit($this->translator, $version, 'office.label', 'om', 'Waajjira'));
        $texts->edit($this->translator, $version, 'office.label', 'am', 'የትኛው ቢሮ?');
        $texts->edit($this->translator, $version, 'delay.label', 'am', 'ምን ያህል?');
        $texts->approve($this->reviewer, $version, 'office.label', 'am');
        $states = array_column($texts->states($this->reviewer, $version, 'am'), 'state', 'key');
        $omStates = array_column($texts->states($this->reviewer, $version, 'om'), 'state', 'key');

        // a reviewer who changes the text becomes its translator, and cannot approve it
        $texts->edit($this->reviewer, $version, 'delay.label', 'am', 'ስንት ጊዜ?');
        $ownText = qtxCode(fn () => $texts->approve($this->reviewer, $version, 'delay.label', 'am'));

        // the same text again, once the English changed, is checked against the new English
        DB::statement('RESET ROLE');
        DB::update("UPDATE config.questionnaire_versions SET schema = jsonb_set(schema, '{fields,0,label}', '\"Which office was it?\"') WHERE id = ?", [$version]);
        DB::statement('SET LOCAL ROLE gms_staff');
        $before = $texts->states($this->reviewer, $version, 'am')[0]['state'];
        $texts->edit($this->translator, $version, 'office.label', 'am', 'የትኛው ቢሮ?');
        $after = $texts->states($this->reviewer, $version, 'am')[0]['state'];

        return [$otherLanguage, $states, $omStates, $ownText, $before, $after];
    });

    expect($outcome[0])->toBe('42501')
        ->and($outcome[1])->toMatchArray(['office.label' => 'approved', 'delay.label' => 'draft'])
        ->and(array_unique(array_values($outcome[2])))->toBe(['missing'])
        ->and($outcome[3])->toBe('42501')
        ->and($outcome[4])->toBe('stale')
        ->and($outcome[5])->toBe('draft');
});
