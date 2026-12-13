<?php

use App\Actions\Ai\AiGovernance;
use App\Actions\Ai\DecideSuggestion;
use App\Actions\Ai\IgnoreUnansweredSuggestions;
use App\Actions\Ai\ListCaseSuggestions;
use App\Actions\Ai\RecordSuggestion;
use App\Domain\Ai\SuggestionNotFound;
use App\Domain\Ai\SuggestionRefused;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| AI suggestions and their governance (D15; issue #301; ADR-0012; Q111).
| Synthetic cases, models and outputs only; no model runs.
*/

const AIS_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function aisStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = match ($scope) {
        'office' => test()->office,
        'other' => test()->otherOffice,
        default => null,
    };
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, now() - interval \'1 day\')',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::select('SELECT access.refresh_staff_scopes(?)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of the office in $language ('und' for none of its own), or with no description when null. */
function aisCase(string $reference, ?string $language = 'am', ?string $office = null): string
{
    $case = test()->case($reference, $office ?? test()->office);
    if ($language !== null) {
        DB::update('UPDATE cases.cases SET description = ?, description_language = ? WHERE id = ?', ['Synthetic grievance text.', $language, $case]);
    }

    return $case;
}

function aisSwitch(string $capability, string $locale, bool $on = true): void
{
    DB::update(
        'UPDATE ai.capability_switches SET enabled = ?, changed_by = ?, changed_at = now() WHERE capability = ? AND locale = ?',
        [$on, test()->granter, $capability, $locale],
    );
}

/**
 * Runs $callback as $role, keeping what it writes.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function aisAs(string $role, Closure $callback): mixed
{
    DB::statement('SET ROLE '.$role);
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @param array<string, mixed> $output */
function aisRecord(string $case, string $capability = 'category', array $output = ['top' => ['synthetic-category']], string $hash = AIS_HASH): string
{
    return aisAs('gms_worker', fn (): string => app(RecordSuggestion::class)->handle($case, $capability, 'synthetic-e5', 'v1', $hash, $output));
}

function aisDecide(StaffUser $user, string $suggestion, bool $accept = true): void
{
    aisAs('gms_staff', fn () => app(DecideSuggestion::class)->handle($user, $suggestion, $accept, '192.0.2.150'));
}

/** @return list<array<string, mixed>> */
function aisList(StaffUser $user, string $case): array
{
    return aisAs('gms_staff', fn (): array => app(ListCaseSuggestions::class)->handle($user, $case));
}

/** @return array<string, array<string, mixed>> keyed "capability/locale" */
function aisRates(StaffUser $user, string $from = '-1 day', string $to = '+1 day'): array
{
    $rows = aisAs('gms_staff', fn (): array => app(AiGovernance::class)->rates($user, new DateTimeImmutable($from), new DateTimeImmutable($to)));
    $keyed = [];
    foreach ($rows as $row) {
        $keyed[$row['capability'].'/'.$row['locale']] = $row;
    }

    return $keyed;
}

/** What $callback throws, or null. */
function aisThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The SQLSTATE of a statement in its own savepoint; '' when it passes. */
function aisState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

function aisClose(string $case): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now(), state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** Reduced to a tombstone. The retention job only does this to a closed case, but the checks do not lean on that. */
function aisTombstone(string $case): void
{
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);
}

/** A suggestion inserted directly, $ago old, as the worker would have recorded it then. */
function aisOld(string $case, string $ago, string $capability = 'category'): string
{
    return (string) DB::scalar(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output, created_at)
         VALUES (?, ?, 'am', 'synthetic-e5', 'v1', ?, '{}', now() - ?::interval) RETURNING id",
        [$case, $capability, AIS_HASH, $ago],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ais');
    $this->approver = $this->staff('Approver Ais');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AIS-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AIS-B', 'Synthetic office B') RETURNING id");
    $this->officer = aisStaff('Officer Ais', 'case_officer');
    $this->away = aisStaff('Away Ais', 'case_officer', 'other');
    $this->admin = aisStaff('Admin Ais', 'administrator', 'region');
    $this->dpo = aisStaff('Dpo Ais', 'dpo', 'region');
    $this->viewer = aisStaff('Viewer Ais', 'president_office_viewer', 'region');
    $this->case = aisCase('HR-2026-AIS01');
    aisSwitch('category', 'am');
    aisSwitch('duplicate', 'am');
});

it('records a suggestion in the case\'s own language while its capability is on', function () {
    $id = aisRecord($this->case, 'category', ['top' => ['synthetic-a', 'synthetic-b'], 'score' => 0.8]);

    $row = DB::selectOne('SELECT case_id, capability, locale, model, model_version, input_hash, output::text AS output, decision, decided_by, decided_at FROM ai.suggestions WHERE id = ?', [$id]);
    $event = DB::selectOne("SELECT actor_kind, actor_ref, case_id, subject, data FROM audit.events WHERE action = 'suggestion.created'");

    expect($row)->toEqual((object) [
        'case_id' => $this->case, 'capability' => 'category', 'locale' => 'am', 'model' => 'synthetic-e5', 'model_version' => 'v1',
        'input_hash' => AIS_HASH, 'output' => '{"top": ["synthetic-a", "synthetic-b"], "score": 0.8}', 'decision' => null, 'decided_by' => null, 'decided_at' => null,
    ])
        ->and($event->actor_kind)->toBe('system')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->case_id)->toBe($this->case)
        ->and($event->subject)->toBe('ai.suggestions:'.$id)
        ->and(json_decode($event->data, true))->toBe([
            'model' => 'synthetic-e5', 'locale' => 'am', 'capability' => 'category', 'input_hash' => AIS_HASH, 'model_version' => 'v1',
        ]);
});

it('takes the language from the case and never guesses it', function () {
    $om = aisCase('HR-2026-AIS02', 'om');
    $har = aisCase('HR-2026-AIS03', 'har');
    $und = aisCase('HR-2026-AIS04', 'und');
    $none = aisCase('HR-2026-AIS05', null);
    aisSwitch('category', 'har');

    $onOm = aisThrown(fn () => aisRecord($om));
    aisSwitch('category', 'om');
    $har = aisRecord($har);

    expect($onOm)->toBeInstanceOf(SuggestionRefused::class)
        ->and($onOm?->getMessage())->toBe('ERROR:  the category capability is switched off for om')
        ->and(DB::scalar('SELECT locale FROM ai.suggestions WHERE id = ?', [aisRecord($om)]))->toBe('om')
        ->and(DB::scalar('SELECT locale FROM ai.suggestions WHERE id = ?', [$har]))->toBe('har')
        ->and(aisThrown(fn () => aisRecord($und))?->getMessage())->toBe('ERROR:  the case has no language of its own; nothing is guessed')
        ->and(aisThrown(fn () => aisRecord($none))?->getMessage())->toContain('no language of its own');
});

it('never translates or transcribes Harari by machine', function () {
    $har = aisCase('HR-2026-AIS06', 'har');

    expect(aisThrown(fn () => aisRecord($har, 'translation'))?->getMessage())->toContain('Harari goes to human translators only')
        ->and(aisThrown(fn () => aisRecord($har, 'transcription')))->toBeInstanceOf(SuggestionRefused::class)
        ->and(aisState("INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output) VALUES (?, 'translation', 'har', 'm', 'v', ?, '{}')", [$har, AIS_HASH]))->toBe('23514')
        ->and(DB::scalar('SELECT count(*) FROM ai.suggestions'))->toBe(0);
});

it('refuses a suggestion it cannot record', function (Closure $call, string $class, ?string $message = null) {
    $thrown = aisThrown(fn () => $call->call($this));
    if ($message !== null) {
        expect($thrown?->getMessage())->toBe($message);
    }

    expect($thrown)->toBeInstanceOf($class)
        ->and(DB::scalar('SELECT count(*) FROM ai.suggestions'))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'suggestion.created'"))->toBe(0);
})->with([
    'switched off' => [fn () => aisRecord($this->case, 'office'), SuggestionRefused::class],
    'an unknown capability' => [fn () => aisRecord($this->case, 'summary'), SuggestionRefused::class],
    'a closed case' => [function () {
        aisClose($this->case);

        return aisRecord($this->case);
    }, SuggestionRefused::class, 'ERROR:  the case is closed'],
    'a tombstoned case' => [function () {
        aisTombstone($this->case);

        return aisRecord($this->case);
    }, SuggestionRefused::class, 'ERROR:  the case is closed'],
    'no such case' => [fn () => aisRecord('019b0000-0000-7000-8000-000000000000'), SuggestionNotFound::class],
    'not a case id' => [fn () => aisRecord('HR-2026-AIS01'), InvalidArgumentException::class],
    'a short hash' => [fn () => aisRecord($this->case, 'category', [], 'abc'), InvalidArgumentException::class],
    'an upper-case hash' => [fn () => aisRecord($this->case, 'category', [], strtoupper(AIS_HASH)), InvalidArgumentException::class],
    // TM-7.3: a duplicate hint holds at most a numeric score, never the other case.
    'a duplicate hint naming a case' => [fn () => aisRecord($this->case, 'duplicate', ['of' => 'HR-2026-AIS99']), InvalidArgumentException::class],
    'a duplicate hint with a case id and a score' => [fn () => aisRecord($this->case, 'duplicate', ['score' => 0.9, 'case_id' => $this->case]), InvalidArgumentException::class],
    'a duplicate hint hiding a reference in its score' => [fn () => aisRecord($this->case, 'duplicate', ['score' => 'HR-2026-AIS99']), InvalidArgumentException::class],
]);

it('shows a case\'s suggestions, newest first, only to staff who see the case', function () {
    $first = aisRecord($this->case, 'category', ['top' => ['synthetic-a']]);
    $second = aisRecord($this->case, 'duplicate', ['score' => 0.91]);
    aisDecide($this->officer, $first, false);

    $list = aisList($this->officer, $this->case);

    expect(array_column($list, 'id'))->toBe([$second, $first])
        ->and($list[0]['output'])->toBe(['score' => 0.91])
        ->and($list[0])->toMatchArray(['capability' => 'duplicate', 'locale' => 'am', 'model' => 'synthetic-e5', 'model_version' => 'v1', 'decision' => null, 'decided_by_name' => null, 'decided_at' => null])
        ->and($list[1])->toMatchArray(['decision' => 'rejected', 'decided_by_name' => 'Officer Ais'])
        ->and($list[1]['decided_at'])->toBeString()
        ->and(aisList($this->away, $this->case))->toBe([])
        ->and(aisList($this->officer, 'not-a-uuid'))->toBe([]);
});

it('lets staff with a case role accept or reject a suggestion once', function () {
    $accepted = aisRecord($this->case);
    $rejected = aisRecord($this->case, 'duplicate', ['score' => 0.9]);

    aisDecide($this->officer, $accepted);
    aisDecide($this->officer, $rejected, false);
    $again = aisThrown(fn () => aisDecide($this->officer, $accepted, false));

    $rows = DB::select('SELECT decision, decided_by, decided_at IS NOT NULL AS dated FROM ai.suggestions ORDER BY capability');
    $events = DB::select("SELECT actor_ref, actor_role, case_id, source_ip::text AS ip, data->>'decision' AS decision, data->>'capability' AS capability FROM audit.events WHERE action = 'suggestion.decided' ORDER BY id");

    expect($rows)->toEqual([
        (object) ['decision' => 'accepted', 'decided_by' => $this->officer->id, 'dated' => true],
        (object) ['decision' => 'rejected', 'decided_by' => $this->officer->id, 'dated' => true],
    ])
        ->and($again)->toBeInstanceOf(SuggestionRefused::class)
        ->and($again?->getMessage())->toBe('This suggestion was already decided.')
        ->and($events)->toHaveCount(2)
        ->and($events[0])->toEqual((object) ['actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case, 'ip' => '192.0.2.150/32', 'decision' => 'accepted', 'capability' => 'category']);
});

it('refuses a decision by anyone who may not make it', function () {
    $id = aisRecord($this->case);

    expect(aisThrown(fn () => aisDecide($this->away, $id)))->toBeInstanceOf(SuggestionNotFound::class)
        ->and(aisThrown(fn () => aisDecide($this->admin, $id)))->toBeInstanceOf(TransitionRefused::class)
        ->and(aisThrown(fn () => aisDecide($this->viewer, $id)))->toBeInstanceOf(TransitionRefused::class)
        ->and(aisThrown(fn () => aisDecide($this->officer, '019b0000-0000-7000-8000-000000000000')))->toBeInstanceOf(SuggestionNotFound::class)
        ->and(aisThrown(fn () => aisDecide($this->officer, 'not-a-uuid')))->toBeInstanceOf(SuggestionNotFound::class)
        ->and(DB::scalar('SELECT decision FROM ai.suggestions WHERE id = ?', [$id]))->toBeNull();
});

it('takes only accepted or rejected as a decision', function () {
    $id = aisRecord($this->case);

    $state = function (?string $decision) use ($id): string {
        DB::beginTransaction();
        try {
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->officer->id]);
            DB::select('SELECT ai.decide_suggestion(?::uuid, ?, NULL)', [$id, $decision]);
            DB::rollBack();

            return '';
        } catch (QueryException $e) {
            DB::rollBack();

            return (string) $e->getCode();
        }
    };

    expect($state('ignored'))->toBe('22023')
        ->and($state(null))->toBe('22023')
        ->and($state('accepted'))->toBe('');
});

it('keeps a suggestion as recorded and decided once', function () {
    $id = aisRecord($this->case);
    aisDecide($this->officer, $id);

    expect(aisState("UPDATE ai.suggestions SET output = '{\"top\": []}' WHERE id = ?", [$id]))->toBe('55000')
        ->and(aisState("UPDATE ai.suggestions SET decision = 'rejected' WHERE id = ?", [$id]))->toBe('55000')
        ->and(aisState('DELETE FROM ai.suggestions WHERE id = ?', [$id]))->toBe('55000')
        ->and(aisState("UPDATE ai.suggestions SET decision = 'ignored', decided_at = now() WHERE id = ?", [aisRecord($this->case, 'duplicate', ['score' => 0.9])]))->toBe('')
        ->and(aisState("UPDATE ai.suggestions SET input_hash = repeat('b', 64) WHERE id = ?", [aisRecord($this->case)]))->toBe('55000')
        ->and(aisState("UPDATE ai.suggestions SET decision = 'accepted', decided_at = now() WHERE id = ?", [aisRecord($this->case)]))->toBe('23514')
        ->and(aisState("UPDATE ai.suggestions SET decision = 'ignored', decided_at = now(), decided_by = ? WHERE id = ?", [$this->officer->id, aisRecord($this->case)]))->toBe('23514')
        ->and(aisState("UPDATE ai.suggestions SET decision = 'ignored' WHERE id = ?", [aisRecord($this->case)]))->toBe('23514')
        ->and(aisState('UPDATE ai.suggestions SET decided_at = now() WHERE id = ?', [aisRecord($this->case)]))->toBe('23514');
});

it('counts undecided suggestions on closed or old cases as ignored', function () {
    $recent = aisOld($this->case, '13 days 22 hours');
    $old = aisOld($this->case, '14 days 2 hours');
    $decided = aisOld($this->case, '20 days');
    aisDecide($this->officer, $decided);
    $closedCase = aisCase('HR-2026-AIS07');
    $onClosed = aisOld($closedCase, '1 hour');
    aisClose($closedCase);
    $tombCase = aisCase('HR-2026-AIS08');
    $onTomb = aisOld($tombCase, '1 hour');
    aisTombstone($tombCase);

    $n = aisAs('gms_worker', fn (): int => app(IgnoreUnansweredSuggestions::class)->handle());
    $state = fn (string $id) => DB::selectOne('SELECT decision, decided_by, decided_at IS NOT NULL AS dated FROM ai.suggestions WHERE id = ?', [$id]);

    expect($n)->toBe(3)
        ->and($state($old))->toEqual((object) ['decision' => 'ignored', 'decided_by' => null, 'dated' => true])
        ->and($state($onClosed)->decision)->toBe('ignored')
        ->and($state($onTomb)->decision)->toBe('ignored')
        ->and($state($recent))->toEqual((object) ['decision' => null, 'decided_by' => null, 'dated' => false])
        ->and($state($decided)->decision)->toBe('accepted')
        ->and(aisAs('gms_worker', fn (): int => app(IgnoreUnansweredSuggestions::class)->handle()))->toBe(0)
        ->and(aisAs('gms_worker', fn (): int => app(IgnoreUnansweredSuggestions::class)->handle(13)))->toBe(1)
        ->and(aisState("SELECT ai.ignore_unanswered_suggestions(interval '23 hours')"))->toBe('22023')
        ->and(aisState('SELECT ai.ignore_unanswered_suggestions(NULL)'))->toBe('22023')
        ->and(aisState("SELECT ai.ignore_unanswered_suggestions(interval '1 day')"))->toBe('');
});

it('runs the daily count from the scheduler command', function () {
    aisOld($this->case, '20 days');

    $this->artisan('gms:ai-ignore-unanswered')->expectsOutput('Marked 1 suggestion(s) as ignored.')->assertSuccessful();
});

it('gives an administrator or the DPO the counts per capability and language', function () {
    $a = aisRecord($this->case);
    $b = aisRecord($this->case);
    $c = aisRecord($this->case);
    aisRecord($this->case);
    aisRecord($this->case, 'duplicate', ['score' => 0.9]);
    aisDecide($this->officer, $a);
    aisDecide($this->officer, $b);
    aisDecide($this->officer, $c, false);
    $ignored = aisOld($this->case, '20 days');
    aisAs('gms_worker', fn (): int => app(IgnoreUnansweredSuggestions::class)->handle());
    aisOld($this->case, '3 days', 'duplicate');

    $rates = aisRates($this->admin);
    $wide = aisRates($this->dpo, '-30 days', '+1 day');

    expect($rates)->toHaveCount(30)
        ->and(array_key_first($rates))->toBe('category/har')
        ->and(array_key_last($rates))->toBe('transcription/en')
        ->and($rates)->not->toHaveKey('translation/har')
        ->and($rates)->not->toHaveKey('transcription/har')
        ->and($rates)->toHaveKey('translation/am')
        ->and($rates['category/am'])->toBe([
            'capability' => 'category', 'locale' => 'am', 'suggestions' => 4, 'accepted' => 2, 'rejected' => 1, 'ignored' => 0, 'open' => 1, 'acceptance_rate' => 0.6667,
        ])
        ->and(array_slice(array_keys($rates), 0, 5))->toBe(['category/har', 'category/om', 'category/am', 'category/en', 'office/har'])
        ->and($rates['duplicate/am'])->toMatchArray(['suggestions' => 1, 'open' => 1])
        ->and($rates['duplicate/am']['acceptance_rate'])->toBeNull()
        ->and($rates['category/om']['suggestions'])->toBe(0)
        ->and($rates['category/om']['acceptance_rate'])->toBeNull()
        ->and(aisRates($this->admin, '-30 days', '-2 days')['duplicate/am'])->toMatchArray(['suggestions' => 1, 'open' => 1])
        ->and(aisRates($this->admin, '-30 days', '-2 days')['category/am']['suggestions'])->toBe(1)
        ->and($wide['category/am'])->toMatchArray(['suggestions' => 5, 'ignored' => 1])
        ->and($wide['duplicate/am'])->toMatchArray(['suggestions' => 2, 'open' => 2])
        ->and(DB::scalar('SELECT decision FROM ai.suggestions WHERE id = ?', [$ignored]))->toBe('ignored');
});

it('gives the rates only to an administrator or the DPO, for a period of at most a year', function () {
    expect(aisThrown(fn () => aisRates($this->officer)))->toBeInstanceOf(TransitionRefused::class)
        ->and(aisThrown(fn () => aisRates($this->viewer)))->toBeInstanceOf(TransitionRefused::class)
        ->and(aisThrown(fn () => aisRates($this->admin, '+1 day', '-1 day')))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(aisThrown(fn () => aisRates($this->admin, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(aisThrown(fn () => aisRates($this->admin, '2025-01-01T00:00:00Z', '2026-01-02T00:00:01Z')))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(aisRates($this->admin, '2025-01-01T00:00:00Z', '2026-01-02T00:00:00Z'))->toHaveCount(30);
});

it('keeps the functions to the right roles', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);

    expect($can('gms_worker', 'ai.record_suggestion(uuid, text, text, text, text, jsonb)'))->toBeTrue()
        ->and($can('gms_staff', 'ai.record_suggestion(uuid, text, text, text, text, jsonb)'))->toBeFalse()
        ->and($can('gms_citizen', 'ai.record_suggestion(uuid, text, text, text, text, jsonb)'))->toBeFalse()
        ->and($can('gms_staff', 'ai.decide_suggestion(uuid, text, inet)'))->toBeTrue()
        ->and($can('gms_worker', 'ai.decide_suggestion(uuid, text, inet)'))->toBeFalse()
        ->and($can('gms_worker', 'ai.ignore_unanswered_suggestions(interval)'))->toBeTrue()
        ->and($can('gms_staff', 'ai.ignore_unanswered_suggestions(interval)'))->toBeFalse()
        ->and($can('gms_staff', 'ai.acceptance_rates(timestamptz, timestamptz)'))->toBeTrue()
        ->and($can('gms_citizen', 'ai.acceptance_rates(timestamptz, timestamptz)'))->toBeFalse()
        ->and((bool) DB::scalar("SELECT has_table_privilege('gms_staff', 'ai.suggestions', 'INSERT')"))->toBeFalse()
        ->and((bool) DB::scalar("SELECT has_table_privilege('gms_citizen', 'ai.suggestions', 'SELECT')"))->toBeFalse();
});
