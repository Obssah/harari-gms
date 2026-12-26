<?php

use App\Filament\Admin\Pages\CategoriesPage;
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
| The D03 categories page (issue #434; Q94), over ListCategories,
| CreateCategory and UpdateCategory (#254). Fixtures by the test
| superuser; the site itself as gms_staff. Synthetic categories and
| translations only.
*/

/** @param  list<string>  $roles */
function ctpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ctp';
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

/** @return list<string> the titles of every notification sent so far */
function ctpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function ctpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The category with $key as "parent name office sensitivity order questionnaire active", as stored, or null. */
function ctpRow(string $key): ?string
{
    $row = ctpOwner(fn (): ?object => DB::selectOne(
        "SELECT coalesce(p.key, '-') AS parent, c.name, coalesce(o.code, '-') AS office, c.default_sensitivity, c.sort_order,
                coalesce(q.key, '-') AS questionnaire, c.active
           FROM config.categories c
           LEFT JOIN config.categories p ON p.id = c.parent_id
           LEFT JOIN directory.offices o ON o.id = c.routing_office_id
           LEFT JOIN config.questionnaires q ON q.id = c.questionnaire_id
          WHERE c.key = ?",
        [$key],
    ));

    return $row === null ? null : "{$row->parent} {$row->name} {$row->office} {$row->default_sensitivity} {$row->sort_order} {$row->questionnaire} ".($row->active ? 'active' : 'not-active');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ctp');
    $this->approver = $this->staff('Approver Ctp');
    $this->owner = ctpStaff('owner.ctp@gms.invalid', ['content_owner']);
    $this->admin = ctpStaff('admin.ctp@gms.invalid', ['administrator']);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CTP', 'Synthetic water bureau Ctp') RETURNING id");
    $this->closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CTP-X', 'Closed office Ctp', false) RETURNING id");
    $category = fn (string $key, string $name, ?string $parent = null, int $order = 0, bool $active = true): string => (string) DB::scalar(
        'INSERT INTO config.categories (key, parent_id, name, sort_order, active) VALUES (?, ?, ?, ?, ?) RETURNING id',
        [$key, $parent, $name, $order, $active],
    );
    $this->land = $category('ctp_land', 'Synthetic land', null, 1);
    $this->plots = $category('ctp_plots', 'Synthetic plots', $this->land);
    $this->titles = $category('ctp_titles', 'Synthetic titles', $this->plots);
    $this->water = $category('ctp_water', 'Synthetic water', null, 2);
    $this->wells = $category('ctp_wells', 'Synthetic wells', $this->water);
    $this->old = $category('ctp_old', 'Synthetic old', null, 3, false);
    DB::update("UPDATE config.categories SET routing_office_id = ?, default_sensitivity = 'sensitive' WHERE id = ?", [$this->office, $this->water]);
    $this->questionnaire = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('ctp_q', 'Synthetic land questions', ?) RETURNING id", [$this->owner->id]);
    DB::insert(
        "INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by, published_by, published_at) VALUES (?, 1, ?::jsonb, 'published', ?, ?, now())",
        [$this->questionnaire, json_encode(['fields' => [['key' => 'plot', 'type' => 'text', 'label' => 'Which plot?']]], JSON_THROW_ON_ERROR), $this->owner->id, $this->owner->id],
    );
    $this->draftQuestionnaire = (string) DB::scalar("INSERT INTO config.questionnaires (key, name, created_by) VALUES ('ctp_d', 'Synthetic draft questions', ?) RETURNING id", [$this->owner->id]);
    DB::insert(
        "INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by) VALUES (?, 1, ?::jsonb, 'draft', ?)",
        [$this->draftQuestionnaire, json_encode(['fields' => [['key' => 'well', 'type' => 'text', 'label' => 'Which well?']]], JSON_THROW_ON_ERROR), $this->owner->id],
    );
    DB::update('UPDATE config.categories SET questionnaire_id = ? WHERE id = ?', [$this->questionnaire, $this->land]);
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('config.categories', ?, 'name', 'am', 'Synthetic am land', 'Synthetic land', 'approved', ?, ?, now()),
                ('config.categories', ?, 'name', 'har', 'Synthetic har land', 'Synthetic old land', 'approved', ?, ?, now()),
                ('config.categories', ?, 'name', 'om', 'Synthetic om water', 'Synthetic water', 'draft', ?, NULL, NULL)",
        [$this->land, $this->granter, $this->approver, $this->land, $this->granter, $this->approver, $this->water, $this->granter],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return CategoriesPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('serves the tree with routing, sensitivity, questionnaire and each translation\'s state', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->owner)->get('/admin/categories')->assertOk()
        ->assertSeeInOrder(['Synthetic land', 'ctp_land', 'Triage decides', 'Normal', 'ctp_q · Synthetic land questions', 'har: stale', 'om: missing', 'am: approved'])
        ->assertSeeInOrder(['— Synthetic plots', '— — Synthetic titles', 'Synthetic water'])
        ->assertSeeInOrder(['Synthetic water', 'Synthetic water bureau Ctp', 'Sensitive', 'om: draft'])
        ->assertSeeInOrder(['Synthetic old', 'Not active']);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/categories')->assertForbidden();
});

it('adds a top-level category and one under another, and shows them at once', function () {
    $this->actingAs($this->owner);

    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => 'ctp_roads', 'name' => '  Synthetic roads ', 'routing_office_id' => $this->office, 'default_sensitivity' => 'senior_official', 'sort_order' => 7])
        ->assertHasNoActionErrors()
        ->assertSee('Synthetic roads');
    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => 'ctp_tanks', 'name' => 'Synthetic tanks', 'parent_id' => $this->wells, 'default_sensitivity' => 'sea_sh', 'sort_order' => 0])
        ->assertHasNoActionErrors();

    expect(ctpNotices())->toBe(['Saved', 'Saved'])
        ->and(ctpRow('ctp_roads'))->toBe('- Synthetic roads OFF-CTP senior_official 7 - active')
        ->and(ctpRow('ctp_tanks'))->toBe('ctp_wells Synthetic tanks - sea_sh 0 - active');
});

it('offers only active categories above the third level, and only active offices', function () {
    $this->actingAs($this->owner);

    foreach ([$this->titles, $this->old] as $parent) {
        Livewire::test(CategoriesPage::class)
            ->callAction('add', data: ['key' => 'ctp_new', 'name' => 'Synthetic new', 'parent_id' => $parent, 'default_sensitivity' => 'normal', 'sort_order' => 0])
            ->assertHasActionErrors(['parent_id' => 'in']);
    }
    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => 'ctp_new', 'name' => 'Synthetic new', 'routing_office_id' => $this->closedOffice, 'default_sensitivity' => 'normal', 'sort_order' => 0])
        ->assertHasActionErrors(['routing_office_id' => 'in']);

    expect(ctpNotices())->toBe([])
        ->and(ctpRow('ctp_new'))->toBeNull();
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => 'Bad-Key', 'name' => 'X', 'default_sensitivity' => 'secret', 'sort_order' => 10000])
        ->assertHasActionErrors(['key' => 'regex', 'name' => 'min', 'default_sensitivity' => 'in', 'sort_order' => 'max']);
    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => '', 'name' => '', 'default_sensitivity' => null, 'sort_order' => -1])
        ->assertHasActionErrors(['key' => 'required', 'name' => 'required', 'default_sensitivity' => 'required', 'sort_order' => 'min']);

    expect(ctpNotices())->toBe([]);
});

it('shows a key already taken, and keeps what was typed', function () {
    $this->actingAs($this->owner);

    Livewire::test(CategoriesPage::class)
        ->callAction('add', data: ['key' => 'ctp_land', 'name' => 'Synthetic second land', 'default_sensitivity' => 'normal', 'sort_order' => 0])
        ->assertActionDataSet(['key' => 'ctp_land', 'name' => 'Synthetic second land']);

    expect(ctpNotices())->toBe(['Not changed'])
        ->and(ctpRow('ctp_land'))->toBe('- Synthetic land - normal 1 ctp_q active');
});

it('edits only what changed, and says when nothing did', function () {
    $this->actingAs($this->owner);

    Livewire::test(CategoriesPage::class)
        ->mountTableAction('edit', $this->water)
        ->assertTableActionDataSet(['name' => 'Synthetic water', 'parent_id' => null, 'routing_office_id' => $this->office, 'default_sensitivity' => 'sensitive', 'sort_order' => 2, 'questionnaire_id' => null, 'active' => true])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    Livewire::test(CategoriesPage::class)
        ->callTableAction('edit', $this->plots, ['parent_id' => $this->water])
        ->assertHasNoTableActionErrors();
    Livewire::test(CategoriesPage::class)
        ->callTableAction('edit', $this->water, ['name' => 'Synthetic drinking water', 'routing_office_id' => null, 'default_sensitivity' => 'normal', 'sort_order' => '5', 'questionnaire_id' => $this->draftQuestionnaire, 'active' => false])
        ->assertHasNoTableActionErrors()
        ->assertSee('Synthetic drinking water');
    Livewire::test(CategoriesPage::class)
        ->mountTableAction('edit', $this->land)
        ->assertTableActionDataSet(['questionnaire_id' => $this->questionnaire])
        ->setTableActionData(['questionnaire_id' => null])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(ctpNotices())->toBe(['Nothing changed', 'Saved', 'Saved', 'Saved'])
        ->and(ctpRow('ctp_water'))->toBe('- Synthetic drinking water - normal 5 ctp_d not-active')
        ->and(ctpRow('ctp_plots'))->toBe('ctp_water Synthetic plots - normal 0 - active')
        ->and(ctpRow('ctp_land'))->toBe('- Synthetic land - normal 1 - active');
    Livewire::test(CategoriesPage::class)->assertSee('ctp_d · Synthetic draft questions (not published)');
});

it('never offers a category itself or one below it as its place', function () {
    $this->actingAs($this->owner);

    foreach ([$this->land, $this->plots, $this->titles] as $parent) {
        Livewire::test(CategoriesPage::class)
            ->callTableAction('edit', $this->land, ['parent_id' => $parent])
            ->assertHasTableActionErrors(['parent_id' => 'in']);
    }

    expect(ctpNotices())->toBe([])
        ->and(ctpRow('ctp_land'))->toBe('- Synthetic land - normal 1 ctp_q active');
});

it('shows the database refusing a fourth level, and keeps what was typed', function () {
    $this->actingAs($this->owner);

    Livewire::test(CategoriesPage::class)
        ->callTableAction('edit', $this->plots, ['parent_id' => $this->wells])
        ->assertTableActionDataSet(['parent_id' => $this->wells]);

    expect(ctpNotices())->toBe(['Not changed'])
        ->and(ctpRow('ctp_plots'))->toBe('ctp_land Synthetic plots - normal 0 - active');
});

it('shows each category\'s SLA policy and its questionnaire\'s version (D03, issue #1229)', function () {
    // Synthetic: the water category gets an urgent policy of its own, a copy of the default's numbers.
    ctpOwner(function (): void {
        $policy = (string) DB::scalar("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'urgent') RETURNING id", [$this->water]);
        $columns = array_map(fn (object $c): string => $c->column_name, DB::select(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = 'sla' AND table_name = 'sla_policy_versions'
             AND column_name NOT IN ('id', 'policy_id', 'version', 'created_at', 'created_by', 'reason', 'step_up_id') ORDER BY ordinal_position",
        ));
        $list = implode(', ', $columns);
        DB::insert(
            "INSERT INTO sla.sla_policy_versions (policy_id, version, {$list})
             SELECT ?, 1, {$list} FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
             WHERE p.category_id IS NULL AND p.priority = 'urgent' ORDER BY v.version DESC LIMIT 1",
            [$policy],
        );
        DB::insert(
            "INSERT INTO config.questionnaire_versions (questionnaire_id, version, schema, status, saved_by) VALUES (?, 2, ?::jsonb, 'draft', ?)",
            [$this->questionnaire, json_encode(['fields' => [['key' => 'plot', 'type' => 'text', 'label' => 'Which plot, again?']]], JSON_THROW_ON_ERROR), $this->owner->id],
        );
        DB::update('UPDATE config.categories SET questionnaire_id = ? WHERE id = ?', [$this->draftQuestionnaire, $this->wells]);
    });
    [$standard, $urgent] = ctpOwner(fn (): array => array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT v.version, v.resolution_days FROM sla.sla_policies p
         JOIN LATERAL (SELECT * FROM sla.sla_policy_versions WHERE policy_id = p.id ORDER BY version DESC LIMIT 1) v ON true
         WHERE p.category_id IS NULL ORDER BY p.priority',
    )));
    $this->actingAs($this->owner);

    $rows = (new CategoriesPage)->rows();
    expect($rows[$this->land]['form_version'])->toBe('v1, draft v2')
        ->and($rows[$this->wells]['form_version'])->toBe('Draft only')
        ->and($rows[$this->plots]['form_version'])->toBeNull()
        ->and($rows[$this->land]['sla_lines'])->toBe([
            'Standard: '.$standard['resolution_days'].' days, region default v'.$standard['version'],
            'Urgent: '.$urgent['resolution_days'].' days, region default v'.$urgent['version'],
        ])
        ->and($rows[$this->water]['sla_lines'])->toBe([
            'Standard: '.$standard['resolution_days'].' days, region default v'.$standard['version'],
            'Urgent: '.$urgent['resolution_days'].' days, own policy v1',
        ]);

    Livewire::test(CategoriesPage::class)
        ->assertSeeInOrder(['Form', 'SLA policy'])
        ->assertSeeInOrder(['Synthetic land', 'ctp_q · Synthetic land questions', 'v1, draft v2', 'Standard: '.$standard['resolution_days'].' days, region default'])
        ->assertSee('own policy v1');
});
