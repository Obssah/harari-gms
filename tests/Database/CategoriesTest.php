<?php

use App\Actions\Config\CreateCategory;
use App\Actions\Config\ListCategories;
use App\Actions\Config\UpdateCategory;
use App\Actions\Directory\CitizenDirectory;
use App\Actions\Messaging\LintNoticeTemplates;
use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryKeyTaken;
use App\Domain\Config\CategoryNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| Categories, a translated tree (D03; issue #254; screen-index.md A07;
| Q94). Synthetic categories and names only.
*/

function catStaff(string $name, ?string $role, string $kind = 'region', ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $role, $kind, $locale, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** As gms_staff acting as $user; rolled back at the end. */
function catAs(StaffUser $user, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, $callback);
}

/** What $callback throws, or null. */
function catThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** A category made as the test's superuser. */
function catMake(string $key, ?string $parentId = null, int $sortOrder = 0, bool $active = true, ?string $name = null): string
{
    return (string) DB::scalar(
        'INSERT INTO config.categories (key, parent_id, name, sort_order, active) VALUES (?, ?, ?, ?, ?) RETURNING id',
        [$key, $parentId, $name ?? 'Synthetic '.str_replace('_', ' ', $key), $sortOrder, $active],
    );
}

/** @return list<string> */
function catKeys(array $rows): array
{
    return array_map(fn (array|object $row): string => is_array($row) ? $row['key'] : $row->key, $rows);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cat');
    $this->approver = $this->staff('Approver Cat');
    $this->owner = catStaff('Owner Cat', 'content_owner');
    $this->officer = catStaff('Officer Cat', 'case_officer');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAT', 'Synthetic cat office') RETURNING id");
    $this->closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CAT-X', 'Synthetic closed office', false) RETURNING id");
});

it('lets a content owner add a tree of categories, each on the audit chain', function () {
    $outcome = catAs($this->owner, function () {
        $services = app(CreateCategory::class)->handle($this->owner, 'public_services', '  Public services  ', sortOrder: 2);
        $delay = app(CreateCategory::class)->handle($this->owner, 'service_delay', 'Delay of service', $services, $this->office, 'normal', 1);
        $abuse = app(CreateCategory::class)->handle($this->owner, 'abuse_of_office', 'Abuse of office', null, null, 'senior_official', 1);
        DB::statement('RESET ROLE');

        return [
            DB::selectOne('SELECT key, parent_id, name, routing_office_id, default_sensitivity, sort_order, active FROM config.categories WHERE id = ?', [$delay]),
            DB::scalar('SELECT name FROM config.categories WHERE id = ?', [$services]),
            DB::select("SELECT action, actor_ref, actor_role, subject, data FROM audit.events WHERE action LIKE 'config.category_%' ORDER BY id"),
            [$services, $delay, $abuse],
        ];
    });

    expect($outcome[0])->toEqual((object) ['key' => 'service_delay', 'parent_id' => $outcome[3][0], 'name' => 'Delay of service',
        'routing_office_id' => $this->office, 'default_sensitivity' => 'normal', 'sort_order' => 1, 'active' => true])
        ->and($outcome[1])->toBe('Public services')
        ->and(array_column($outcome[2], 'action'))->toBe(['config.category_created', 'config.category_created', 'config.category_created'])
        ->and(array_unique(array_column($outcome[2], 'actor_ref')))->toBe([$this->owner->id])
        ->and(array_unique(array_column($outcome[2], 'actor_role')))->toBe(['content_owner'])
        ->and($outcome[2][1]->subject)->toBe('config.categories:'.$outcome[3][1])
        ->and(json_decode($outcome[2][1]->data, true)['changes'])->toMatchArray(['key' => 'service_delay', 'name' => 'Delay of service',
            'routing_office_id' => $this->office, 'sort_order' => 1]);
});

it('changes a category, audits only real changes, and never its key', function () {
    $id = catMake('water_supply');
    $parent = catMake('utilities');

    $outcome = catAs($this->owner, function () use ($id, $parent) {
        app(UpdateCategory::class)->handle($this->owner, $id, ['name' => ' Water supply ', 'parent_id' => $parent, 'routing_office_id' => $this->office,
            'default_sensitivity' => 'sensitive', 'sort_order' => 5, 'active' => false]);
        app(UpdateCategory::class)->handle($this->owner, $id, ['name' => 'Water supply']);
        $row = DB::selectOne('SELECT parent_id, name, routing_office_id, default_sensitivity, sort_order, active FROM config.categories WHERE id = ?', [$id]);
        $key = catThrown(fn () => DB::transaction(fn () => DB::update("UPDATE config.categories SET key = 'water' WHERE id = ?", [$id])));
        app(UpdateCategory::class)->handle($this->owner, $id, ['parent_id' => null, 'active' => true]);
        DB::statement('RESET ROLE');
        $ownerKey = catThrown(fn () => DB::transaction(fn () => DB::update("UPDATE config.categories SET key = 'water' WHERE id = ?", [$id])));

        return [$row, $key, $ownerKey, DB::select("SELECT data FROM audit.events WHERE action = 'config.category_updated' ORDER BY id"),
            DB::selectOne('SELECT parent_id, active FROM config.categories WHERE id = ?', [$id])];
    });

    expect($outcome[0])->toEqual((object) ['parent_id' => $parent, 'name' => 'Water supply', 'routing_office_id' => $this->office,
        'default_sensitivity' => 'sensitive', 'sort_order' => 5, 'active' => false])
        ->and($outcome[1])->toBeInstanceOf(QueryException::class)
        ->and($outcome[1]->getCode())->toBe('42501')
        ->and($outcome[2])->toBeInstanceOf(QueryException::class)
        ->and($outcome[2]->getMessage())->toContain('a category key never changes')
        ->and(count($outcome[3]))->toBe(2)
        ->and(json_decode($outcome[3][0]->data, true)['changes'])->toEqual([
            'name' => ['Synthetic water supply', 'Water supply'], 'parent_id' => [null, $parent], 'routing_office_id' => [null, $this->office],
            'default_sensitivity' => ['normal', 'sensitive'], 'sort_order' => [0, 5], 'active' => [true, false]])
        ->and(json_decode($outcome[3][1]->data, true)['changes'])->toEqual(['parent_id' => [$parent, null], 'active' => [false, true]])
        ->and($outcome[4])->toEqual((object) ['parent_id' => null, 'active' => true]);
});

it('refuses a change by anyone but a content owner in force', function () {
    $id = catMake('roads');
    $former = catStaff('Former Owner Cat', null);
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'content_owner', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$former->id, $this->granter, $this->approver]);

    foreach ([$this->officer, $former] as $user) {
        $thrown = catAs($user, fn () => [
            catThrown(fn () => app(CreateCategory::class)->handle($user, 'bridges', 'Bridges')),
            catThrown(fn () => app(UpdateCategory::class)->handle($user, $id, ['name' => 'Roads and bridges'])),
            catThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM config.categories WHERE id = ?', [$id]))),
        ]);
        expect($thrown[0])->toBeInstanceOf(CategoryChangeRefused::class)
            ->and($thrown[1])->toBeInstanceOf(CategoryChangeRefused::class)
            ->and($thrown[2])->toBeInstanceOf(QueryException::class);
    }
    expect(DB::scalar('SELECT name FROM config.categories WHERE id = ?', [$id]))->toBe('Synthetic roads')
        ->and(catAs($this->owner, fn () => catThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM config.categories WHERE id = ?', [$id])))))
        ->toBeInstanceOf(QueryException::class);
});

it('refuses a key, name, office or sensitivity it cannot take', function () {
    catMake('housing');
    $try = fn (string $key, string $name = 'Synthetic name', ?string $office = null, string $sensitivity = 'normal', int $order = 0) => catAs(
        $this->owner,
        fn () => catThrown(fn () => app(CreateCategory::class)->handle($this->owner, $key, $name, null, $office, $sensitivity, $order)),
    );

    expect($try('housing'))->toBeInstanceOf(CategoryKeyTaken::class)
        ->and($try('Housing_2'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('2housing'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('h'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing-2'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('h'.str_repeat('x', 63)))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('h'.str_repeat('x', 62)))->toBeNull()
        ->and($try('housing_2', 'X'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', str_repeat('n', 161)))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', $this->closedOffice))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', (string) DB::scalar('SELECT gen_random_uuid()')))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', null, 'secret'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', null, 'normal', 10000))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', null, 'normal', -1))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('housing_2', 'Synthetic', $this->office, 'sea_sh', 9999))->toBeNull();
});

it('keeps a routing office that closes later, but takes no closed one', function () {
    $id = catMake('markets');
    DB::update('UPDATE config.categories SET routing_office_id = ? WHERE id = ?', [$this->office, $id]);
    DB::update('UPDATE directory.offices SET active = false WHERE id = ?', [$this->office]);

    $outcome = catAs($this->owner, fn () => [
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['name' => 'Markets and trade'])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['routing_office_id' => $this->closedOffice])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['routing_office_id' => null])),
    ]);

    expect($outcome[0])->toBeNull()
        ->and($outcome[1])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[2])->toBeNull();
});

it('keeps the tree to three levels with no loops', function () {
    $a = catMake('level_a');
    $b = catMake('level_b', $a);
    $c = catMake('level_c', $b);
    $x = catMake('other_x');
    $y = catMake('other_y', $x);

    // each try on its own, rolled back
    $try = fn (Closure $change): ?string => catAs($this->owner, function () use ($change): ?string {
        $thrown = catThrown($change);

        return $thrown === null ? null : $thrown::class;
    });
    $move = fn (string $id, ?string $parent): Closure => fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['parent_id' => $parent]);

    $outcome = [
        $try(fn () => app(CreateCategory::class)->handle($this->owner, 'level_d', 'Level d', $c)),
        $try($move($a, $c)),
        $try($move($a, $a)),
        $try($move($b, $y)),
        $try($move($x, $a)),
        $try($move($c, $y)),
        $try($move($y, $b)),
        $try($move($b, null)),
        $try($move($x, $b)),
    ];

    expect($outcome)->toBe([
        InvalidArgumentException::class, InvalidArgumentException::class, InvalidArgumentException::class,
        InvalidArgumentException::class, null, null, null, null,
        InvalidArgumentException::class,
    ]);
});

it('refuses an update it cannot make', function () {
    $id = catMake('schools');

    $outcome = catAs($this->owner, fn () => [
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, [])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['key' => 'school'])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, (string) DB::scalar('SELECT gen_random_uuid()'), ['name' => 'Schools'])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['parent_id' => 'not-a-uuid'])),
        catThrown(fn () => app(UpdateCategory::class)->handle($this->owner, $id, ['default_sensitivity' => 'secret'])),
    ]);

    expect($outcome[0])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[1])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[2])->toBeInstanceOf(CategoryNotFound::class)
        ->and($outcome[3])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[4])->toBeInstanceOf(InvalidArgumentException::class);
});

it('gives the citizen site the active tree in order, each name in the visitor\'s language', function () {
    $translator = $this->staff('Translator Cat');
    $reviewer = $this->staff('Reviewer Cat');
    $health = catMake('health', sortOrder: 2, name: 'Health services');
    $land = catMake('land', sortOrder: 1, name: 'Land');
    catMake('clinic_wait', $health, 2, name: 'Waiting at a clinic');
    $drugs = catMake('drug_supply', $health, 1, name: 'Medicine supply');
    catMake('drug_price', $drugs, 0, name: 'Medicine price');
    $closed = catMake('closed_branch', $land, 0, false, 'Closed branch');
    catMake('under_closed', $closed, 0, name: 'Under a closed branch');
    catMake('land_title', $land, 3, name: 'Land title');

    // an approved name, one approved for an English since changed, and a draft
    DB::insert("INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
        VALUES ('config.categories', ?, 'name', 'am', 'የጤና አገልግሎት', 'Health services', 'approved', ?, ?, now()),
               ('config.categories', ?, 'name', 'am', 'መሬት', 'Land (old name)', 'approved', ?, ?, now()),
               ('config.categories', ?, 'name', 'om', 'Qorichaa', 'Medicine supply', 'draft', ?, NULL, NULL)",
        [$health, $translator, $reviewer, $land, $translator, $reviewer, $drugs, $translator]);

    $am = test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->categories('am'));
    $om = test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->categories('om'));

    expect(catKeys($am))->toBe(['land', 'land_title', 'health', 'drug_supply', 'drug_price', 'clinic_wait'])
        ->and(array_map(fn (object $r) => [$r->depth, $r->name, $r->name_lang], $am))->toBe([
            [1, 'Land', 'en'], [2, 'Land title', 'en'], [1, 'የጤና አገልግሎት', 'am'], [2, 'Medicine supply', 'en'],
            [3, 'Medicine price', 'en'], [2, 'Waiting at a clinic', 'en']])
        ->and($am[3]->parent_id)->toBe($health)
        ->and($am[0]->parent_id)->toBeNull()
        ->and(array_column($om, 'name_lang'))->toBe(['en', 'en', 'en', 'en', 'en', 'en']);
});

it('lets translators translate category names, and lists where each name stands', function () {
    $translator = catStaff('Translator Two Cat', 'translator', 'locale', 'om');
    $reviewer = catStaff('Reviewer Two Cat', 'language_reviewer', 'locale', 'om');
    $roads = catMake('roads_two', name: 'Roads');
    $water = catMake('water_two', $roads, name: 'Water');
    DB::update('UPDATE config.categories SET routing_office_id = ?, active = false WHERE id = ?', [$this->office, $water]);
    DB::insert("INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
        VALUES ('config.categories', ?, 'name', 'am', 'ውሃ', 'Water (old)', 'approved', ?, ?, now()),
               ('config.categories', ?, 'name', 'har', 'Synthetic har draft', 'Water', 'draft', ?, NULL, NULL)",
        [$water, $translator->id, $reviewer->id, $water, $translator->id]);

    // the translator's draft and the reviewer's approval, in one rolled-back transaction
    $list = catAs($translator, function () use ($reviewer, $roads) {
        DB::select("SELECT config.edit_reference_translation('config.categories', ?, 'name', 'om', 'Karaa', NULL)", [$roads]);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$reviewer->id]);
        DB::select("SELECT config.approve_reference_translation('config.categories', ?, 'name', 'om', NULL)", [$roads]);

        return app(ListCategories::class)->handle($this->officer);
    });

    expect(catKeys($list))->toBe(['roads_two', 'water_two'])
        ->and($list[0])->toMatchArray(['depth' => 1, 'name' => 'Roads', 'parent_id' => null, 'active' => true, 'routing_office_name' => null,
            'translations' => ['har' => 'missing', 'om' => 'approved', 'am' => 'missing']])
        ->and($list[1])->toMatchArray(['depth' => 2, 'parent_id' => $roads, 'active' => false, 'routing_office_id' => $this->office,
            'routing_office_name' => 'Synthetic cat office', 'default_sensitivity' => 'normal', 'sort_order' => 0,
            'translations' => ['har' => 'draft', 'om' => 'missing', 'am' => 'stale']])
        ->and(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by)
            VALUES ('config.categories', ?, 'key', 'am', 'x', 'x', 'draft', ?)", [$roads, $translator->id])))
        ->toThrow(QueryException::class, 'reference_translations_field_allowed');
});

it('denies category names and their approved translations in outside notices', function () {
    $id = catMake('tax_matters', name: 'Synthetic tax matters');
    $translator = $this->staff('Translator Three Cat');
    $reviewer = $this->staff('Reviewer Three Cat');
    DB::insert("INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
        VALUES ('config.categories', ?, 'name', 'am', 'የግብር ጉዳይ', 'Synthetic tax matters', 'approved', ?, ?, now())", [$id, $translator, $reviewer]);
    $dir = sys_get_temp_dir().'/gms-cat-lint-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);
    file_put_contents("{$dir}/en.json", json_encode(['notice.generic' => 'Harari GMS: your case :tag about Synthetic tax matters has an update. :site', 'notice.discreet' => 'Code :tag.'], JSON_THROW_ON_ERROR));
    file_put_contents("{$dir}/am.json", json_encode(['notice.generic' => 'ሐረሪ GMS፦ ጉዳይዎ :tag የግብር ጉዳይ አለው። :site', 'notice.discreet' => ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    $problems = array_map(
        fn (array $p): string => "{$p['template']} {$p['locale']} {$p['problem']->value} {$p['detail']}",
        (new LintNoticeTemplates)->handle($dir, 'gms.example.gov.et'),
    );

    expect($problems)->toContain('citizen.notice.generic en denied_word Synthetic tax matters')
        ->and($problems)->toContain('citizen.notice.generic am denied_word የግብር ጉዳይ');
});

it('lets staff and the worker read categories, and the citizen site only the tree', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $table = fn (string $role, string $privilege): bool => (bool) DB::scalar("SELECT has_table_privilege(?, 'config.categories', ?)", [$role, $privilege]);
    $column = fn (string $role, string $column, string $privilege): bool => (bool) DB::scalar("SELECT has_column_privilege(?, 'config.categories', ?, ?)", [$role, $column, $privilege]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'citizen.categories(text[])'))->toBe($role === 'gms_citizen', $role)
            ->and($can($role, 'config.category_translation_state(uuid, text, text)'))->toBe($role === 'gms_staff', $role)
            ->and($table($role, 'SELECT'))->toBe(in_array($role, ['gms_staff', 'gms_worker'], true), $role)
            ->and($table($role, 'DELETE'))->toBeFalse($role)
            ->and($table($role, 'TRUNCATE'))->toBeFalse($role)
            ->and($column($role, 'key', 'UPDATE'))->toBeFalse($role)
            ->and($column($role, 'id', 'INSERT'))->toBeFalse($role)
            ->and($column($role, 'name', 'UPDATE'))->toBe($role === 'gms_staff', $role)
            ->and($column($role, 'key', 'INSERT'))->toBe($role === 'gms_staff', $role);
    }

    $id = catMake('visible');
    expect(test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT key FROM config.categories WHERE id = ?', [$id])))->toBe('visible')
        ->and(catAs($this->officer, fn () => DB::scalar('SELECT count(*) FROM config.categories')))->toBe(1);
});

it('keeps names trimmed, refuses a loop by name, and dates each change', function () {
    $a = catMake('loop_a');
    $b = catMake('loop_b', $a);
    $old = (string) DB::scalar("INSERT INTO config.categories (key, name, created_at, updated_at) VALUES ('dated', 'Dated', now() - interval '2 days', now() - interval '2 days') RETURNING id");

    $outcome = catAs($this->owner, function () use ($a, $b, $old) {
        $untrimmed = catThrown(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.categories (key, name) VALUES ('untrimmed', ' Untrimmed ')")));
        $loop = catThrown(fn () => DB::transaction(fn () => DB::update('UPDATE config.categories SET parent_id = ? WHERE id = ?', [$b, $a])));
        DB::update("UPDATE config.categories SET name = 'Dated' WHERE id = ?", [$old]);
        $sameTouched = DB::scalar('SELECT updated_at > created_at + interval \'1 day\' FROM config.categories WHERE id = ?', [$old]);
        app(UpdateCategory::class)->handle($this->owner, $old, ['sort_order' => 7]);
        DB::statement('RESET ROLE');

        return [$untrimmed, $loop, DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'config.category_updated'"), $sameTouched,
            DB::scalar('SELECT updated_at > created_at + interval \'1 day\' FROM config.categories WHERE id = ?', [$old]),
            json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'config.category_updated'"), true)];
    });

    expect($outcome[0])->toBeInstanceOf(QueryException::class)
        ->and($outcome[0]->getCode())->toBe('23514')
        ->and($outcome[1]?->getMessage())->toContain('a category cannot sit under itself')
        ->and($outcome[2])->toBe(1)
        ->and($outcome[3])->toBeTrue()
        ->and($outcome[4])->toBeTrue()
        ->and($outcome[5])->toBe(['changes' => ['sort_order' => [0, 7]]]);
});

it('changes nothing for staff who are not content owners, and hides a branch under an inactive top', function () {
    $id = catMake('guarded');
    $top = catMake('closed_top', active: false);
    catMake('open_child', $top);

    $updated = catAs($this->officer, fn () => DB::update("UPDATE config.categories SET name = 'Changed name' WHERE id = ?", [$id]));
    $tree = test()->asRole('gms_citizen', null, fn () => app(CitizenDirectory::class)->categories('en'));

    expect($updated)->toBe(0)
        ->and(DB::scalar('SELECT name FROM config.categories WHERE id = ?', [$id]))->toBe('Synthetic guarded')
        ->and(catKeys($tree))->toBe(['guarded']);
});
