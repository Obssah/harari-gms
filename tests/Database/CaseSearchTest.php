<?php

use App\Actions\Cases\SearchCases;
use App\Domain\Cases\SearchTimedOut;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Staff case search (C04; issue #242; ADR-0005; Q89). Synthetic staff,
| cases and descriptions only.
*/

/** A case officer scoped to $office. */
function csrStaff(string $name, string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$id, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of $office with a description in $language. */
function csrCase(string $reference, string $description, string $language = 'en', ?string $office = null): string
{
    $id = test()->case($reference, $office ?? test()->office);
    DB::update('UPDATE cases.cases SET description = ?, description_language = ? WHERE id = ?', [$description, $language, $id]);

    return $id;
}

/** @return list<string> the references found, best first */
function csrFind(StaffUser $user, string $query, ?string $state = null, ?string $office = null, int $limit = 25): array
{
    return test()->asRole('gms_staff', $user->id, fn () => array_map(
        fn (array $row): string => $row['reference'],
        app(SearchCases::class)->handle($user, $query, $state, $office, $limit),
    ));
}

/** The SQLSTATE of a statement as gms_staff for $user; '' when it passes. */
function csrState(StaffUser $user, string $sql, array $bindings = []): string
{
    return test()->asRole('gms_staff', $user->id, function () use ($sql, $bindings): string {
        try {
            DB::select($sql, $bindings);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Csr');
    $this->approver = $this->staff('Approver Csr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CSR-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CSR-B', 'Synthetic office B') RETURNING id");
    $this->officer = csrStaff('Officer Csr', $this->office);
    $this->water = csrCase('HR-2026-CSR01', 'The water supply in our kebele has been cut for three weeks.');
    $this->power = csrCase('HR-2026-CSR02', 'No electricity at the health post since the storm.');
});

it('finds a case by its reference, typed in any case, ahead of any text match', function () {
    csrCase('HR-2026-CSR03', 'Someone wrote hr-2026-csr02 in this description.');

    $rows = $this->asRole('gms_staff', $this->officer->id, fn () => app(SearchCases::class)->handle($this->officer, '  hr-2026-csr02 '));

    expect(array_column($rows, 'reference'))->toBe(['HR-2026-CSR02', 'HR-2026-CSR03'])
        ->and($rows[0]['matched'])->toBe('reference')
        ->and($rows[1]['matched'])->toBe('description')
        ->and($rows[0]['rank'])->toBeGreaterThan($rows[1]['rank'])
        ->and(array_keys($rows[0]))->toBe(['id', 'reference', 'state', 'lead_office_id', 'lead_office_name', 'created_at', 'matched', 'rank'])
        ->and($rows[0]['id'])->toBe($this->power)
        ->and($rows[0]['lead_office_id'])->toBe($this->office)
        ->and($rows[0]['lead_office_name'])->toBe('Synthetic office A')
        ->and($rows[0]['state'])->toBe('registered');
});

it('finds the words of a description, whatever their case', function () {
    expect(csrFind($this->officer, 'WATER Supply'))->toBe(['HR-2026-CSR01'])
        ->and(csrFind($this->officer, 'storm health'))->toBe(['HR-2026-CSR02'])
        ->and(csrFind($this->officer, 'road repair'))->toBe([]);
});

it('finds a part of a word and a near spelling', function () {
    $near = $this->asRole('gms_staff', $this->officer->id, fn () => app(SearchCases::class)->handle($this->officer, 'electrisity'));

    expect(csrFind($this->officer, 'electric'))->toBe(['HR-2026-CSR02'])
        ->and(csrFind($this->officer, 'TRICIT'))->toBe(['HR-2026-CSR02'])
        ->and(array_column($near, 'reference'))->toBe(['HR-2026-CSR02'])
        ->and($near[0]['rank'])->toBeGreaterThan(0.5)
        ->and(csrFind($this->officer, 'kebel'))->toBe(['HR-2026-CSR01']);
});

it('compares text in its normal form', function () {
    csrCase('HR-2026-CSR12', 'Ask at the résumé office.');

    expect(csrFind($this->officer, "RE\u{301}SUME\u{301}"))->toBe(['HR-2026-CSR12']);
});

it('takes % and _ as the characters they are', function () {
    csrCase('HR-2026-CSR04', 'They asked for the file_number and a fee of 50%');

    expect(csrFind($this->officer, '50%'))->toBe(['HR-2026-CSR04'])
        ->and(csrFind($this->officer, '%%'))->toBe([])
        ->and(csrFind($this->officer, 'f%e'))->toBe([])
        ->and(csrFind($this->officer, 'k_d'))->toBe([])
        ->and(csrFind($this->officer, 'file_n'))->toBe(['HR-2026-CSR04'])
        ->and(csrFind($this->officer, '0\\'))->toBe([]);
});

it('folds the Amharic homophone letters, in Amharic text only', function () {
    csrCase('HR-2026-CSR05', 'ሐኪም ቤቱ ተዘግቷል', 'am');
    csrCase('HR-2026-CSR06', 'ሐኪም ቤቱ ተዘግቷል', 'har');
    csrCase('HR-2026-CSR07', 'ዐይኑ ታመመ ፀሐይ', 'am');

    expect(csrFind($this->officer, 'ሀኪም'))->toBe(['HR-2026-CSR05'])
        ->and(csrFind($this->officer, 'ኀኪም'))->toBe(['HR-2026-CSR05'])
        ->and(csrFind($this->officer, 'ሐኪም'))->toEqualCanonicalizing(['HR-2026-CSR05', 'HR-2026-CSR06'])
        ->and(csrFind($this->officer, 'አይኑ'))->toBe(['HR-2026-CSR07'])
        ->and(csrFind($this->officer, 'ጸሀይ'))->toBe(['HR-2026-CSR07']);
});

it('finds Amharic text by its words, a part of a word or a near spelling, each alone', function () {
    csrCase('HR-2026-CSR13', 'ሐኪም ቤቱ ዛሬም ነገም እስከ ሳምንቱ መጨረሻ ድረስ በሙሉ ለሁሉም ሰው ተዘግቷል፤ የመሥሪያ ቤቱ ሐኪሞቻችን', 'am');

    $ranks = $this->asRole('gms_staff', $this->officer->id, fn () => array_map(
        fn (string $query): float => app(SearchCases::class)->handle($this->officer, $query)[0]['rank'],
        ['ሐኪም', 'ሀኪም'],
    ));

    expect(csrFind($this->officer, 'ተዘግቷል ሳምንቱ ሐኪም'))->toBe(['HR-2026-CSR13'])
        ->and(csrFind($this->officer, 'ዘግቷ'))->toBe(['HR-2026-CSR13'])
        ->and(csrFind($this->officer, 'ተዘግቷለ'))->toBe(['HR-2026-CSR13'])
        ->and(csrFind($this->officer, 'ሥሪ'))->toBe(['HR-2026-CSR13'])
        ->and(csrFind($this->officer, 'ሐኪሞቻችነ'))->toBe(['HR-2026-CSR13'])
        ->and($ranks[0])->toBe($ranks[1]);
});

it('keeps the folded text in a generated column', function () {
    $folded = DB::scalar("SELECT cases.search_fold('ሐሑሒሓሔሕሖ ኀኁኂኃኄኅኆ ኸኹኺኻኼኽኾ ሠሡሢሣሤሥሦ ዐዑዒዓዔዕዖ ፀፁፂፃፄፅፆ ABC', 'am')");
    $id = csrCase('HR-2026-CSR08', 'Ｗater ሐ', 'om');

    expect($folded)->toBe('ሀሁሂሃሄህሆ ሀሁሂሃሄህሆ ሀሁሂሃሄህሆ ሰሱሲሳሴስሶ አኡኢኣኤእኦ ጸጹጺጻጼጽጾ abc')
        ->and(DB::scalar("SELECT cases.search_fold('ሐ ABC', 'har')"))->toBe('ሐ abc')
        ->and(DB::scalar("SELECT cases.search_fold('ሐ ABC', 'en')"))->toBe('ሐ abc')
        ->and(DB::scalar("SELECT cases.search_fold(e'e\\u0301', 'en')"))->toBe("\u{e9}")
        ->and(DB::scalar('SELECT description_search FROM cases.cases WHERE id = ?', [$id]))->toBe('ｗater ሐ')
        ->and(DB::scalar("SELECT provolatile FROM pg_proc WHERE oid = 'cases.search_fold(text, text)'::regprocedure"))->toBe('i');
});

it('filters by state and by lead office', function () {
    $supervisor = $this->staff('Supervisor Csr');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'supervisor', 'region', ?, ?)",
        [$supervisor, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$supervisor]);
    $regional = StaffUser::query()->findOrFail($supervisor);
    csrCase('HR-2026-CSR09', 'The water point at the school is broken.', office: $this->otherOffice);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'triage', state_changed_at = now() WHERE id = ?", [$this->water]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(csrFind($regional, 'water'))->toEqualCanonicalizing(['HR-2026-CSR01', 'HR-2026-CSR09'])
        ->and(csrFind($regional, 'water', state: 'triage'))->toBe(['HR-2026-CSR01'])
        ->and(csrFind($regional, 'water', state: 'registered'))->toBe(['HR-2026-CSR09'])
        ->and(csrFind($regional, 'water', office: $this->otherOffice))->toBe(['HR-2026-CSR09'])
        ->and(csrFind($regional, 'hr-2026-csr01', office: $this->otherOffice))->toBe([]);
});

it('finds nothing the person may not see: another office, or a case they are excluded from', function () {
    $stranger = csrStaff('Stranger Csr', $this->otherOffice);
    $excluded = csrStaff('Excluded Csr', $this->office);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->water, $excluded->id]);

    expect(csrFind($stranger, 'water'))->toBe([])
        ->and(csrFind($stranger, 'HR-2026-CSR01'))->toBe([])
        ->and(csrFind($excluded, 'water'))->toBe([])
        ->and(csrFind($excluded, 'HR-2026-CSR01'))->toBe([])
        ->and(csrFind($excluded, 'electricity'))->toBe(['HR-2026-CSR02']);
});

it('puts the best match first, the newest first among equals, up to the limit', function () {
    csrCase('HR-2026-CSR10', 'Water, water and more water: the water tank leaks water.');
    DB::update("UPDATE cases.cases SET created_at = now() - interval '1 day' WHERE id = ?", [$this->water]);
    csrCase('HR-2026-CSR11', 'The water supply in our kebele has been cut for three weeks.');

    expect(csrFind($this->officer, 'water'))->toBe(['HR-2026-CSR10', 'HR-2026-CSR11', 'HR-2026-CSR01'])
        ->and(csrFind($this->officer, 'water', limit: 1))->toBe(['HR-2026-CSR10'])
        ->and(csrFind($this->officer, 'the', limit: SearchCases::MAX_RESULTS))->toHaveCount(4);
});

it('finds a tombstoned case by its reference only', function () {
    DB::update("UPDATE cases.cases SET description = NULL, description_language = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->water]);

    expect(csrFind($this->officer, 'water'))->toBe([])
        ->and(csrFind($this->officer, 'HR-2026-CSR01'))->toBe(['HR-2026-CSR01'])
        ->and(DB::scalar('SELECT description_search FROM cases.cases WHERE id = ?', [$this->water]))->toBeNull();
});

it('refuses a search of fewer than 2 or more than 200 characters, or outside 1 to 100 cases', function (string $query, int $limit) {
    expect(fn () => csrFind($this->officer, $query, limit: $limit))->toThrow(InvalidArgumentException::class);
})->with([
    'one character' => [' w ', 25],
    'blank' => ['   ', 25],
    'too long' => [str_repeat('a', 201), 25],
    'no cases' => ['water', 0],
    'too many' => ['water', SearchCases::MAX_RESULTS + 1],
]);

it('takes 2 and 200 characters, and a limit of 1 and of 100', function () {
    expect(csrFind($this->officer, 'wa', limit: 1))->toBe(['HR-2026-CSR01'])
        ->and(csrFind($this->officer, str_repeat('a', 200), limit: 100))->toBe([])
        ->and(csrState($this->officer, 'SELECT * FROM cases.search_cases(?, NULL, NULL, NULL)', ['water']))->toBe('22023')
        ->and(csrState($this->officer, 'SELECT * FROM cases.search_cases(NULL, NULL, NULL, 25)'))->toBe('22023');
});

it('runs as the caller, for gms_staff only, and keeps the search column out of reach of writes', function () {
    expect(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'cases.search_cases(text, text, uuid, integer, date, date)'::regprocedure"))->toBeFalse();
    foreach (['gms_staff' => true, 'gms_citizen' => false, 'gms_worker' => false, 'gms_report' => false, 'public' => false] as $role => $allowed) {
        expect(DB::scalar("SELECT has_function_privilege(?, 'cases.search_cases(text, text, uuid, integer, date, date)', 'EXECUTE')", [$role]))->toBe($allowed, $role);
    }
    expect(fn () => DB::update("UPDATE cases.cases SET description_search = 'x' WHERE id = ?", [$this->water]))
        ->toThrow(QueryException::class);
});

it('runs the search under its own statement timeout, set for its transaction (Q204)', function () {
    $seen = [];
    DB::listen(function ($query) use (&$seen): void {
        $seen[] = [$query->sql, $query->bindings];
    });

    expect(csrFind($this->officer, 'water'))->toBe(['HR-2026-CSR01']);

    $timeout = array_search(["SELECT set_config('statement_timeout', ?, true)", ['5000ms']], $seen, true);
    $search = array_key_first(array_filter($seen, fn (array $q): bool => str_contains($q[0], 'cases.search_cases(')));
    expect($timeout)->toBeInt()
        ->and($search)->toBeInt()
        ->and($timeout)->toBeLessThan($search);

    config(['gms.search.timeout_ms' => 20]);
    expect(SearchCases::timeoutMs())->toBe(100);
});

it('stops a search that runs past its timeout, and says so (Q204)', function () {
    // The search function made slow inside this test's transaction only.
    DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION cases.search_cases(p_query text, p_state text, p_office_id uuid, p_limit integer,
                                                      p_filed_from date DEFAULT NULL, p_filed_to date DEFAULT NULL)
        RETURNS TABLE (id uuid, reference text, state text, lead_office_id uuid, created_at timestamptz, matched text, rank real)
        LANGUAGE plpgsql VOLATILE
        SET search_path = pg_catalog, pg_temp
        AS $$ BEGIN PERFORM pg_sleep(3); END $$
        SQL);
    config(['gms.search.timeout_ms' => 200]);

    $started = microtime(true);
    expect(fn () => csrFind($this->officer, 'water'))->toThrow(SearchTimedOut::class)
        ->and(microtime(true) - $started)->toBeLessThan(2.0)
        ->and(DB::scalar('SELECT 1'))->toBe(1);
});

it('narrows to the days the case was filed, Addis Ababa days, both included (issue #1209)', function () {
    // 21:30 UTC on 30 November is 00:30 on 1 December in Addis Ababa.
    DB::update("UPDATE cases.cases SET created_at = '2026-11-30 21:30:00+00' WHERE id = ?", [$this->water]);
    $late = csrCase('HR-2026-CSR31', 'The water meter was read twice.');
    DB::update("UPDATE cases.cases SET created_at = '2026-11-30 20:30:00+00' WHERE id = ?", [$late]);
    csrCase('HR-2026-CSR32', 'Water was cut again this week.');
    $find = function (?string $from, ?string $to): array {
        $found = test()->asRole('gms_staff', $this->officer->id, fn () => array_column(
            app(SearchCases::class)->handle($this->officer, 'water', null, null, 25, $from, $to),
            'reference',
        ));
        sort($found);

        return $found;
    };

    expect($find('2026-12-01', '2026-12-01'))->toBe(['HR-2026-CSR01'])
        ->and($find('2026-11-30', '2026-11-30'))->toBe(['HR-2026-CSR31'])
        ->and($find(null, '2026-11-30'))->toBe(['HR-2026-CSR31'])
        ->and($find('2026-11-30', null))->toBe(['HR-2026-CSR01', 'HR-2026-CSR31', 'HR-2026-CSR32'])
        ->and($find(null, null))->toBe(['HR-2026-CSR01', 'HR-2026-CSR31', 'HR-2026-CSR32'])
        // four arguments search as before
        ->and(count($this->asRole('gms_staff', $this->officer->id, fn () => DB::select("SELECT * FROM cases.search_cases('water', NULL, NULL, 25)"))))->toBe(3);
});

it('refuses a first filing day after the last (issue #1209)', function () {
    expect(csrState($this->officer, "SELECT * FROM cases.search_cases('water', NULL, NULL, 25, '2026-12-02', '2026-12-01')"))->toBe('22023')
        ->and(csrState($this->officer, "SELECT * FROM cases.search_cases('water', NULL, NULL, 25, '2026-12-01', '2026-12-01')"))->toBe('')
        ->and(fn () => $this->asRole('gms_staff', $this->officer->id, fn () => app(SearchCases::class)->handle($this->officer, 'water', null, null, 25, '2026-12-02', '2026-12-01')))
        ->toThrow(InvalidArgumentException::class);
});
