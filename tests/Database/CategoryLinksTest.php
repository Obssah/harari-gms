<?php

use App\Actions\Intake\FilingErrors;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Categories linked to cases and SLA policies (D03; issue #262; Q98).
| Synthetic categories and complaints only. Filings run as gms_citizen
| through citizen.register_case, as on the citizen site.
*/

const CLK_WOREDA = '00000000-0000-7000-8000-0000000262a1';
const CLK_UNKNOWN = '00000000-0000-7000-8000-0000000262ff';

function clkCategory(string $key, ?string $parent = null, bool $active = true): string
{
    return (string) DB::scalar(
        'INSERT INTO config.categories (key, parent_id, name, active) VALUES (?, ?, ?, ?) RETURNING id',
        [$key, $parent, 'Synthetic '.$key, $active],
    );
}

/**
 * File on $category as gms_citizen, in a savepoint that is always rolled
 * back: the SQLSTATE and category reason, '' when filed.
 *
 * @return array{0: string, 1: ?string}
 */
function clkFile(?string $category): array
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        DB::select('SELECT case_id FROM citizen.register_case(?::jsonb, ?, ?)', [
            json_encode([
                'identity_mode' => 'anonymous', 'channel' => 'web', 'locale' => 'en',
                'description' => 'Synthetic test complaint.', 'description_language' => 'en',
                'woreda_id' => CLK_WOREDA, 'category_id' => $category,
            ], JSON_THROW_ON_ERROR),
            'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
        ]);
        $result = ['', null];
    } catch (QueryException $e) {
        $result = [(string) $e->getCode(), FilingErrors::category($e)];
    }
    DB::rollBack();

    return $result;
}

/** The SQLSTATE and category reason of a statement as the superuser, in a savepoint; '' when it passes. */
function clkState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();

    try {
        DB::statement($sql, $bindings);
        $state = '';
    } catch (QueryException $e) {
        $state = trim($e->getCode().' '.FilingErrors::category($e));
    }
    DB::rollBack();

    return $state;
}

beforeEach(function () {
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-CLK', 'Synthetic woreda', 'urban')", [CLK_WOREDA]);

    // water > supply > {no_water, closed_leaf}; water > billing (closed) > overcharge; roads (no children); old (closed).
    $this->water = clkCategory('clk_water');
    $this->supply = clkCategory('clk_supply', $this->water);
    $this->noWater = clkCategory('clk_no_water', $this->supply);
    $this->closedLeaf = clkCategory('clk_closed_leaf', $this->supply, false);
    $this->billing = clkCategory('clk_billing', $this->water, false);
    $this->overcharge = clkCategory('clk_overcharge', $this->billing);
    $this->roads = clkCategory('clk_roads');
    $this->old = clkCategory('clk_old', null, false);
    $this->onlyClosedChildren = clkCategory('clk_parks');
    clkCategory('clk_parks_old', $this->onlyClosedChildren, false);
});

it('files a case on a category the citizen site offers', function (string $category) {
    expect(clkFile($this->{$category}))->toBe(['', null]);
})->with([
    'a leaf three levels down' => ['noWater'],
    'a top category without children' => ['roads'],
    'a category whose children are all closed' => ['onlyClosedChildren'],
]);

it('files a case with no category yet', function () {
    expect(clkFile(null))->toBe(['', null]);
});

it('refuses a category the citizen site does not offer', function (string $category, string $reason) {
    expect(clkFile($this->{$category}))->toBe(['23514', 'category: '.$reason]);
})->with([
    'a closed top category' => ['old', 'this category is no longer offered'],
    'a closed leaf' => ['closedLeaf', 'this category is no longer offered'],
    'an open leaf under a closed one' => ['overcharge', 'this category is no longer offered'],
    'a category with open children' => ['supply', 'choose a category under this one'],
    'the top of a tree' => ['water', 'choose a category under this one'],
]);

it('refuses an unknown category by its foreign key', function () {
    expect(clkFile(CLK_UNKNOWN))->toBe(['23503', null]);
});

it('checks a case moved to another category, and keeps one whose category closes later', function () {
    $case = $this->case('GMS-2019-002621', null);
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->noWater, $case]);

    expect(clkState('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->old, $case]))->toBe('23514 category: this category is no longer offered')
        ->and(clkState('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->supply, $case]))->toBe('23514 category: choose a category under this one')
        ->and(clkState('UPDATE cases.cases SET category_id = ? WHERE id = ?', [CLK_UNKNOWN, $case]))->toBe('23503')
        ->and(clkState('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->roads, $case]))->toBe('')
        ->and(clkState('UPDATE cases.cases SET category_id = NULL WHERE id = ?', [$case]))->toBe('');

    // The category closes, or gains a child: the case keeps it and still changes otherwise.
    $other = $this->case('GMS-2019-002622', null);
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$this->roads, $other]);
    DB::update('UPDATE config.categories SET active = false WHERE id = ?', [$this->noWater]);
    clkCategory('clk_roads_night', $this->roads);
    expect(clkState('UPDATE cases.cases SET is_urgent = true, category_id = category_id WHERE id = ?', [$case]))->toBe('')
        ->and(clkState('UPDATE cases.cases SET is_urgent = true, category_id = category_id WHERE id = ?', [$other]))->toBe('')
        ->and(DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$case]))->toBe($this->noWater)
        ->and(DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$other]))->toBe($this->roads);
});

it('links SLA policies to real categories', function () {
    expect(clkState("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard')", [$this->noWater]))->toBe('')
        ->and(clkState("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard')", [CLK_UNKNOWN]))->toBe('23503')
        ->and(clkState("INSERT INTO sla.sla_policies (category_id, priority) VALUES (NULL, 'urgent') ON CONFLICT DO NOTHING"))->toBe('')
        ->and(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conname IN ('cases_category_id_fkey', 'sla_policies_category_id_fkey') AND contype = 'f' AND confrelid = 'config.categories'::regclass"))->toBe(2);
});

it('answers a citizen on an unknown or closed category with the place error', function () {
    $body = fn (string $category): array => [
        'description' => 'Synthetic test complaint: the water office has not answered for three months.',
        'description_language' => 'en', 'pin' => '492107', 'woreda_id' => CLK_WOREDA, 'category_id' => $category,
    ];
    $post = fn (array $body) => $this->asRole('gms_citizen', null, fn () => $this->postJson('/api/v1/cases?lang=en', $body));
    $place = 'This woreda, kebele or category is not known. Choose it again from the list.';

    $post($body($this->old))->assertStatus(422)->assertJsonPath('errors.category_id.0', $place)->assertJsonMissingPath('errors.woreda_id');
    $post($body($this->water))->assertStatus(422)->assertJsonPath('errors.category_id.0', $place);
    $post($body(CLK_UNKNOWN))->assertStatus(422)->assertJsonPath('errors.woreda_id.0', $place);
    $post($body($this->roads))->assertStatus(201);
});

it('tells a clerk at a desk why the category cannot be used', function () {
    $this->granter = $this->staff('Granter Clk');
    $this->approver = $this->staff('Approver Clk');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CLK', 'Synthetic office') RETURNING id");
    $clerk = $this->staff('Clerk Clk');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'intake_clerk', 'office', ?, ?, ?)",
        [$clerk, $office, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$clerk, $office]);
    $file = fn (string $category) => app(RegisterAssistedCase::class)->handle(
        StaffUser::query()->findOrFail($clerk),
        new Submission(channel: 'assisted', locale: 'om', description: 'Synthetic complaint taken at the desk.', descriptionLanguage: 'om',
            categoryId: $category, atDesk: true),
        '492107', $office, true, null, '192.0.2.162',
    );

    $thrown = null;
    try {
        DB::transaction(fn () => $file($this->supply));
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe('The case cannot be filed on this category (category: choose a category under this one).')
        ->and(DB::scalar('SELECT category_id FROM cases.cases WHERE id = ?', [$file($this->noWater)->caseId]))->toBe($this->noWater);
});

it('reads only the category refusals out of a database error', function () {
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

    expect(FilingErrors::category($error('23514', "ERROR:  category: choose a category under this one\nCONTEXT:  PL/pgSQL function")))->toBe('category: choose a category under this one')
        ->and(FilingErrors::category($error('23514', 'ERROR:  answers: kind needs an answer')))->toBeNull()
        ->and(FilingErrors::answers($error('23514', 'ERROR:  category: this category is no longer offered')))->toBeNull()
        ->and(FilingErrors::category($error('23503', 'ERROR:  category: this category is no longer offered')))->toBeNull();
});
