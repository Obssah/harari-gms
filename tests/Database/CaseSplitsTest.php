<?php

use App\Actions\Cases\LinkCases;
use App\Actions\Cases\ListLinkedCases;
use App\Actions\Cases\SplitCase;
use App\Actions\Cases\UnlinkCases;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Splitting a case with several issues (issue #323; staff-console-map.md
| C08 SplitCase; domain-model.md §3.3; Q122). Synthetic staff, cases and
| categories only.
*/

const CSP_OFFICE = '00000000-0000-7000-8000-000000000f91';

const CSP_OTHER_OFFICE = '00000000-0000-7000-8000-000000000f92';

const CSP_TEXT = 'Synthetic: the water point is broken, and the kebele office charged a fee for a free letter.';

/** A member of staff with $role, scoped to the region, or to one office. */
function cspStaff(string $name, string $role, ?string $office = null, string $scopeKind = 'region'): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? $scopeKind : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** An offered leaf category. */
function cspCategory(string $key, bool $active = true): string
{
    return (string) DB::scalar('INSERT INTO config.categories (key, name, active) VALUES (?, ?, ?) RETURNING id', [$key, 'Synthetic '.$key, $active]);
}

/** A filed case at CSP_OFFICE, as the citizen site would leave it. */
function cspCase(string $reference, string $sensitivity = 'normal'): string
{
    $case = test()->case($reference, CSP_OFFICE, $sensitivity);
    DB::update(
        "UPDATE cases.cases SET channel = 'web', filed_by = 'representative', identity_mode = 'anonymous', locale = 'am',
                category_id = ?, description = ?, description_language = 'en', incident_date = '2026-11-30',
                map_point = NULL, is_urgent = true
         WHERE id = ?",
        [test()->firstCategory, CSP_TEXT, $case],
    );

    return $case;
}

/** Force a case's state, as the transition function would. */
function cspForce(string $case, array $values): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($values)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($values), $case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @param  list<string>  $categories */
function cspSplit(StaffUser $user, string $case, array $categories, string $reason = 'Two separate issues: water point and a fee.'): array
{
    return app(SplitCase::class)->handle($user, $case, $categories, $reason, '192.0.2.95');
}

/** The SQLSTATE of cases.split_case called directly as gms_staff, or '' if it ran. */
function cspDirect(StaffUser $user, string $case, string $categories, string $reason = 'Two issues.'): string
{
    try {
        test()->asRole('gms_staff', $user->id, fn () => DB::select(
            'SELECT cases.split_case(?::uuid, ?::uuid[], ?, NULL)', [$case, $categories, $reason],
        ));

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

/** A receipt holding $case, as citizen.register_case leaves it. Returns the receipt code. */
function cspReceipt(string $case): ReceiptCode
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $case]);

    return $code;
}

function cspCaseCount(): int
{
    return (int) DB::scalar('SELECT count(*) FROM cases.cases');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Csp');
    $this->approver = $this->staff('Approver Csp');
    $this->firstCategory = cspCategory('csp_water');
    $this->fee = cspCategory('csp_fee');
    $this->road = cspCategory('csp_road');
    $this->supervisor = cspStaff('Supervisor Csp', 'supervisor');
    $this->case = cspCase('HR-2026-CSP01');
});

it('splits off one new case per category, each with a copy of the filing', function () {
    $parts = cspSplit($this->supervisor, $this->case, [$this->fee, $this->road], "  Two separate issues: water point and a fee.\n");

    expect($parts)->toHaveCount(2);
    foreach ([$this->fee, $this->road] as $i => $category) {
        $part = DB::selectOne(
            'SELECT state, reference, notice_tag, channel, filed_by, identity_mode, filer_ref, locale, category_id, questionnaire_version_id,
                    description, description_language, incident_date::text, is_urgent, sensitivity, lead_office_id, closed_at, primary_case_id
             FROM cases.cases WHERE id = ?',
            [$parts[$i]],
        );
        expect($part)->toMatchObject([
            'state' => 'registered', 'channel' => 'web', 'filed_by' => 'representative', 'identity_mode' => 'anonymous',
            'filer_ref' => null, 'locale' => 'am', 'category_id' => $category, 'questionnaire_version_id' => null,
            'description' => CSP_TEXT, 'description_language' => 'en', 'incident_date' => '2026-11-30', 'is_urgent' => true,
            'sensitivity' => 'normal', 'lead_office_id' => null, 'closed_at' => null, 'primary_case_id' => null,
        ])
            ->and($part->reference)->toMatch('/^GMS-\d{4}-\d{6}$/')
            ->and($part->notice_tag)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}$/');
    }

    expect(DB::selectOne('SELECT state, category_id, description FROM cases.cases WHERE id = ?', [$this->case]))
        ->toEqual((object) ['state' => 'registered', 'category_id' => $this->firstCategory, 'description' => CSP_TEXT])
        ->and(DB::scalar('SELECT count(DISTINCT reference) FROM cases.cases WHERE id = ANY (?::uuid[])', ['{'.implode(',', $parts).'}']))->toBe(2)
        ->and(DB::select('SELECT case_id, linked_case_id, kind, reason, created_by FROM cases.case_links WHERE linked_case_id = ? ORDER BY created_at, id', [$this->case]))
        ->toEqual(array_map(fn (string $part): object => (object) [
            'case_id' => $part, 'linked_case_id' => $this->case, 'kind' => 'split_from',
            'reason' => 'Two separate issues: water point and a fee.', 'created_by' => $this->supervisor->id,
        ], $parts));
});

it('audits the split on the original and on each new case', function () {
    $parts = cspSplit($this->supervisor, $this->case, [$this->fee, $this->road]);

    expect(DB::select("SELECT actor_ref, actor_role, case_id, subject, host(source_ip) AS ip FROM audit.events WHERE action = 'case.split'"))
        ->toEqual([(object) [
            'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $this->case,
            'subject' => 'cases.cases:'.$this->case, 'ip' => '192.0.2.95',
        ]])
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'case.split'"), true))->toBe(['into' => $parts])
        ->and(DB::select("SELECT case_id, data::jsonb->>'from' AS from_case, data::jsonb->>'category_id' AS category, actor_role FROM audit.events WHERE action = 'case.split_from' ORDER BY id"))
        ->toEqual([
            (object) ['case_id' => $parts[0], 'from_case' => $this->case, 'category' => $this->fee, 'actor_role' => 'supervisor'],
            (object) ['case_id' => $parts[1], 'from_case' => $this->case, 'category' => $this->road, 'actor_role' => 'supervisor'],
        ]);
});

it('opens the new cases with the filer\'s receipt, keeps the exclusions and copies the notice choices', function () {
    $code = cspReceipt($this->case);
    $other = cspReceipt($this->case);
    $excluded = cspStaff('Excluded Supervisor Csp', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official')", [$this->case, $excluded->id]);
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{push}', true)", [$this->case]);

    [$part] = cspSplit($this->supervisor, $this->case, [$this->fee]);
    $reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$part]);

    expect(array_keys(app(OpenReceipt::class)->handle($code->display(), '492107')->proofs))->toEqualCanonicalizing([$this->case, $part])
        ->and(array_keys(app(OpenReceipt::class)->handle($other->display(), '492107')->proofs))->toEqualCanonicalizing([$this->case, $part])
        ->and(DB::select('SELECT staff_id, source FROM cases.case_exclusions WHERE case_id = ?', [$part]))
        ->toEqual([(object) ['staff_id' => $excluded->id, 'source' => 'reported_official']])
        ->and($this->visibleTo($excluded->id))->not->toContain($reference)
        ->and($this->visibleTo($this->supervisor->id))->toContain($reference)
        ->and(DB::selectOne('SELECT channels, discreet FROM messaging.notice_preferences WHERE case_id = ?', [$part]))
        ->toEqual((object) ['channels' => '{push}', 'discreet' => true]);
});

it('splits a case in triage, a senior-official case in the independent queue, and an identified filing', function () {
    cspForce($this->case, ['state' => 'triage']);
    expect(cspSplit($this->supervisor, $this->case, [$this->fee]))->toHaveCount(1);

    $handler = cspStaff('Handler Csp', 'independent_queue_handler', scopeKind: 'independent_queue');
    $senior = cspCase('HR-2026-CSP02', 'senior_official');
    [$part] = cspSplit($handler, $senior, [$this->road]);
    expect(DB::scalar('SELECT sensitivity FROM cases.cases WHERE id = ?', [$part]))->toBe('senior_official')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'case.split' AND case_id = ?", [$senior]))->toBe('independent_queue_handler')
        ->and(fn () => cspSplit($this->supervisor, $senior, [$this->road]))->toThrow(CaseNotFound::class);

    $identified = cspCase('HR-2026-CSP03');
    $filer = '00000000-0000-7000-8000-000000000f93';
    DB::update("UPDATE cases.cases SET identity_mode = 'identified', filer_ref = ? WHERE id = ?", [$filer, $identified]);
    [$part] = cspSplit($this->supervisor, $identified, [$this->fee]);
    expect(DB::selectOne('SELECT identity_mode, filer_ref FROM cases.cases WHERE id = ?', [$part]))
        ->toEqual((object) ['identity_mode' => 'identified', 'filer_ref' => $filer]);
});

it('refuses a split by anyone but a supervisor who sees the case, after routing, or of a confidential filing', function () {
    $officer = cspStaff('Officer Csp', 'case_officer');
    $elsewhere = cspStaff('Elsewhere Supervisor Csp', 'supervisor', CSP_OTHER_OFFICE);
    $before = cspCaseCount();

    expect(fn () => cspSplit($officer, $this->case, [$this->fee]))->toThrow(TransitionRefused::class)
        ->and(fn () => cspSplit($elsewhere, $this->case, [$this->fee]))->toThrow(CaseNotFound::class)
        ->and(fn () => cspSplit($this->supervisor, '00000000-0000-7000-8000-000000000f99', [$this->fee]))->toThrow(CaseNotFound::class)
        ->and(fn () => cspSplit($this->supervisor, 'not-a-case', [$this->fee]))->toThrow(CaseNotFound::class);

    $confidential = cspCase('HR-2026-CSP04');
    DB::update("UPDATE cases.cases SET identity_mode = 'confidential' WHERE id = ?", [$confidential]);
    $routed = cspCase('HR-2026-CSP05');
    cspForce($routed, ['state' => 'assigned']);
    $closed = cspCase('HR-2026-CSP06');
    cspForce($closed, ['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()]);

    foreach ([$confidential, $routed, $closed] as $case) {
        expect(fn () => cspSplit($this->supervisor, $case, [$this->fee]))->toThrow(TransitionNotAllowed::class);
    }
    expect(cspCaseCount())->toBe($before + 3);
});

it('needs a reason and 1 to 9 categories the citizen site offers', function () {
    $closed = cspCategory('csp_closed', active: false);
    $parent = cspCategory('csp_parent');
    DB::insert("INSERT INTO config.categories (key, name, parent_id) VALUES ('csp_child', 'Synthetic child', ?)", [$parent]);
    $before = cspCaseCount();
    $ten = array_fill(0, 10, $this->fee);

    expect(fn () => cspSplit($this->supervisor, $this->case, [$this->fee], " \n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, [$this->fee], str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, $ten))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, ['csp_fee']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, ['00000000-0000-7000-8000-000000000f98']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, [$this->fee, $closed]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cspSplit($this->supervisor, $this->case, [$parent]))->toThrow(InvalidArgumentException::class)
        ->and(cspCaseCount())->toBe($before);

    // The database's own limits, past the action's checks.
    expect(cspDirect($this->supervisor, $this->case, '{'.implode(',', $ten).'}'))->toBe('22023')
        ->and(cspDirect($this->supervisor, $this->case, '{}'))->toBe('22023')
        ->and(cspDirect($this->supervisor, $this->case, '{'.$this->fee.',NULL}'))->toBe('22023')
        ->and(cspDirect($this->supervisor, $this->case, '{'.$this->fee.'}', str_repeat('x', 1000)))->toBe('')
        ->and(cspDirect($this->supervisor, $this->case, '{'.implode(',', array_fill(0, 9, $this->fee)).'}'))->toBe('');
});

it('lists the split links by direction, and never removes them', function () {
    [$part] = cspSplit($this->supervisor, $this->case, [$this->fee]);
    $list = fn (string $case): array => $this->asRole('gms_staff', $this->supervisor->id,
        fn () => app(ListLinkedCases::class)->handle($this->supervisor, $case));

    $fromOriginal = $list($this->case);
    $fromPart = $list($part);
    expect($fromOriginal)->toHaveCount(1)
        ->and($fromOriginal[0])->toMatchArray(['kind' => 'split_into', 'case_id' => $part, 'reason' => 'Two separate issues: water point and a fee.'])
        ->and($fromPart[0])->toMatchArray(['id' => $fromOriginal[0]['id'], 'kind' => 'split_from', 'case_id' => $this->case])
        ->and(fn () => app(UnlinkCases::class)->handle($this->supervisor, $fromOriginal[0]['id'], 'Not the same filing.'))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => app(LinkCases::class)->handle($this->supervisor, $this->case, $part, 'Related.'))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT removed_at FROM cases.case_links WHERE id = ?', [$fromOriginal[0]['id']]))->toBeNull();

    $other = cspCase('HR-2026-CSP07');
    $link = app(LinkCases::class)->handle($this->supervisor, $this->case, $other, 'Same water point.');
    app(UnlinkCases::class)->handle($this->supervisor, $link, 'Not the same water point.');
    expect(DB::scalar('SELECT removed_at IS NOT NULL FROM cases.case_links WHERE id = ?', [$link]))->toBeTrue();
});
