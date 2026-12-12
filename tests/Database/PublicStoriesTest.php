<?php

use App\Actions\Analytics\PublicStories;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Domain\Analytics\PublicStoryNotFound;
use App\Domain\Analytics\PublicStoryNotNow;
use App\Domain\Analytics\PublicStoryRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| "You said, we did" stories (screen A28; issue #331; Q126), run as
| gms_staff and gms_citizen. Synthetic staff, offices, actions and texts
| only; the translated texts are samples, not approved translations.
*/

const YSW_SAID = 'Synthetic: many of you said the permit office kept no posted opening hours.';

const YSW_DID = 'Synthetic: the office now posts its hours at the counter and online.';

/** A staff member with one role in force, scoped to one office or the region (null). */
function yswStaff(string $name, string $role, ?string $office, string $scopeKind = 'office'): StaffUser
{
    $id = test()->staff($name);
    yswRole($id, $role, $office, $scopeKind);

    return StaffUser::query()->findOrFail($id);
}

function yswRole(string $staffId, string $role, ?string $office, string $scopeKind = 'office'): void
{
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$staffId, $role, $office === null ? 'region' : $scopeKind, $office, test()->granter, test()->approver],
    );
    if ($scopeKind === 'office') {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$staffId, $office]);
    }
}

/** A corrective action of $office, closed as $status (open when 'open'). */
function yswAction(string $office, string $status = 'done', string $title = 'Synthetic: post opening hours'): string
{
    $closed = $status !== 'open';

    return (string) DB::scalar(
        "INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, opened_by, status, outcome, closed_by, closed_at)
         VALUES (?, 'late_service', ?, 'Synthetic: publish the opening hours.', ?, '2026-11-30', ?, ?, ?, ?, ?) RETURNING id",
        [$office, $title, test()->owner->id, test()->manager->id, $status,
            $closed ? 'Synthetic: the hours are posted now.' : null, $closed ? test()->manager->id : null, $closed ? '2026-11-20 08:00:00+03' : null],
    );
}

/** Links $count synthetic cases to $action. */
function yswLink(string $action, int $count): void
{
    static $n = 0;
    for ($i = 0; $i < $count; $i++) {
        $n++;
        $case = test()->case(sprintf('HR-2026-YSW%03d', $n), test()->officeA);
        DB::insert('INSERT INTO cases.corrective_action_cases (action_id, case_id, linked_by) VALUES (?, ?, ?)', [$action, $case, test()->manager->id]);
    }
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function yswAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function yswDraft(StaffUser $by, ?string $action = null, string $said = YSW_SAID, string $did = YSW_DID): string
{
    return yswAsStaff(fn (): string => app(PublicStories::class)->draft($by, $action ?? test()->action, $said, $did, '192.0.2.81'));
}

function yswPublish(StaffUser $by, string $story): void
{
    yswAsStaff(fn () => app(PublicStories::class)->publish($by, $story, '192.0.2.81'));
}

function yswWithdraw(StaffUser $by, string $story, string $reason = 'Synthetic: the office asked to correct a detail.'): void
{
    yswAsStaff(fn () => app(PublicStories::class)->withdraw($by, $story, $reason, '192.0.2.81'));
}

/** @return list<array<string, mixed>> */
function yswList(StaffUser $by): array
{
    return yswAsStaff(fn (): array => app(PublicStories::class)->list($by));
}

/** @return list<array<string, mixed>> */
function yswPublished(string $locale = 'en'): array
{
    return test()->asRole('gms_citizen', null, fn (): array => app(PublicStories::class)->published($locale));
}

function yswThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function yswExpectThrown(?Throwable $e, string $class, string $message): void
{
    expect($e)->toBeInstanceOf($class)
        ->and($e?->getMessage())->toBe($message);
}

/** The SQLSTATE of $sql run as the owner, or '' when it succeeds. */
function yswCode(string $sql, array $bindings = []): string
{
    DB::statement('SAVEPOINT ysw');
    try {
        DB::statement($sql, $bindings);
        DB::statement('RELEASE SAVEPOINT ysw');

        return '';
    } catch (QueryException $e) {
        DB::statement('ROLLBACK TO SAVEPOINT ysw');

        return (string) $e->getCode().' '.($e->errorInfo[2] ?? '');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ysw');
    $this->approver = $this->staff('Approver Ysw');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-YSW-A', 'Synthetic permit office') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-YSW-B', 'Synthetic water office') RETURNING id");
    $this->owner = yswStaff('Owner Ysw', 'case_officer', $this->officeA);
    $this->manager = yswStaff('Supervisor Ysw', 'supervisor', $this->officeA);
    $this->head = yswStaff('Office Head Ysw', 'office_head', $this->officeA);
    $this->otherManager = yswStaff('Other Supervisor Ysw', 'supervisor', $this->officeB);
    // A DPO with no office scope: they still read and act on every story.
    $this->dpo = yswStaff('Dpo Ysw', 'dpo', null, 'region');
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('late_service', 'service', 'Synthetic: the service came late')");
    $this->action = yswAction($this->officeA);
});

it('keeps the stories to the functions: no grants, row security forced', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $staffFunctions = [
        'cases.draft_public_story(uuid, text, text, inet)',
        'cases.publish_public_story(uuid, inet)',
        'cases.withdraw_public_story(uuid, text, inet)',
        'cases.public_stories_list()',
    ];

    foreach (['gms_staff', 'gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        foreach ($staffFunctions as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        expect($can($role, 'citizen.public_stories(text[])'))->toBe($role === 'gms_citizen', $role)
            ->and(DB::scalar("SELECT has_table_privilege(?, 'cases.public_stories', 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')", [$role]))->toBeFalse($role);
    }
    expect(DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'cases.public_stories'::regclass"))
        ->toEqual((object) ['relrowsecurity' => true, 'relforcerowsecurity' => true]);
});

it('lets a manager of the office draft and edit a story, on the audit chain without the texts', function () {
    $id = yswDraft($this->manager, said: '  '.YSW_SAID.'  ');
    $again = yswDraft($this->head, did: 'Synthetic: the office posts its hours on a board by the door.');

    $row = DB::selectOne('SELECT * FROM cases.public_stories WHERE id = ?', [$id]);
    $events = DB::select('SELECT actor_ref, actor_role, action, case_id, data, host(source_ip) AS ip FROM audit.events WHERE subject = ? ORDER BY id', ['cases.public_stories:'.$id]);

    expect($again)->toBe($id)
        ->and($row->action_id)->toBe($this->action)
        ->and($row->you_said)->toBe(YSW_SAID)
        ->and($row->we_did)->toBe('Synthetic: the office posts its hours on a board by the door.')
        ->and($row->status)->toBe('draft')
        ->and($row->drafted_by)->toBe($this->manager->id)
        ->and($row->published_at)->toBeNull()
        ->and(array_map(fn (object $e): array => [$e->actor_ref, $e->actor_role, $e->action, $e->case_id, json_decode($e->data, true), $e->ip], $events))->toBe([
            [$this->manager->id, 'supervisor', 'public_story.drafted', null, ['action_id' => $this->action], '192.0.2.81'],
            [$this->head->id, 'office_head', 'public_story.drafted', null, ['action_id' => $this->action], '192.0.2.81'],
        ]);
});

it('refuses a draft from anyone but a manager of the office, or for an action not done', function () {
    yswExpectThrown(yswThrown(fn () => yswDraft($this->owner)), PublicStoryRefused::class, 'Stories are managed by a supervisor or office head of the office.');
    yswExpectThrown(yswThrown(fn () => yswDraft($this->otherManager)), PublicStoryNotFound::class, 'No such story or corrective action.');
    yswExpectThrown(yswThrown(fn () => yswDraft($this->manager, 'not-a-uuid')), PublicStoryNotFound::class, 'No such story or corrective action.');
    yswExpectThrown(yswThrown(fn () => yswDraft($this->manager, yswAction($this->officeA, 'open'))), PublicStoryNotNow::class, 'A story tells of a corrective action done.');
    yswExpectThrown(yswThrown(fn () => yswDraft($this->manager, yswAction($this->officeA, 'dropped'))), PublicStoryNotNow::class, 'A story tells of a corrective action done.');

    expect(DB::scalar('SELECT count(*) FROM cases.public_stories'))->toBe(0);
});

it('refuses texts that are too short or too long, or that carry a number or an email address', function (string $said, string $did) {
    yswExpectThrown(yswThrown(fn () => yswDraft($this->manager, said: $said, did: $did)), InvalidArgumentException::class,
        'A story says what people raised and what changed, in 10 to 500 characters each, with no phone or ID number and no email address.');
})->with([
    'said too short' => ['Too short', YSW_DID],
    'did too long' => [YSW_SAID, str_repeat('x', 501)],
    'a phone number' => [YSW_SAID, 'Synthetic: call 0911 234 567 for the hours.'],
    'a phone number in "said"' => ['Synthetic: a caller from +251911234567 asked.', YSW_DID],
    'seven digits in "said"' => ['Synthetic: a caller on 091 1234 asked.', YSW_DID],
    'seven digits in "did"' => [YSW_SAID, 'Synthetic: the desk line is now 091 1234.'],
    'an ID number' => [YSW_SAID, 'Synthetic: card 1234 5678 9012 3456 checked.'],
    'an email address' => [YSW_SAID, 'Synthetic: write to hours@office.example for the hours.'],
    'an email address in "said"' => ['Synthetic: ask me@office.example please.', YSW_DID],
]);

it('takes dates, years and short numbers in a story', function () {
    $id = yswDraft($this->manager, said: 'Synthetic: you said form 123456 was hard to find.',
        did: 'Synthetic: since 2026-11-20 the office opens at 8:30, and 12 counters serve @ the front.');

    expect(DB::scalar('SELECT we_did FROM cases.public_stories WHERE id = ?', [$id]))->toStartWith('Synthetic: since 2026-11-20');
});

it('lets a DPO who did not draft a story publish it, once', function () {
    $id = yswDraft($this->manager);
    $both = yswStaff('Supervisor And Dpo Ysw', 'supervisor', $this->officeA);
    yswRole($both->id, 'dpo', null);
    $mine = yswDraft($both, yswAction($this->officeA, title: 'Synthetic: answer the phone'));

    yswExpectThrown(yswThrown(fn () => yswPublish($this->manager, $id)), PublicStoryRefused::class, 'A DPO who did not draft the story publishes it.');
    yswExpectThrown(yswThrown(fn () => yswPublish($this->head, $id)), PublicStoryRefused::class, 'A DPO who did not draft the story publishes it.');
    yswExpectThrown(yswThrown(fn () => yswPublish($both, $mine)), PublicStoryRefused::class, 'A DPO who did not draft the story publishes it.');
    yswExpectThrown(yswThrown(fn () => yswPublish($this->dpo, '00000000-0000-7000-8000-000000000000')), PublicStoryNotFound::class, 'No such story or corrective action.');
    yswPublish($this->dpo, $id);
    yswExpectThrown(yswThrown(fn () => yswPublish($both, $id)), PublicStoryNotNow::class, 'The story is already published.');
    yswExpectThrown(yswThrown(fn () => yswDraft($this->manager)), PublicStoryNotNow::class, 'The story is already published.');

    $row = DB::selectOne('SELECT status, published_by, published_at FROM cases.public_stories WHERE id = ?', [$id]);
    $event = DB::selectOne("SELECT actor_ref, actor_role, case_id, data FROM audit.events WHERE subject = ? AND action = 'public_story.published'", ['cases.public_stories:'.$id]);

    expect($row->status)->toBe('published')
        ->and($row->published_by)->toBe($this->dpo->id)
        ->and($row->published_at)->not->toBeNull()
        ->and([$event->actor_ref, $event->actor_role, $event->case_id, json_decode($event->data, true)])->toBe([$this->dpo->id, 'dpo', null, ['action_id' => $this->action]]);
});

it('lets a DPO or a manager of the office withdraw a published story, with a reason', function () {
    $first = yswDraft($this->manager);
    $second = yswDraft($this->manager, yswAction($this->officeA, title: 'Synthetic: answer the phone'));

    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->manager, $first)), PublicStoryNotNow::class, 'Only a published story is withdrawn.');
    expect(yswAsStaff(fn (): string => StaffContext::run($this->dpo->id, fn (): string => yswCode(
        "SELECT cases.withdraw_public_story(?::uuid, 'Synthetic: a reason.', NULL)", [$first],
    ))))->toStartWith('55000 ERROR:  only a published story is withdrawn');
    yswPublish($this->dpo, $first);
    yswPublish($this->dpo, $second);
    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->otherManager, $first)), PublicStoryNotFound::class, 'No such story or corrective action.');
    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->owner, $first)), PublicStoryRefused::class, 'Stories are managed by a supervisor or office head of the office.');
    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->head, $first, 'Too short')), InvalidArgumentException::class, 'A withdrawal gives a reason of 10 to 500 characters.');
    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->dpo, $first, str_repeat('r', 501))), InvalidArgumentException::class, 'A withdrawal gives a reason of 10 to 500 characters.');

    yswWithdraw($this->head, $first, '  Synthetic: the office asked to correct a detail.  ');
    yswWithdraw($this->dpo, $second);
    yswExpectThrown(yswThrown(fn () => yswWithdraw($this->dpo, $first)), PublicStoryNotNow::class, 'Only a published story is withdrawn.');

    $rows = DB::select('SELECT id, status, withdrawn_by, withdraw_reason FROM cases.public_stories ORDER BY drafted_at');
    $roles = DB::select("SELECT actor_role FROM audit.events WHERE action = 'public_story.withdrawn' ORDER BY id");

    expect(array_map(fn (object $r): array => [$r->id, $r->status, $r->withdrawn_by, $r->withdraw_reason], $rows))->toBe([
        [$first, 'withdrawn', $this->head->id, 'Synthetic: the office asked to correct a detail.'],
        [$second, 'withdrawn', $this->dpo->id, 'Synthetic: the office asked to correct a detail.'],
    ])->and(array_column($roles, 'actor_role'))->toBe(['office_head', 'dpo']);
});

it('keeps a story whole: texts fixed once published, one way through its states, never deleted', function () {
    $id = yswDraft($this->manager);
    $set = fn (string $assignments): string => yswCode("UPDATE cases.public_stories SET {$assignments} WHERE id = ?", [$id]);

    expect($set("status = 'withdrawn', withdrawn_by = drafted_by, withdrawn_at = now(), withdraw_reason = 'Synthetic reason.', published_by = '{$this->dpo->id}', published_at = now()"))->toStartWith('55000')
        ->and($set("action_id = '".yswAction($this->officeA, title: 'Synthetic: another action')."'"))->toStartWith('55000')
        ->and($set('drafted_at = drafted_at - interval \'1 day\''))->toStartWith('55000')
        ->and($set("drafted_by = '{$this->head->id}'"))->toStartWith('55000')
        ->and($set("status = 'published', published_by = drafted_by, published_at = now()"))->toStartWith('23514')
        ->and($set("you_said = 'Synthetic: a draft may change.'"))->toBe('');

    yswPublish($this->dpo, $id);

    expect($set("you_said = 'Synthetic: a published text may not.'"))->toStartWith('55000 ERROR:  a story is drafted, published once and withdrawn once, and its texts are fixed once published')
        ->and($set("we_did = 'Synthetic: a published text may not.'"))->toStartWith('55000')
        ->and($set("status = 'draft', published_by = NULL, published_at = NULL"))->toStartWith('55000')
        ->and(yswCode('DELETE FROM cases.public_stories WHERE id = ?', [$id]))->toStartWith('55000 ERROR:  a story is never deleted');

    $withdraw = "status = 'withdrawn', withdrawn_by = drafted_by, withdrawn_at = now(), withdraw_reason = 'Synthetic reason.'";
    expect($set("{$withdraw}, you_said = 'Synthetic: changed on the way out.'"))->toStartWith('55000')
        ->and($set("{$withdraw}, we_did = 'Synthetic: changed on the way out.'"))->toStartWith('55000');

    yswWithdraw($this->dpo, $id);
    expect($set("withdraw_reason = 'Synthetic: another reason.'"))->toStartWith('55000');
});

it('lists the stories of the offices a person covers, every story for a DPO, drafts first', function () {
    // The draft is older than the publication: drafts still come first.
    $draft = yswDraft($this->manager, yswAction($this->officeA, title: 'Synthetic: answer the phone'));
    $published = yswDraft($this->manager);
    yswPublish($this->dpo, $published);
    $water = yswDraft($this->otherManager, yswAction($this->officeB, title: 'Synthetic: fix the water queue'));
    yswLink($this->action, 2);

    $mine = yswList($this->manager);

    expect(array_column($mine, 'id'))->toBe([$draft, $published])
        ->and($mine[1])->toMatchArray(['action_id' => $this->action, 'office_id' => $this->officeA, 'office_name' => 'Synthetic permit office',
            'action_title' => 'Synthetic: post opening hours', 'action_outcome' => 'Synthetic: the hours are posted now.',
            'you_said' => YSW_SAID, 'we_did' => YSW_DID, 'status' => 'published', 'drafted_by' => $this->manager->id,
            'published_by' => $this->dpo->id, 'withdrawn_by' => null, 'withdraw_reason' => null, 'cases' => 2])
        ->and(array_column(yswList($this->otherManager), 'id'))->toBe([$water])
        ->and(array_column(yswList($this->dpo), 'id'))->toBe([$water, $draft, $published])
        ->and(yswList($this->owner))->toHaveCount(2);
});

it('shows the citizen site published stories only, newest first, with the cases count from 5', function () {
    // Days are Addis Ababa days, whatever the session's time zone.
    DB::statement("SET TIME ZONE 'UTC'");
    $older = yswDraft($this->manager);
    yswPublish($this->dpo, $older);
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE cases.public_stories SET published_at = '2026-12-01 23:30:00+00' WHERE id = ?", [$older]);
    DB::statement('SET LOCAL session_replication_role = origin');
    $newer = yswDraft($this->manager, yswAction($this->officeA, title: 'Synthetic: answer the phone'));
    yswPublish($this->dpo, $newer);
    yswDraft($this->manager, yswAction($this->officeA, title: 'Synthetic: a draft'));
    $withdrawn = yswDraft($this->otherManager, yswAction($this->officeB, title: 'Synthetic: a withdrawn one'));
    yswPublish($this->dpo, $withdrawn);
    yswWithdraw($this->dpo, $withdrawn);
    yswLink($this->action, 5);
    yswLink((string) DB::scalar('SELECT action_id FROM cases.public_stories WHERE id = ?', [$newer]), 4);

    $stories = yswPublished();

    expect(array_column($stories, 'id'))->toBe([$newer, $older])
        ->and($stories[1])->toBe(['id' => $older, 'office_name' => 'Synthetic permit office', 'office_name_lang' => 'en',
            'you_said' => YSW_SAID, 'you_said_lang' => 'en', 'we_did' => YSW_DID, 'we_did_lang' => 'en',
            'done_on' => '2026-11-20', 'published_on' => '2026-12-02', 'cases' => 5])
        ->and($stories[0]['cases'])->toBeNull();
});

it('translates a story like reference data, shown once a second person approved it', function () {
    $id = yswDraft($this->manager);
    $people = [];
    foreach (['translator' => 'Translator Ysw', 'language_reviewer' => 'Reviewer Ysw'] as $role => $name) {
        $staffId = $this->staff($name);
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', 'om', ?, ?)",
            [$staffId, $role, $this->granter, $this->approver],
        );
        $people[$role] = StaffUser::query()->findOrFail($staffId);
    }
    [$translator, $reviewer] = [$people['translator'], $people['language_reviewer']];
    $manage = app(ManageReferenceTranslations::class);

    $manage->edit($translator, 'cases.public_stories', $id, 'you_said', 'om', 'Fakkeenya: hedduun keessan sa\'aatiin hojii hin maxxanfamne jettan.', null);
    yswPublish($this->dpo, $id);
    expect(yswPublished('om')[0])->toMatchArray(['you_said' => YSW_SAID, 'you_said_lang' => 'en']);

    $manage->approve($reviewer, 'cases.public_stories', $id, 'you_said', 'om', null);
    expect(yswPublished('om')[0])->toMatchArray(['you_said' => 'Fakkeenya: hedduun keessan sa\'aatiin hojii hin maxxanfamne jettan.', 'you_said_lang' => 'om',
        'we_did' => YSW_DID, 'we_did_lang' => 'en'])
        ->and(yswPublished('en')[0]['you_said'])->toBe(YSW_SAID)
        ->and(fn () => $manage->edit($translator, 'cases.public_stories', $id, 'withdraw_reason', 'om', 'Sababa', null))
        ->toThrow(QueryException::class, 'cases.public_stories.withdraw_reason cannot be translated');
});

it('answers GET /api/v1/stories for anyone, and lets caches keep it', function () {
    $id = yswDraft($this->manager);
    yswPublish($this->dpo, $id);

    $response = test()->asRole('gms_citizen', null, fn (): TestResponse => test()->getJson('/api/v1/stories?lang=am'))
        ->assertOk()->assertHeader('Content-Language', 'am');

    expect($response->json('stories'))->toHaveCount(1)
        ->and($response->json('stories.0'))->toMatchArray(['id' => $id, 'office_name' => 'Synthetic permit office', 'you_said' => YSW_SAID, 'cases' => null])
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($response->headers->getCookies())->toBe([]);
});
