<?php

use App\Actions\Cases\AskRetaliationCheckins;
use App\Actions\Cases\ShowRetaliationOrigin;
use App\Actions\Citizen\RetaliationCheckins;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Retaliation check-ins after closure (screen A24; issue #327; LEG-45;
| Q124): chosen and answered on /api/v1 as the citizen database role with
| the proof as a bearer token; asked by the worker; a "yes" opens a
| follow-up case that only the independent queue sees. Synthetic data only.
*/

const RCK_REPORT = 'Synthetic: after the case closed, the office refused me a permit without reason.';

/** Runs $callback as $role, keeping what it writes in the test's transaction. */
function rckAs(string $role, Closure $callback): mixed
{
    DB::statement("SET ROLE {$role}");
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Files a synthetic case on the citizen site; returns [case id, proof]. */
function rckFile(): array
{
    $filed = rckAs('gms_citizen', fn (): TestResponse => test()->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated());

    return [(string) $filed->json('case_id'), (string) $filed->json('proof')];
}

/** A request to the case's check-ins (or to $path under the case), as gms_citizen. */
function rckApi(string $method, string $path = 'retaliation-checkins', array $data = [], ?string $proof = null, ?string $case = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];
    $case ??= test()->case;

    return rckAs('gms_citizen', fn (): TestResponse => test()->json($method, "/api/v1/cases/{$case}/{$path}", $data, $headers));
}

/** Closes $case $days days ago, as the state machine would. */
function rckClose(string $case, int $days, string $reason = 'resolved', ?string $primary = null): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = ?, primary_case_id = ?,
                closed_at = now() - make_interval(days => ?), state_changed_at = now() - make_interval(days => ?) WHERE id = ?",
        [$reason, $primary, $days, $days, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The Addis Ababa date $days from today (negative: before). */
function rckDay(int $days): string
{
    return (string) DB::scalar('SELECT (sla.local_day(now()) + ?::integer)::text', [$days]);
}

/** A check-in for the case, written as the owner, due $days ago. */
function rckDue(int $afterDays, int $daysAgo = 0): void
{
    DB::insert(
        'INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at) VALUES (?, ?, sla.local_day(now()) - ?::integer, now())',
        [test()->case, $afterDays, $daysAgo],
    );
}

/** A member of staff with $role; a regional scope unless $scopeKind is the independent queue. */
function rckStaff(string $name, string $role, string $scopeKind = 'region'): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, ?, ?, ?)',
        [$id, $role, $scopeKind, test()->granter, test()->approver],
    );
    if ($scopeKind === 'region') {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);
    }

    return StaffUser::query()->findOrFail($id);
}

function rckCode(Closure $callback): string
{
    try {
        DB::transaction(fn () => $callback());
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return '';
}

beforeEach(function () {
    [$this->case, $this->proof] = rckFile();
    $this->granter = $this->staff('Granter Rck');
    $this->approver = $this->staff('Approver Rck');
});

it('lets the filer choose check-ins within 30 days of closure, once, due 30, 90 and 180 days after it closed', function () {
    rckApi('GET')->assertOk()->assertExactJson(['checkins' => []])->assertHeader('Cache-Control', 'no-store, private');
    rckApi('POST')->assertStatus(409)->assertJsonPath('message', __('api.case.not_now'));

    rckClose($this->case, 3);
    rckApi('POST')->assertCreated()->assertExactJson(['due_on' => [rckDay(27), rckDay(87), rckDay(177)]]);
    rckApi('POST')->assertStatus(409);
    expect(rckAs('gms_citizen', fn () => rckCode(fn () => DB::select(
        'SELECT citizen.choose_retaliation_checkins(?::uuid, ?)', [$this->case, $this->proof],
    ))))->toBe('55000');

    expect(rckApi('GET')->assertOk()->json('checkins'))->toBe([
        ['after_days' => 30, 'due_on' => rckDay(27), 'open' => false, 'answered_at' => null, 'answer' => null, 'follow_up' => null],
        ['after_days' => 90, 'due_on' => rckDay(87), 'open' => false, 'answered_at' => null, 'answer' => null, 'follow_up' => null],
        ['after_days' => 180, 'due_on' => rckDay(177), 'open' => false, 'answered_at' => null, 'answer' => null, 'follow_up' => null],
    ]);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'retaliation_checkin.chosen'");
    $first = DB::scalar('SELECT id FROM cases.retaliation_checkins WHERE case_id = ? AND after_days = 30', [$this->case]);
    expect($event->actor_kind)->toBe('citizen')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->case_id)->toBeNull()
        ->and($event->source_ip)->toBeNull()
        ->and($event->subject)->toBe('cases.retaliation_checkins:'.$first)
        ->and(json_decode($event->data, true))->toBe(['after_days' => [30, 90, 180]]);
});

it('takes the choice up to the 30th day after closure, never after a merge', function () {
    rckClose($this->case, 31);
    rckApi('POST')->assertStatus(409);

    [$second, $secondProof] = rckFile();
    rckClose($second, 30);
    rckApi('POST', proof: $secondProof, case: $second)->assertCreated()->assertJsonPath('due_on.0', rckDay(0));

    [$merged, $mergedProof] = rckFile();
    rckClose($merged, 1, 'merged', $second);
    rckApi('POST', proof: $mergedProof, case: $merged)->assertStatus(409);

    expect(DB::scalar('SELECT count(*) FROM cases.retaliation_checkins'))->toBe(3);
});

it('takes a no to a due check-in once, and nothing before it is due', function () {
    rckClose($this->case, 30);
    rckApi('POST')->assertCreated();

    // Due today: open from the start of the day.
    expect(rckApi('GET')->json('checkins.0'))->toMatchArray(['due_on' => rckDay(0), 'open' => true]);
    rckApi('POST', 'retaliation-checkins/90', ['answer' => 'no'])->assertStatus(409);
    rckApi('POST', 'retaliation-checkins/30', ['answer' => 'no'])->assertOk()->assertExactJson(['follow_up_case_id' => null]);
    rckApi('POST', 'retaliation-checkins/30', ['answer' => 'no'])->assertStatus(409);
    expect(fn () => rckAs('gms_citizen', fn () => DB::transaction(fn () => DB::select(
        'SELECT citizen.answer_retaliation_checkin(?::uuid, ?, 30, ?, NULL, NULL)', [$this->case, $this->proof, 'no'],
    ))))->toThrow(QueryException::class, 'this check-in is not open');
    rckApi('POST', 'retaliation-checkins/30', ['answer' => 'yes', 'description' => RCK_REPORT, 'description_language' => 'en'])->assertStatus(409);

    $checkins = rckApi('GET')->json('checkins');
    expect($checkins[0])->toMatchArray(['after_days' => 30, 'open' => false, 'answer' => 'no', 'follow_up' => null])
        ->and($checkins[0]['answered_at'])->not->toBeNull()
        ->and($checkins[1])->toMatchArray(['open' => false, 'answer' => null])
        ->and(DB::scalar("SELECT count(*) FROM cases.cases WHERE sensitivity = 'senior_official'"))->toBe(0);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'retaliation_checkin.answered'");
    expect($event->case_id)->toBeNull()
        ->and($event->actor_kind)->toBe('citizen')
        ->and(json_decode($event->data, true))->toEqual(['after_days' => 30, 'answer' => 'no']);
});

it('opens a protected follow-up case on a yes, with the filer\'s text and the original\'s receipts and choices', function () {
    rckClose($this->case, 100);
    rckDue(90, 10);
    rckApi('PUT', 'notices', ['channels' => ['push']])->assertOk();
    DB::update("UPDATE cases.cases SET filed_by = 'representative' WHERE id = ?", [$this->case]);
    $excluded = $this->staff('Excluded Rck');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded]);

    expect(rckApi('GET')->json('checkins.0.open'))->toBeTrue();

    $followUp = rckApi('POST', 'retaliation-checkins/90', ['answer' => 'yes', 'description' => '  '.RCK_REPORT."\n", 'description_language' => 'am'])
        ->assertOk()->json('follow_up_case_id');

    $case = DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$followUp]);
    $original = DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$this->case]);
    expect($case->state)->toBe('registered')
        ->and($case->sensitivity)->toBe('senior_official')
        ->and($case->is_urgent)->toBeTrue()
        ->and($case->channel)->toBe('web')
        ->and($case->description)->toBe(RCK_REPORT)
        ->and($case->description_language)->toBe('am')
        ->and($case->category_id)->toBe($original->category_id)
        ->and($case->identity_mode)->toBe($original->identity_mode)
        ->and($case->filed_by)->toBe('representative')
        ->and($case->locale)->toBe($original->locale)
        ->and($case->reference)->not->toBe($original->reference)
        ->and($case->notice_tag)->not->toBe($original->notice_tag)
        ->and($case->lead_office_id)->toBeNull()
        ->and(DB::scalar('SELECT channels::text FROM messaging.notice_preferences WHERE case_id = ?', [$followUp]))->toBe('{push}')
        ->and(DB::scalar('SELECT count(*) FROM cases.case_exclusions WHERE case_id = ? AND staff_id = ?', [$followUp, $excluded]))->toBe(1);

    // The same receipt opens it (its PIN gives a proof per case), and the check-in names it.
    expect(DB::select('SELECT receipt_id FROM identity.receipt_cases WHERE case_id = ?', [$followUp]))
        ->toEqual(DB::select('SELECT receipt_id FROM identity.receipt_cases WHERE case_id = ?', [$this->case]))
        ->toHaveCount(1);
    expect(rckApi('GET')->json('checkins.0'))->toMatchArray([
        'after_days' => 90, 'open' => false, 'answer' => 'yes', 'follow_up' => ['case_id' => $followUp, 'reference' => $case->reference],
    ]);

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'case.retaliation_reported'");
    expect($event->case_id)->toBe($followUp)
        ->and($event->actor_kind)->toBe('citizen')
        ->and($event->source_ip)->toBeNull()
        ->and(json_decode($event->data, true))->toEqual(['from' => $this->case, 'after_days' => 90])
        ->and($event->data)->not->toContain('permit');
    expect(DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action LIKE 'retaliation%'", [$this->case]))->toBe(0);
});

it('shows the follow-up to the independent queue only, with the case it follows', function () {
    $supervisor = rckStaff('Supervisor Rck', 'supervisor');
    $handler = rckStaff('Handler Rck', 'independent_queue_handler', 'independent_queue');
    $reference = DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$this->case]);
    rckClose($this->case, 200);
    rckDue(180, 20);
    $followUp = rckApi('POST', 'retaliation-checkins/180', ['answer' => 'yes', 'description' => RCK_REPORT, 'description_language' => 'en'])
        ->assertOk()->json('follow_up_case_id');
    $followReference = DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$followUp]);

    expect($this->visibleTo($supervisor->id))->toContain($reference)->not->toContain($followReference)
        ->and($this->visibleTo($handler->id))->toContain($followReference)->not->toContain($reference);

    $origin = fn (StaffUser $user, string $case) => rckAs('gms_staff', fn () => app(ShowRetaliationOrigin::class)->handle($user, $case));
    expect($origin($handler, $followUp))->toMatchArray([
        'case_id' => $this->case, 'reference' => $reference, 'lead_office_id' => null, 'closure_reason' => 'resolved',
        'closed_on' => rckDay(-200), 'after_days' => 180,
    ])
        ->and($origin($handler, $followUp)['reported_at'])->not->toBeNull()
        ->and($origin($supervisor, $this->case))->toBeNull()
        ->and(fn () => $origin($supervisor, $followUp))->toThrow(CaseNotFound::class)
        ->and(fn () => $origin($handler, $this->case))->toThrow(CaseNotFound::class)
        ->and(rckCode(fn () => DB::select('SELECT * FROM cases.retaliation_origin(?::uuid)', [$followUp])))->toBe('P0002');
});

it('refuses odd answers', function (array $body, string $field) {
    rckClose($this->case, 30);
    rckApi('POST')->assertCreated();

    rckApi('POST', 'retaliation-checkins/30', $body)->assertStatus(422)->assertJsonValidationErrors($field);
    expect(DB::scalar('SELECT count(*) FROM cases.retaliation_checkins WHERE answered_at IS NOT NULL'))->toBe(0);
})->with([
    'no answer' => [[], 'answer'],
    'an unknown answer' => [['answer' => 'maybe'], 'answer'],
    'a yes with no text' => [['answer' => 'yes', 'description_language' => 'en'], 'description'],
    'a yes with a short text' => [['answer' => 'yes', 'description' => 'Too short', 'description_language' => 'en'], 'description'],
    'a yes with a long text' => [['answer' => 'yes', 'description' => str_repeat('a', 20001), 'description_language' => 'en'], 'description'],
    'a yes with no language' => [['answer' => 'yes', 'description' => RCK_REPORT], 'description_language'],
    'a yes in an unknown language' => [['answer' => 'yes', 'description' => RCK_REPORT, 'description_language' => 'fr'], 'description_language'],
    'a no with a text' => [['answer' => 'no', 'description' => RCK_REPORT], 'description'],
]);

it('knows only the 30, 90 and 180 day check-ins, and answers 404 alike for a wrong proof', function () {
    rckClose($this->case, 30);
    rckApi('POST')->assertCreated();
    [$other, $otherProof] = rckFile();

    rckApi('POST', 'retaliation-checkins/60', ['answer' => 'no'])->assertNotFound();
    rckApi('GET', proof: 'wrong-proof')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    rckApi('GET', proof: $otherProof)->assertNotFound();
    rckApi('POST', proof: $otherProof)->assertNotFound();
    rckApi('POST', 'retaliation-checkins/30', ['answer' => 'no'], $otherProof)->assertNotFound();

    expect(DB::scalar('SELECT count(*) FROM cases.retaliation_checkins WHERE answered_at IS NOT NULL'))->toBe(0)
        ->and(fn () => app(RetaliationCheckins::class)->list($this->case, $otherProof))->toThrow(CaseNotFound::class);
});

it('checks the answer in the action and in the database too', function () {
    rckClose($this->case, 30);
    rckApi('POST')->assertCreated();
    $checkins = app(RetaliationCheckins::class);
    $refused = 'A check-in is answered no, or yes with what happened in 10 to 20000 characters and its language.';
    $answer = fn (int $days, string $answer, ?string $text = null, ?string $language = null) => rckAs('gms_citizen', fn () => $checkins->answer($this->case, $this->proof, $days, $answer, $text, $language));
    $direct = fn (int $days, string $answer, ?string $text = null, ?string $language = null): string => rckAs('gms_citizen', fn () => rckCode(fn () => DB::select(
        'SELECT citizen.answer_retaliation_checkin(?::uuid, ?, ?, ?, ?, ?)', [$this->case, $this->proof, $days, $answer, $text, $language],
    )));

    expect(fn () => $answer(60, 'no'))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'maybe'))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'no', RCK_REPORT))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'yes', '  Too short  ', 'en'))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'yes', str_repeat('a', 20001), 'en'))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'yes', RCK_REPORT))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => $answer(30, 'yes', RCK_REPORT, 'fr'))->toThrow(InvalidArgumentException::class, $refused);

    expect($direct(60, 'no'))->toBe('22023')
        ->and($direct(30, 'maybe'))->toBe('22023')
        ->and($direct(30, 'no', RCK_REPORT))->toBe('22023')
        ->and($direct(30, 'yes', '   Too short   ', 'en'))->toBe('22023')
        ->and($direct(30, 'yes', str_repeat('a', 20001), 'en'))->toBe('22023')
        ->and($direct(30, 'yes', RCK_REPORT))->toBe('22023')
        ->and($direct(30, 'yes', RCK_REPORT, 'fr'))->toBe('22023')
        ->and($direct(90, 'no'))->toBe('55000')
        ->and($direct(30, 'yes', str_repeat('a', 10), 'und'))->toBe('');
});

it('asks each due check-in once, with a content-free notice, on the worker', function () {
    rckClose($this->case, 200);
    rckApi('PUT', 'notices', ['channels' => ['push']])->assertOk();
    rckDue(30);
    rckDue(90, 110);
    DB::insert(
        'INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at) VALUES (?, 180, sla.local_day(now()) + 1, now())',
        [$this->case],
    );
    rckApi('POST', 'retaliation-checkins/90', ['answer' => 'no'])->assertOk();

    expect(rckAs('gms_worker', fn () => app(AskRetaliationCheckins::class)->handle()))->toBe(1)
        ->and(rckAs('gms_worker', fn () => app(AskRetaliationCheckins::class)->handle()))->toBe(0);

    expect(DB::select('SELECT after_days FROM cases.retaliation_checkins WHERE asked_at IS NOT NULL'))->toHaveCount(1)
        ->and(DB::scalar('SELECT after_days FROM cases.retaliation_checkins WHERE asked_at IS NOT NULL'))->toBe(30)
        ->and(DB::scalar("SELECT count(*) FROM messaging.notification_outbox WHERE case_id = ? AND 'retaliation_checkin' = ANY (events)", [$this->case]))->toBe(1)
        ->and(DB::scalar('SELECT template_key FROM messaging.notification_outbox WHERE case_id = ?', [$this->case]))->toBe('citizen.notice.generic');

    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'retaliation_checkin.asked'");
    expect($event->actor_kind)->toBe('system')
        ->and($event->case_id)->toBeNull()
        ->and(json_decode($event->data, true))->toEqual(['after_days' => 30]);
});

it('asks from the scheduled command, and never for a tombstoned case', function () {
    rckClose($this->case, 200);
    rckDue(30, 170);
    DB::update(
        "UPDATE cases.cases SET tombstoned_at = now(), filer_ref = NULL, description = NULL, description_language = NULL,
                incident_date = NULL, woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}' WHERE id = ?",
        [$this->case],
    );

    rckAs('gms_worker', fn () => $this->artisan('gms:retaliation-checkins')->expectsOutput('Asked 0 check-in(s).')->assertSuccessful());
    expect(DB::scalar('SELECT count(*) FROM cases.retaliation_checkins WHERE asked_at IS NOT NULL'))->toBe(0);
});

it('keeps each check-in as asked and answered, and out of the runtime roles\' reach', function () {
    rckClose($this->case, 100);
    rckDue(30, 70);
    rckDue(90, 10);
    rckApi('POST', 'retaliation-checkins/30', ['answer' => 'no'])->assertOk();
    rckAs('gms_worker', fn () => app(AskRetaliationCheckins::class)->handle());

    expect(rckCode(fn () => DB::update("UPDATE cases.retaliation_checkins SET answer = 'yes' WHERE after_days = 30")))->toBe('55000')
        ->and(rckCode(fn () => DB::update('UPDATE cases.retaliation_checkins SET answered_at = now() WHERE after_days = 30')))->toBe('55000')
        ->and(rckCode(fn () => DB::update('UPDATE cases.retaliation_checkins SET asked_at = now() + interval \'1 day\' WHERE after_days = 90')))->toBe('55000')
        ->and(rckCode(fn () => DB::update('UPDATE cases.retaliation_checkins SET due_on = due_on + 1 WHERE after_days = 90')))->toBe('55000')
        ->and(rckCode(fn () => DB::update('UPDATE cases.retaliation_checkins SET chosen_at = now() - interval \'1 day\' WHERE after_days = 90')))->toBe('55000')
        ->and(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.retaliation_checkins WHERE after_days = 90')))
        ->toThrow(QueryException::class, 'a check-in is never deleted')
        ->and(rckCode(fn () => DB::update("UPDATE cases.retaliation_checkins SET answered_at = now(), answer = 'no' WHERE after_days = 90")))->toBe('');

    foreach (['gms_citizen', 'gms_staff', 'gms_worker'] as $role) {
        expect(rckAs($role, fn () => rckCode(fn () => DB::select('SELECT 1 FROM cases.retaliation_checkins'))))->toBe('42501');
    }
    expect(rckCode(fn () => DB::insert(
        "INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at, answered_at, answer) VALUES (?, 180, current_date, now(), now(), 'yes')",
        [$this->case],
    )))->toBe('23514');
});

it('dates the check-ins by the Addis Ababa day the case closed, whatever the session time zone', function () {
    // 22:30 UTC is already the next day in Addis Ababa.
    $closed = CarbonImmutable::now('UTC')->subDays(2)->setTime(22, 30);
    DB::statement("SET LOCAL TIME ZONE 'UTC'");
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = ?::timestamptz, state_changed_at = ?::timestamptz WHERE id = ?",
        [$closed->format('Y-m-d H:i:sP'), $closed->format('Y-m-d H:i:sP'), $this->case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    $addisDay = $closed->setTimezone('Africa/Addis_Ababa')->startOfDay();
    rckApi('POST')->assertCreated()->assertJsonPath('due_on', [
        $addisDay->addDays(30)->toDateString(), $addisDay->addDays(90)->toDateString(), $addisDay->addDays(180)->toDateString(),
    ]);
});
