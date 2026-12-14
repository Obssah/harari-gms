<?php

use App\Actions\Cases\ListReportedParties;
use App\Actions\Cases\RemoveReportedParty;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Intake\RegisterAssistedCase;
use App\Actions\Intake\RegisterCase;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Intake\FilingParty;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The filer names the official at filing (screen A09; ADR-0035 part a;
| issue #946; domain-model.md §5; Q35, Q81). Synthetic offices, officials,
| staff and complaints only. Office A has a manager and a clerk under the
| manager; both hold triage roles across the region, so each sees a new
| case unless excluded from it. The citizen files as gms_citizen.
*/

/** A member of staff with $role, scoped to one office, or to the region (null). */
function fptStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function fptOffice(string $code, bool $active = true): string
{
    return (string) DB::scalar('INSERT INTO directory.offices (code, name, active) VALUES (?, ?, ?) RETURNING id', [$code, 'Synthetic office '.$code, $active]);
}

function fptPosition(string $office, string $code, ?string $parent = null): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, ?, 'Synthetic post', 3, ?) RETURNING id",
        [$unit, $code, $parent],
    );
}

/** An official, listed for filers unless $shown is false. */
function fptOfficial(string $position, string $name, ?StaffUser $staff = null, bool $shown = true, bool $active = true): string
{
    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, staff_user_id, shown_to_citizens, active) VALUES (?, ?, ?, ?, ?) RETURNING id',
        [$position, $name, $staff?->id, $shown, $active],
    );
}

function fptSubmission(?FilingParty $party, string $channel = 'web', bool $atDesk = false): Submission
{
    return new Submission(
        channel: $channel, locale: 'en', description: 'Synthetic: the cashier asked for money to stamp the form.',
        descriptionLanguage: 'en', atDesk: $atDesk, party: $party,
    );
}

/** Files as gms_citizen, in a savepoint: the new case's id. */
function fptFile(?FilingParty $party): string
{
    DB::statement('SAVEPOINT fpt_citizen');
    DB::statement('SET LOCAL ROLE gms_citizen');
    try {
        $case = app(RegisterCase::class)->handle(fptSubmission($party), '492107')->caseId;
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT fpt_citizen');
        DB::statement('RESET ROLE');

        throw $e;
    }
    DB::statement('RESET ROLE');
    DB::statement('RELEASE SAVEPOINT fpt_citizen');

    return $case;
}

/** The SQLSTATE and message of a citizen filing with a raw party, or '' when it passes; nothing stays. */
function fptRefusal(mixed $party): string
{
    $payload = ['identity_mode' => 'anonymous', 'channel' => 'web', 'locale' => 'en',
        'description' => 'Synthetic test complaint.', 'description_language' => 'en', 'party' => $party];
    DB::statement('SAVEPOINT fpt_raw');
    DB::statement('SET LOCAL ROLE gms_citizen');
    try {
        DB::select('SELECT * FROM citizen.register_case(?::jsonb, ?, ?)', [
            json_encode($payload, JSON_THROW_ON_ERROR), 'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
        ]);
        $result = '';
    } catch (QueryException $e) {
        preg_match('/ERROR:\s+([^\n(]+)/', (string) ($e->errorInfo[2] ?? ''), $m);
        $result = $e->getCode().' '.trim($m[1] ?? '');
    }
    DB::statement('ROLLBACK TO SAVEPOINT fpt_raw');
    DB::statement('RESET ROLE');

    return $result;
}

/** The SQLSTATE of a statement as $role, in its own savepoint; '' when it passes. */
function fptState(string $sql, array $bindings = [], ?string $role = null): string
{
    DB::statement('SAVEPOINT fpt_state');
    try {
        if ($role !== null) {
            DB::statement('SET LOCAL ROLE '.$role);
        }
        DB::statement($sql, $bindings);
        $result = '';
    } catch (QueryException $e) {
        $result = (string) $e->getCode();
    }
    DB::statement('ROLLBACK TO SAVEPOINT fpt_state');
    DB::statement('RESET ROLE');

    return $result;
}

function fptSees(StaffUser $user, string $case): bool
{
    return test()->asRole('gms_staff', $user->id, fn () => (bool) DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$case]));
}

/** @return list<string> "name:source", sorted */
function fptExcluded(string $case): array
{
    return array_map(fn (object $r): string => $r->name.':'.$r->source, DB::select(
        'SELECT s.name, e.source FROM cases.case_exclusions e JOIN access.staff_users s ON s.id = e.staff_id WHERE e.case_id = ? ORDER BY s.name, e.source',
        [$case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Fpt');
    $this->approver = $this->staff('Approver Fpt');
    $this->office = fptOffice('OFF-FPT-A');
    $this->otherOffice = fptOffice('OFF-FPT-B');

    $this->manager = fptStaff('Manager Fpt', 'triage_officer', null);
    $this->clerk = fptStaff('Clerk Fpt', 'triage_officer', null);
    $this->triage = fptStaff('Triage Fpt', 'triage_officer', null);
    $this->supervisor = fptStaff('Supervisor Fpt', 'supervisor', null);
    $this->admin = fptStaff('Admin Fpt', 'administrator', null);
    $this->owner = fptStaff('Owner Fpt', 'content_owner', null);

    $this->managerPost = fptPosition($this->office, 'P-MGR');
    $this->clerkPost = fptPosition($this->office, 'P-CLK', $this->managerPost);
    $this->managerOfficial = fptOfficial($this->managerPost, 'Synthetic Manager', $this->manager, shown: false);
    $this->clerkOfficial = fptOfficial($this->clerkPost, 'Synthetic Cashier', $this->clerk);
    $this->elsewhere = fptOfficial(fptPosition($this->otherOffice, 'P-OTH'), 'Synthetic Elsewhere');
});

it('records the named official as the filer\'s party and keeps them and their line manager from the case at once', function () {
    $case = fptFile(new FilingParty($this->office, $this->clerkOfficial));

    $party = DB::selectOne('SELECT * FROM cases.case_parties WHERE case_id = ?', [$case]);
    expect($party->office_id)->toBe($this->office)
        ->and($party->official_id)->toBe($this->clerkOfficial)
        ->and($party->added_by)->toBeNull()
        ->and($party->added_by_citizen)->toBeTrue()
        ->and($party->added_role)->toBe('citizen')
        ->and($party->official_hint)->toBeNull()
        ->and(fptExcluded($case))->toBe(['Clerk Fpt:reported_official', 'Manager Fpt:line_manager'])
        ->and(fptSees($this->clerk, $case))->toBeFalse()
        ->and(fptSees($this->manager, $case))->toBeFalse()
        ->and(fptSees($this->triage, $case))->toBeTrue();

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, subject, data, source_ip FROM audit.events WHERE action = 'case.party_added' AND case_id = ?", [$case]);
    expect($event->actor_kind)->toBe('citizen')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->actor_role)->toBeNull()
        ->and($event->subject)->toBe('cases.case_parties:'.$party->id)
        ->and(json_decode($event->data, true))->toBe(['at_filing' => true])
        ->and($event->source_ip)->toBeNull()
        ->and($event->data)->not->toContain('Synthetic');
});

it('records "I don\'t know the name" with the hint, which excludes nobody', function () {
    $case = fptFile(new FilingParty($this->office, null, "  the cashier on the morning shift\n"));

    $party = DB::selectOne('SELECT * FROM cases.case_parties WHERE case_id = ?', [$case]);
    expect($party->official_id)->toBeNull()
        ->and($party->is_unknown_official)->toBeTrue()
        ->and($party->official_hint)->toBe('the cashier on the morning shift')
        ->and(fptExcluded($case))->toBe([])
        ->and(fptSees($this->clerk, $case))->toBeTrue();

    $listed = $this->asRole('gms_staff', $this->triage->id, fn () => app(ListReportedParties::class)->handle($this->triage, $case));
    expect($listed)->toHaveCount(1)
        ->and($listed[0]['added_by_citizen'])->toBeTrue()
        ->and($listed[0]['added_by'])->toBeNull()
        ->and($listed[0]['added_by_name'])->toBeNull()
        ->and($listed[0]['hint'])->toBe('the cashier on the morning shift');
});

it('names nobody when the filer skips the step, and takes an empty hint as none', function () {
    $none = fptFile(null);
    $blank = fptFile(new FilingParty($this->office, null, '   '));

    expect(DB::scalar('SELECT count(*) FROM cases.case_parties WHERE case_id = ?', [$none]))->toBe(0)
        ->and(DB::scalar('SELECT official_hint FROM cases.case_parties WHERE case_id = ?', [$blank]))->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'case.party_added' AND case_id = ?", [$none]))->toBe(0);
});

it('gives the same answer for an official who is unlisted, inactive, elsewhere or unknown, and files nothing', function () {
    $before = DB::scalar('SELECT count(*) FROM cases.cases');
    $inactive = fptOfficial($this->clerkPost, 'Synthetic Gone', shown: true, active: false);
    $closedUnit = fptOffice('OFF-FPT-C');
    $inClosedUnit = fptOfficial(fptPosition($closedUnit, 'P-CLOSED'), 'Synthetic Closed Unit');
    DB::update('UPDATE directory.units SET active = false WHERE office_id = ?', [$closedUnit]);

    $answers = [
        'unlisted' => fptRefusal(['office_id' => $this->office, 'official_id' => $this->managerOfficial]),
        'inactive' => fptRefusal(['office_id' => $this->office, 'official_id' => $inactive]),
        'elsewhere' => fptRefusal(['office_id' => $this->office, 'official_id' => $this->elsewhere]),
        'unknown' => fptRefusal(['office_id' => $this->office, 'official_id' => '00000000-0000-7000-8000-0000000fa110']),
        'not an id' => fptRefusal(['office_id' => $this->office, 'official_id' => 'the cashier']),
        'not text' => fptRefusal(['office_id' => $this->office, 'official_id' => 42]),
        'closed unit' => fptRefusal(['office_id' => $closedUnit, 'official_id' => $inClosedUnit]),
    ];

    expect(array_unique(array_values($answers)))->toBe(['22023 no such official'])
        ->and(fptRefusal(['office_id' => $this->otherOffice, 'official_id' => $this->elsewhere]))->toBe('')
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe($before);
});

it('refuses an office that is unknown or closed, and a party that is not what A09 asks', function (Closure $party, string $answer) {
    expect(fptRefusal($party->call($this)))->toBe($answer);
})->with([
    'no office' => [fn () => ['official_id' => null], '22023 no such office'],
    'unknown office' => [fn () => ['office_id' => '00000000-0000-7000-8000-0000000fa111'], '22023 no such office'],
    'closed office' => [fn () => ['office_id' => fptOffice('OFF-FPT-X', false)], '22023 no such office'],
    'office not text' => [fn () => ['office_id' => ['x']], '22023 no such office'],
    'not an object' => [fn () => [$this->office], '22023 the party is an office, and an official or a hint'],
    'another key' => [fn () => ['office_id' => $this->office, 'phone' => '+251911000000'], '22023 the party is an office, and an official or a hint'],
    'hint and official' => [fn () => ['office_id' => $this->office, 'official_id' => $this->clerkOfficial, 'hint' => 'the cashier'], '22023 a hint is only for an official the filer cannot name'],
    'hint too long' => [fn () => ['office_id' => $this->office, 'hint' => str_repeat('a', 301)], '22023 the hint has at most 300 characters'],
    'hint not text' => [fn () => ['office_id' => $this->office, 'hint' => 7], '22023 the hint is text'],
]);

it('checks the hint before the database does', function () {
    expect(fn () => new FilingParty($this->office, $this->clerkOfficial, 'the cashier'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new FilingParty($this->office, null, str_repeat('ሀ', 301)))->toThrow(InvalidArgumentException::class)
        ->and((new FilingParty($this->office, null, str_repeat('ሀ', 300)))->toPayload())->toBe(['office_id' => $this->office, 'hint' => str_repeat('ሀ', 300)]);
});

it('records the party at the desk, audited as the clerk, and for a signed-in filer', function () {
    $clerk = fptStaff('Desk Clerk Fpt', 'intake_clerk', $this->office);
    $desk = app(RegisterAssistedCase::class)->handle(
        $clerk, fptSubmission(new FilingParty($this->office, $this->clerkOfficial), 'assisted', true), '492107', $this->office, true, null, '192.0.2.140',
    );
    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, host(source_ip) AS ip FROM audit.events WHERE action = 'case.party_added' AND case_id = ?", [$desk->caseId]);
    expect(DB::scalar('SELECT added_by_citizen FROM cases.case_parties WHERE case_id = ?', [$desk->caseId]))->toBeTrue()
        ->and([$event->actor_kind, $event->actor_ref, $event->actor_role, $event->ip])->toBe(['staff', $clerk->id, 'intake_clerk', '192.0.2.140'])
        ->and(fptExcluded($desk->caseId))->toBe(['Clerk Fpt:reported_official', 'Manager Fpt:line_manager']);

    $account = DB::scalar("INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, preferred_locale) VALUES ('phone', 'fpt-lookup', 'fpt-enc', 'en') RETURNING id");
    $token = bin2hex(random_bytes(32));
    DB::insert("INSERT INTO identity.citizen_sign_ins (account_id, token_hash, created_at, last_used_at, expires_at) VALUES (?, ?, now(), now(), now() + interval '7 days')", [$account, hash('sha256', $token)]);
    DB::statement('SAVEPOINT fpt_identified');
    DB::statement('SET LOCAL ROLE gms_citizen');
    $identified = app(RegisterCase::class)->handleIdentified(fptSubmission(new FilingParty($this->office, null, 'the guard at the gate')), '492107', $token);
    DB::statement('RESET ROLE');
    DB::statement('RELEASE SAVEPOINT fpt_identified');
    expect(DB::scalar('SELECT official_hint FROM cases.case_parties WHERE case_id = ? AND added_by_citizen', [$identified->caseId]))->toBe('the guard at the gate');
});

it('lets a supervisor remove the filer\'s party with a reason and a step-up, and shows the case again', function () {
    $case = fptFile(new FilingParty($this->office, $this->clerkOfficial));
    $party = (string) DB::scalar('SELECT id FROM cases.case_parties WHERE case_id = ?', [$case]);
    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('case.party_remove', ?::uuid)", [$case]));

    app(RemoveReportedParty::class)->handle($this->supervisor, $party, 'Named in error: the cashier was on leave.', '192.0.2.141');

    expect(fptExcluded($case))->toBe([])
        ->and(fptSees($this->clerk, $case))->toBeTrue();
});

it('clears the hint at the tombstone and lets nothing else change it', function () {
    $case = fptFile(new FilingParty($this->office, null, 'the cashier on the morning shift'));
    $party = (string) DB::scalar('SELECT id FROM cases.case_parties WHERE case_id = ?', [$case]);

    expect(fptState("UPDATE cases.case_parties SET official_hint = 'changed' WHERE id = ?", [$party]))->toBe('55000')
        ->and(fptState('UPDATE cases.case_parties SET added_by_citizen = false, added_by = ? WHERE id = ?', [$this->triage->id, $party]))->toBe('55000')
        ->and(fptState('UPDATE cases.case_parties SET official_hint = NULL, texts_cleared_at = now() WHERE id = ?', [$party]))->toBe('55000');

    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', state_changed_at = now(), closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);

    $after = DB::selectOne('SELECT official_hint, texts_cleared_at, added_by_citizen FROM cases.case_parties WHERE id = ?', [$party]);
    expect($after->official_hint)->toBeNull()
        ->and($after->texts_cleared_at)->not->toBeNull()
        ->and($after->added_by_citizen)->toBeTrue();
});

it('keeps a party either the filer\'s or a member of staff\'s, never both, and a hint only on the filer\'s unknown official', function () {
    $case = $this->case('HR-2026-FPT01', $this->office);
    $insert = 'INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_by_citizen, added_role, official_hint) VALUES (?, ?, ?, ?, ?, ?, ?)';

    expect(fptState($insert, [$case, $this->office, null, $this->triage->id, 'true', 'citizen', null]))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, null, 'false', 'triage_officer', null]))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, null, 'true', 'triage_officer', null]))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, $this->triage->id, 'false', 'citizen', null]))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, $this->triage->id, 'false', 'triage_officer', 'a staff hint']))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, $this->clerkOfficial, null, 'true', 'citizen', 'with a name']))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, null, 'true', 'citizen', '']))->toBe('23514')
        ->and(fptState($insert, [$case, $this->office, null, null, 'true', 'citizen', 'the guard']))->toBe('');
});

it('lets nobody but the filing functions name a party at filing or ask who is listed', function (string $role) {
    expect(fptState("SELECT intake.name_filing_party(gen_random_uuid(), '{}'::jsonb, 'citizen', NULL, NULL, NULL)", [], $role))->toBe('42501')
        ->and(fptState('SELECT intake.listed_official(gen_random_uuid(), gen_random_uuid())', [], $role))->toBe('42501');
})->with(['gms_citizen', 'gms_staff', 'gms_worker']);

it('lets only an administrator list an official, with a step-up, and take them off without one, audited', function () {
    $directory = app(OrgDirectory::class);
    $official = $this->managerOfficial;

    expect(fn () => $directory->showToCitizens($this->owner, $official, true))->toThrow(DirectoryChangeRefused::class)
        ->and(fn () => $directory->showToCitizens($this->admin, $official, true))->toThrow(StepUpRequired::class)
        ->and(DB::scalar('SELECT shown_to_citizens FROM directory.officials WHERE id = ?', [$official]))->toBeFalse();

    StaffContext::run($this->admin->id, fn () => DB::select("SELECT access.record_step_up('directory.official_shown', NULL)"));
    expect($directory->showToCitizens($this->admin, $official, true, '192.0.2.142'))->toBeTrue()
        ->and($directory->showToCitizens($this->admin, $official, true))->toBeFalse()
        ->and($directory->showToCitizens($this->admin, $official, false, '192.0.2.143'))->toBeTrue()
        ->and(DB::scalar('SELECT shown_to_citizens FROM directory.officials WHERE id = ?', [$official]))->toBeFalse();

    $events = DB::select("SELECT actor_ref, data, host(source_ip) AS ip FROM audit.events WHERE action = 'directory.official_shown' AND subject = ? ORDER BY id", ['directory.officials:'.$official]);
    expect(array_map(fn (object $e): array => [$e->actor_ref, json_decode($e->data, true), $e->ip], $events))->toBe([
        [$this->admin->id, ['shown' => true], '192.0.2.142'],
        [$this->admin->id, ['shown' => false], '192.0.2.143'],
    ]);

    $gone = fptOfficial($this->clerkPost, 'Synthetic Left', shown: false, active: false);
    StaffContext::run($this->admin->id, fn () => DB::select("SELECT access.record_step_up('directory.official_shown', NULL)"));
    expect(fn () => $directory->showToCitizens($this->admin, $gone, true))->toThrow(InvalidArgumentException::class);
});

it('lets no one write the listing flag but through the function', function () {
    $sql = 'UPDATE directory.officials SET shown_to_citizens = true WHERE id = ?';
    $owner = fn () => $this->asRole('gms_staff', $this->owner->id, fn () => DB::update($sql, [$this->managerOfficial]));

    expect($owner)->toThrow(QueryException::class, 'permission denied')
        ->and(fptState("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic New', true)", [$this->clerkPost], 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT column_default FROM information_schema.columns WHERE table_schema = 'directory' AND table_name = 'officials' AND column_name = 'shown_to_citizens'"))->toBe('false');
});
