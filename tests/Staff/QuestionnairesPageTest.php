<?php

use App\Actions\Config\ReadQuestionnaireSchema;
use App\Filament\Admin\Pages\QuestionnairesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D04 questionnaires page (issue #436; Q95), over ListQuestionnaires,
| CreateQuestionnaire, SaveQuestionnaireDraft and PublishQuestionnaire
| (#256). Fixtures by the test superuser; the site itself as gms_staff.
| Synthetic questionnaires only.
*/

/** @param  list<string>  $roles */
function qnpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-qnp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** @return list<string> the titles and bodies of every notification sent so far */
function qnpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function qnpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * Every version of the questionnaire with $key, oldest first, as
 * "vN status schema".
 *
 * @return list<string>
 */
function qnpVersions(string $key): array
{
    /** @var list<object{version: int, status: string, schema: string}> $rows */
    $rows = qnpOwner(fn (): array => DB::select(
        'SELECT v.version, v.status, v.schema::text AS schema
           FROM config.questionnaire_versions v JOIN config.questionnaires q ON q.id = v.questionnaire_id
          WHERE q.key = ? ORDER BY v.version',
        [$key],
    ));

    return array_map(fn (object $r): string => "v{$r->version} {$r->status} {$r->schema}", $rows);
}

/** @param  array<string, mixed>  $schema */
function qnpJson(array $schema): string
{
    return (string) qnpOwner(fn (): mixed => DB::scalar('SELECT ?::jsonb::text', [json_encode($schema, JSON_THROW_ON_ERROR)]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qnp');
    $this->approver = $this->staff('Approver Qnp');
    $this->owner = qnpStaff('owner.qnp@gms.invalid', ['content_owner']);
    $this->admin = qnpStaff('admin.qnp@gms.invalid', ['administrator']);
    $this->landSchema = ['fields' => [
        ['key' => 'owner', 'type' => 'yes_no', 'label' => 'Do you own the plot?', 'required' => true],
        ['key' => 'kind', 'type' => 'choice', 'label' => 'What kind of plot?', 'options' => [['key' => 'farm', 'label' => 'Farm'], ['key' => 'house', 'label' => 'House']], 'show_if' => ['field' => 'owner', 'equals' => true]],
        ['key' => 'size', 'type' => 'choice', 'label' => 'How big?', 'options' => [['key' => 'small', 'label' => 'Small'], ['key' => 'large', 'label' => 'Large']], 'show_if' => ['field' => 'owner', 'equals' => false]],
        ['key' => 'when', 'type' => 'date', 'label' => 'When did it start?', 'help' => 'Roughly is fine.'],
        ['key' => 'where', 'type' => 'office', 'label' => 'Which office?', 'show_if' => ['field' => 'kind', 'equals' => 'house']],
    ]];
    $questionnaire = fn (string $key, string $name): string => (string) DB::scalar(
        'INSERT INTO config.questionnaires (key, name, created_by) VALUES (?, ?, ?) RETURNING id',
        [$key, $name, $this->owner->id],
    );
    $version = function (string $questionnaire, int $number, string $status, array $schema): void {
        DB::insert(
            'INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at, retired_at)
             VALUES (?, ?, ?::jsonb, ?, ?, ?, ?, ?)',
            [$questionnaire, $number, json_encode($schema, JSON_THROW_ON_ERROR), $status, $this->owner->id,
                $status === 'draft' ? null : $this->owner->id, $status === 'draft' ? null : now(), $status === 'retired' ? now() : null],
        );
    };
    $this->land = $questionnaire('qnp_land', 'Synthetic land questions');
    $version($this->land, 1, 'retired', ['fields' => [['key' => 'plot', 'type' => 'text', 'label' => 'Which plot?']]]);
    $version($this->land, 2, 'published', $this->landSchema);
    $this->water = $questionnaire('qnp_water', 'Synthetic water questions');
    $version($this->water, 1, 'published', ['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well?']]]);
    $version($this->water, 2, 'draft', ['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well is it?', 'required' => true]]]);
    DB::insert("INSERT INTO config.categories (key, name, questionnaire_id) VALUES ('qnp_cat_land', 'Synthetic land Qnp', ?)", [$this->land]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return QuestionnairesPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/questionnaires')->assertForbidden();
});

it('lists every questionnaire with its versions and the categories that ask it', function () {
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->assertSeeInOrder(['qnp_land', 'Synthetic land questions', 'v1 retired · v2 published', 'qnp_cat_land', 'qnp_water', 'Synthetic water questions', 'v1 published · v2 draft'])
        ->assertTableActionHidden('publish', $this->land)
        ->assertTableActionVisible('publish', $this->water)
        ->assertTableActionVisible('edit', $this->land);
});

it('makes a questionnaire with its first draft, and shows it at once', function () {
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->callAction('create', data: ['key' => 'qnp_roads', 'name' => ' Synthetic road questions ', 'fields' => [
            ['key' => 'damaged', 'type' => 'yes_no', 'label' => ' Is the road damaged? ', 'help' => '  ', 'required' => true, 'show_if_field' => '', 'show_if_equals' => ''],
            ['key' => 'road', 'type' => 'choice', 'label' => 'Which road?', 'help' => ' Pick the nearest. ', 'required' => false,
                'options' => [['key' => 'north', 'label' => ' North '], ['key' => 'south', 'label' => 'South']], 'show_if_field' => 'damaged', 'show_if_equals' => 'yes'],
            ['key' => 'other', 'type' => 'text', 'label' => 'Anything else?', 'options' => [['key' => 'x', 'label' => 'X']], 'show_if_field' => 'road', 'show_if_equals' => 'south'],
            ['key' => 'fine', 'type' => 'text', 'label' => 'Why not?', 'show_if_field' => 'damaged', 'show_if_equals' => 'no'],
            ['key' => 'sure', 'type' => 'choice', 'label' => 'Are you sure?', 'options' => [['key' => 'yes', 'label' => 'Yes'], ['key' => 'maybe', 'label' => 'Maybe']]],
            ['key' => 'why', 'type' => 'text', 'label' => 'Why?', 'show_if_field' => 'sure', 'show_if_equals' => 'yes'],
        ]])
        ->assertHasNoActionErrors()
        ->assertSee(['qnp_roads', 'v1 draft']);

    expect(qnpNotices())->toBe(['Saved'])
        ->and(qnpVersions('qnp_roads'))->toBe(['v1 draft '.qnpJson(['fields' => [
            ['key' => 'damaged', 'type' => 'yes_no', 'label' => 'Is the road damaged?', 'required' => true],
            ['key' => 'road', 'type' => 'choice', 'label' => 'Which road?', 'help' => 'Pick the nearest.', 'options' => [['key' => 'north', 'label' => 'North'], ['key' => 'south', 'label' => 'South']], 'show_if' => ['field' => 'damaged', 'equals' => true]],
            ['key' => 'other', 'type' => 'text', 'label' => 'Anything else?', 'show_if' => ['field' => 'road', 'equals' => 'south']],
            ['key' => 'fine', 'type' => 'text', 'label' => 'Why not?', 'show_if' => ['field' => 'damaged', 'equals' => false]],
            ['key' => 'sure', 'type' => 'choice', 'label' => 'Are you sure?', 'options' => [['key' => 'yes', 'label' => 'Yes'], ['key' => 'maybe', 'label' => 'Maybe']]],
            ['key' => 'why', 'type' => 'text', 'label' => 'Why?', 'show_if' => ['field' => 'sure', 'equals' => 'yes']],
        ]])])
        ->and(qnpOwner(fn (): mixed => DB::scalar("SELECT name FROM config.questionnaires WHERE key = 'qnp_roads'")))->toBe('Synthetic road questions');
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->callAction('create', data: ['key' => 'Bad-Key', 'name' => 'X', 'fields' => []])
        ->assertHasActionErrors(['key' => 'regex', 'name' => 'min', 'fields' => 'required']);
    Livewire::test(QuestionnairesPage::class)
        ->callAction('create', data: ['key' => 'qnp_new', 'name' => 'Synthetic new', 'fields' => [
            ['key' => '1st', 'type' => 'colour', 'label' => '', 'options' => []],
            ['key' => 'pick', 'type' => 'choice', 'label' => 'Pick one', 'options' => [['key' => 'a', 'label' => 'A']]],
        ]])
        ->assertHasActionErrors(['fields.0.key' => 'regex', 'fields.0.type' => 'in', 'fields.0.label' => 'required', 'fields.1.options' => 'min']);

    expect(qnpNotices())->toBe([])
        ->and(qnpVersions('qnp_new'))->toBe([]);
});

it('shows what the database finds wrong, and keeps what was typed', function () {
    $this->actingAs($this->owner);
    $later = [
        ['key' => 'road', 'type' => 'text', 'label' => 'Which road?', 'show_if_field' => 'damaged', 'show_if_equals' => 'yes'],
        ['key' => 'damaged', 'type' => 'yes_no', 'label' => 'Is it damaged?'],
    ];

    Livewire::test(QuestionnairesPage::class)
        ->callAction('create', data: ['key' => 'qnp_new', 'name' => 'Synthetic new', 'fields' => $later])
        ->assertActionDataSet(['key' => 'qnp_new', 'name' => 'Synthetic new']);
    Livewire::test(QuestionnairesPage::class)
        ->callAction('create', data: ['key' => 'qnp_land', 'name' => 'Synthetic second land', 'fields' => [['key' => 'plot', 'type' => 'text', 'label' => 'Which plot?']]])
        ->assertActionDataSet(['key' => 'qnp_land', 'name' => 'Synthetic second land']);
    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('edit', $this->water, ['fields' => [['key' => 'well', 'type' => 'yes_no', 'label' => 'Is it a well?'], ['key' => 'depth', 'type' => 'text', 'label' => 'How deep?', 'show_if_field' => 'well', 'show_if_equals' => 'maybe']]])
        ->assertTableActionDataSet(['fields' => [['key' => 'well', 'type' => 'yes_no', 'label' => 'Is it a well?'], ['key' => 'depth', 'type' => 'text', 'label' => 'How deep?', 'show_if_field' => 'well', 'show_if_equals' => 'maybe']]]);

    $notices = qnpNotices();
    expect($notices)->toHaveCount(3)
        ->and($notices[0])->toStartWith('Not changed The questionnaire is not sound: field 1')
        ->and($notices[1])->toBe('Not changed Another questionnaire already has this key.')
        ->and($notices[2])->toStartWith('Not changed The questionnaire is not sound: field 2')
        ->and(qnpVersions('qnp_new'))->toBe([])
        ->and(qnpVersions('qnp_water'))->toHaveCount(2);
});

it('says when nothing changed, starts the next draft from a published version, and changes a draft in place', function () {
    $this->actingAs($this->owner);
    $published = qnpVersions('qnp_land');

    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('edit', $this->land)
        ->assertHasNoTableActionErrors();
    expect(qnpVersions('qnp_land'))->toBe($published);

    $changed = $this->landSchema;
    $changed['fields'][0]['label'] = 'Is the plot yours?';
    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('edit', $this->land, ['fields' => QuestionnairesPage::toForm($changed)])
        ->assertHasNoTableActionErrors()
        ->assertSee('v1 retired · v2 published · v3 draft');

    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('edit', $this->water, ['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well?', 'help' => 'The nearest one.']]])
        ->assertHasNoTableActionErrors();

    expect(qnpNotices())->toBe(['Nothing changed', 'Saved', 'Saved'])
        ->and(qnpVersions('qnp_land'))->toBe([...$published, 'v3 draft '.qnpJson($changed)])
        ->and(qnpVersions('qnp_water'))->toBe([
            'v1 published '.qnpJson(['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well?']]]),
            'v2 draft '.qnpJson(['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well?', 'help' => 'The nearest one.']]]),
        ]);
});

it('starts an edit from the draft, with every field as it is stored', function () {
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('edit', $this->water);

    expect(QuestionnairesPage::toForm($this->landSchema))->toBe([
        ['key' => 'owner', 'type' => 'yes_no', 'label' => 'Do you own the plot?', 'help' => null, 'required' => true, 'options' => [], 'show_if_field' => null, 'show_if_equals' => null],
        ['key' => 'kind', 'type' => 'choice', 'label' => 'What kind of plot?', 'help' => null, 'required' => false, 'options' => [['key' => 'farm', 'label' => 'Farm'], ['key' => 'house', 'label' => 'House']], 'show_if_field' => 'owner', 'show_if_equals' => 'yes'],
        ['key' => 'size', 'type' => 'choice', 'label' => 'How big?', 'help' => null, 'required' => false, 'options' => [['key' => 'small', 'label' => 'Small'], ['key' => 'large', 'label' => 'Large']], 'show_if_field' => 'owner', 'show_if_equals' => 'no'],
        ['key' => 'when', 'type' => 'date', 'label' => 'When did it start?', 'help' => 'Roughly is fine.', 'required' => false, 'options' => [], 'show_if_field' => null, 'show_if_equals' => null],
        ['key' => 'where', 'type' => 'office', 'label' => 'Which office?', 'help' => null, 'required' => false, 'options' => [], 'show_if_field' => 'kind', 'show_if_equals' => 'house'],
    ])
        ->and(QuestionnairesPage::toSchema(['fields' => QuestionnairesPage::toForm($this->landSchema)]))->toBe($this->landSchema)
        ->and(qnpNotices())->toBe(['Nothing changed'])
        ->and(qnpVersions('qnp_water')[1])->toBe('v2 draft '.qnpJson(['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well is it?', 'required' => true]]]));
});

it('publishes the draft and retires the version it replaces, and shows it at once', function () {
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('publish', $this->water)
        ->assertHasNoTableActionErrors()
        ->assertSee('v1 retired · v2 published')
        ->assertTableActionHidden('publish', $this->water);

    expect(qnpNotices())->toBe(['Saved'])
        ->and(array_map(fn (string $v): string => implode(' ', array_slice(explode(' ', $v), 0, 2)), qnpVersions('qnp_water')))->toBe(['v1 retired', 'v2 published']);
});

it('sends nothing for a draft already published elsewhere', function () {
    $this->actingAs($this->owner);
    $first = Livewire::test(QuestionnairesPage::class)->mountTableAction('publish', $this->water);

    Livewire::test(QuestionnairesPage::class)->callTableAction('publish', $this->water);
    $first->callMountedTableAction();

    expect(qnpNotices())->toBe(['Saved'])
        ->and(qnpVersions('qnp_water'))->toHaveCount(2);
});

it('shows the database refusing to publish', function () {
    qnpOwner(function (): void {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION public.qnp_refuse_publish() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'synthetic refusal' USING ERRCODE = '55000';
            END
            $$;
            CREATE TRIGGER qnp_refuse_publish BEFORE UPDATE OF status ON config.questionnaire_versions
              FOR EACH ROW EXECUTE FUNCTION public.qnp_refuse_publish();
            SQL);
    });
    $this->actingAs($this->owner);

    Livewire::test(QuestionnairesPage::class)
        ->callTableAction('publish', $this->water)
        ->assertSee('v1 published · v2 draft');

    expect(qnpNotices())->toBe(['Not changed There is no draft to publish.']);
});

it('reads the newest version: the draft, else the published one', function () {
    $empty = qnpOwner(fn (): string => (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('qnp_empty', 'Synthetic empty', ?) RETURNING id", [$this->owner->id]));
    $retired = qnpOwner(function (): string {
        $id = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('qnp_old', 'Synthetic old', ?) RETURNING id", [$this->owner->id]);
        foreach ([1 => 'First?', 2 => 'Second?'] as $number => $label) {
            DB::insert(
                "INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at, retired_at) VALUES (?, ?, ?::jsonb, 'retired', ?, ?, now(), now())",
                [$id, $number, json_encode(['fields' => [['key' => 'q', 'type' => 'text', 'label' => $label]]], JSON_THROW_ON_ERROR), $this->owner->id, $this->owner->id],
            );
        }

        return $id;
    });
    $read = app(ReadQuestionnaireSchema::class);

    expect($read->handle($this->owner, $this->land))->toEqual($this->landSchema)
        ->and($read->handle($this->owner, $this->water))->toEqual(['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well is it?', 'required' => true]]])
        ->and($read->handle($this->owner, $retired))->toBe(['fields' => [['key' => 'q', 'type' => 'text', 'label' => 'Second?']]])
        ->and($read->handle($this->owner, $empty))->toBeNull()
        ->and($read->handle($this->owner, 'not-a-uuid'))->toBeNull()
        ->and($read->handle($this->owner, strtoupper($this->land)))->toEqual($this->landSchema);
});

it('previews the newest version in each language, with each question\'s type and rule, and the labels approved (D04, issue #1235)', function () {
    qnpOwner(function (): void {
        $version = (string) DB::scalar('SELECT id FROM config.questionnaire_versions WHERE questionnaire_id = ? AND version = 2', [$this->land]);
        DB::insert(
            "INSERT INTO config.questionnaire_texts (version_id, text_key, locale, text, source_text, status, translated_by, approved_by, approved_at)
             VALUES (?, 'owner.label', 'am', 'መሬቱ የእርስዎ ነው?', 'Do you own the plot?', 'approved', ?, ?, now())",
            [$version, $this->granter, $this->approver],
        );
    });
    $this->actingAs($this->owner);

    $page = Livewire::test(QuestionnairesPage::class)
        ->assertSet('questionnaire', $this->land)
        ->assertSet('locale', 'en')
        ->assertSeeInOrder([
            'Form builder · Synthetic land questions · v2 (published)',
            'Synthetic land questions (qnp_land)', 'Synthetic water questions (qnp_water)', 'EN', 'AM', 'OM', 'HAR',
            'Do you own the plot?', 'Yes or no · an answer is needed',
            'What kind of plot?', 'Choice · shown when “Do you own the plot?” is Yes', 'Farm', 'House',
            'How big?', 'Choice · shown when “Do you own the plot?” is No',
            'When did it start?', 'Date',
            'Which office?', 'Office · shown when “What kind of plot?” is House',
            'Labels', 'EN', 'The source', 'AM', '1 of 10 approved', 'OM', '0 of 10 approved', 'HAR', '0 of 10 approved',
            // The table stays below it.
            'qnp_land', 'v1 retired · v2 published',
        ]);

    $fields = $page->call('chooseLocale', 'am')->call('chooseLocale', 'xx')->instance()->preview()['fields'] ?? [];
    expect($fields[0])->toMatchArray(['label' => 'መሬቱ የእርስዎ ነው?', 'lang' => 'am', 'translated' => true])
        ->and($fields[1])->toMatchArray(['label' => 'What kind of plot?', 'lang' => 'en', 'translated' => false])
        ->and($fields[1]['options'])->toBe([['label' => 'Farm', 'lang' => 'en'], ['label' => 'House', 'lang' => 'en']]);

    $preview = $page->call('chooseQuestionnaire', $this->water)->call('chooseQuestionnaire', 'not-a-questionnaire')->instance()->preview();
    expect($preview)->toMatchArray(['name' => 'Synthetic water questions', 'version' => 2, 'status' => 'draft', 'total' => 1])
        ->and($preview['fields'] ?? [])->toBe([['label' => 'Which well is it?', 'lang' => 'en', 'translated' => false, 'meta' => 'Text · an answer is needed', 'options' => []]]);
});
