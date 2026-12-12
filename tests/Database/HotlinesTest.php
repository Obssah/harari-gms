<?php

use App\Actions\Config\Hotlines;
use App\Domain\Config\HotlineChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Hotline and emergency numbers on the citizen sites (issue #402; A01,
| A02b, B04; Q09, Q160). Synthetic staff and reasons only; the numbers are
| the Q09 working numbers and made-up ones.
*/

const HTL_REASON = 'Synthetic: the client confirmed the number by letter.';

function htlStaff(string $name, ?string $role): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** As gms_staff acting as $user, with a fresh step-up unless $stepUp is false; rolled back at the end. */
function htlAs(StaffUser $user, bool $stepUp, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, function () use ($stepUp, $callback) {
        if ($stepUp) {
            DB::select('SELECT access.record_step_up(?, NULL)', [Hotlines::STEP_UP]);
        }

        return $callback();
    });
}

/** What $callback throws, or null. */
function htlThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function htl(): Hotlines
{
    return app(Hotlines::class);
}

/** One change as the administrator, with its own fresh step-up: a step-up is spent by one change. */
function htlSet(StaffUser $admin, string $kind, string $number, bool $confirmed, bool $shown, ?string $ip = null): bool
{
    DB::select('SELECT access.record_step_up(?, NULL)', [Hotlines::STEP_UP]);

    return htl()->set($admin, $kind, $number, $confirmed, $shown, HTL_REASON, $ip);
}

function htlGet(string $uri): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->getJson($uri));
}

/** @return array<string, array{number: string, confirmed: bool, shown: bool}> */
function htlRows(): array
{
    return collect(DB::select('SELECT kind, number, confirmed, shown FROM config.hotlines'))
        ->mapWithKeys(fn (object $r) => [$r->kind => ['number' => $r->number, 'confirmed' => $r->confirmed, 'shown' => $r->shown]])->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Htl');
    $this->approver = $this->staff('Approver Htl');
    $this->admin = htlStaff('Admin Htl', 'administrator');
    $this->officer = htlStaff('Officer Htl', 'case_officer');
});

it('starts with the Q09 emergency numbers, unconfirmed, and no GMS hotline', function () {
    expect(htlAs($this->officer, false, fn () => htl()->list($this->officer)))->toBe([
        ['kind' => 'police', 'number' => '991', 'emergency' => true, 'confirmed' => false, 'shown' => true, 'changed_by_name' => null, 'changed_at' => null],
        ['kind' => 'ambulance', 'number' => '907', 'emergency' => true, 'confirmed' => false, 'shown' => true, 'changed_by_name' => null, 'changed_at' => null],
        ['kind' => 'fire', 'number' => '939', 'emergency' => true, 'confirmed' => false, 'shown' => true, 'changed_by_name' => null, 'changed_at' => null],
    ]);
});

it('serves the numbers on the citizen API with labels in the asked language, emergency first', function () {
    $response = htlGet('/api/v1/hotlines?lang=am')->assertOk()->assertHeader('Content-Language', 'am');

    expect($response->json('hotlines'))->toBe([
        ['kind' => 'police', 'label' => __('api.hotline.police', [], 'am'), 'number' => '991', 'emergency' => true, 'confirmed' => false],
        ['kind' => 'ambulance', 'label' => __('api.hotline.ambulance', [], 'am'), 'number' => '907', 'emergency' => true, 'confirmed' => false],
        ['kind' => 'fire', 'label' => __('api.hotline.fire', [], 'am'), 'number' => '939', 'emergency' => true, 'confirmed' => false],
    ])
        ->and($response->json('hotlines.0.label'))->not->toBe('api.hotline.police')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language');
});

it('lets an administrator add the GMS hotline, confirm a number and hide one, each kept with its reason', function () {
    [$added, $confirmed, $hidden, $again, $list, $changes, $events] = htlAs($this->admin, true, function () {
        $added = htlSet($this->admin, 'gms', '0255 66 77', true, true, '10.0.0.7');
        $confirmed = htlSet($this->admin, 'police', '991', true, true);
        $hidden = htlSet($this->admin, 'fire', '939', false, false);
        $again = htl()->set($this->admin, 'fire', '939', false, false, HTL_REASON);

        return [
            $added, $confirmed, $hidden, $again,
            htl()->list($this->admin),
            DB::select('SELECT kind, number, confirmed, shown, reason, changed_by, step_up_id IS NOT NULL AS stepped FROM config.hotline_changes ORDER BY changed_at, kind'),
            DB::select("SELECT actor_ref, actor_role, data::text AS data, subject, host(source_ip) AS ip FROM audit.events WHERE action = 'config.hotline_changed' ORDER BY id"),
        ];
    });

    expect([$added, $confirmed, $hidden, $again])->toBe([true, true, true, false])
        ->and(array_column($list, 'kind'))->toBe(['police', 'ambulance', 'fire', 'gms'])
        ->and($list[3])->toMatchArray(['number' => '02556677', 'emergency' => false, 'confirmed' => true, 'shown' => true, 'changed_by_name' => 'Admin Htl'])
        ->and($list[0]['confirmed'])->toBeTrue()
        ->and($list[2]['shown'])->toBeFalse()
        ->and($changes)->toHaveCount(3)
        ->and($changes[0]->kind)->toBe('gms')
        ->and($changes[0]->number)->toBe('02556677')
        ->and($changes[0]->reason)->toBe(HTL_REASON)
        ->and($changes[0]->changed_by)->toBe($this->admin->id)
        ->and(array_column($changes, 'stepped'))->toBe([true, true, true])
        ->and($events)->toHaveCount(3)
        ->and($events[0]->actor_ref)->toBe($this->admin->id)
        ->and($events[0]->actor_role)->toBe('administrator')
        ->and($events[0]->data)->toBe('{"kind": "gms", "shown": true, "number": "02556677", "confirmed": true}')
        ->and($events[0]->subject)->toBe('config.hotlines:gms')
        ->and($events[0]->ip)->toBe('10.0.0.7');
});

it('shows only the shown numbers on the citizen API, with the GMS hotline last', function () {
    htlAs($this->admin, true, function () {
        htl()->set($this->admin, 'gms', '6060', true, true, HTL_REASON);
        htlSet($this->admin, 'ambulance', '907', true, false);
        // Back to the test's own role for the API call; the changes are still rolled back at the end.
        DB::statement('RESET ROLE');

        $lines = test()->getJson('/api/v1/hotlines?lang=en')->assertOk()->json('hotlines');

        expect(array_column($lines, 'kind'))->toBe(['police', 'fire', 'gms'])
            ->and($lines[2])->toBe(['kind' => 'gms', 'label' => 'Grievance hotline', 'number' => '6060', 'emergency' => false, 'confirmed' => true]);
    });
});

it('needs a fresh step-up for every change, and an administrator', function () {
    $noStepUp = htlAs($this->admin, false, fn () => htlThrown(fn () => htl()->set($this->admin, 'police', '991', true, true, HTL_REASON)));
    $officer = htlAs($this->officer, true, fn () => htlThrown(fn () => htl()->set($this->officer, 'police', '991', true, true, HTL_REASON)));

    $unknownKind = htlAs($this->admin, false, fn () => htlThrown(fn () => htl()->set($this->admin, 'coastguard', '992', true, true, HTL_REASON)));

    expect($noStepUp)->toBeInstanceOf(StepUpRequired::class)
        ->and($unknownKind)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($officer)->toBeInstanceOf(HotlineChangeRefused::class)
        ->and(htlRows()['police']['confirmed'])->toBeFalse();
});

it('does not take a spent step-up, or one for another action, for a second change', function () {
    [$first, $again, $other] = htlAs($this->admin, true, function () {
        $first = htl()->set($this->admin, 'police', '991', true, true, HTL_REASON);
        $again = htlThrown(fn () => htl()->set($this->admin, 'fire', '939', true, true, HTL_REASON));
        DB::select('SELECT access.record_step_up(?, NULL)', ['config.channel']);
        $other = htlThrown(fn () => htl()->set($this->admin, 'fire', '939', true, true, HTL_REASON));

        return [$first, $again, $other];
    });

    expect($first)->toBeTrue()
        ->and($again)->toBeInstanceOf(StepUpRequired::class)
        ->and($other)->toBeInstanceOf(StepUpRequired::class);
});

it('changes the number alone, and keeps the reason without the spaces around it', function () {
    [$changed, $row, $reason] = htlAs($this->admin, true, function () {
        $changed = htl()->set($this->admin, 'police', '992', false, true, '  '.HTL_REASON.'  ');

        return [$changed, htlRows()['police'], DB::scalar('SELECT reason FROM config.hotline_changes')];
    });

    expect($changed)->toBeTrue()
        ->and($row)->toBe(['number' => '992', 'confirmed' => false, 'shown' => true])
        ->and($reason)->toBe(HTL_REASON);
});

it('changes nothing, and spends no step-up, when nothing is new', function () {
    $changed = htlAs($this->admin, false, fn () => htl()->set($this->admin, 'police', '9-9-1', false, true, HTL_REASON));

    expect($changed)->toBeFalse()
        ->and(DB::scalar('SELECT count(*) FROM config.hotline_changes'))->toBe(0);
});

it('refuses a number or a reason that does not fit, and a kind it does not know', function (string $kind, string $number, string $reason) {
    $thrown = htlAs($this->admin, true, fn () => htlThrown(fn () => htl()->set($this->admin, $kind, $number, true, true, $reason)));

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and(htlRows()['police'])->toBe(['number' => '991', 'confirmed' => false, 'shown' => true]);
})->with([
    'two digits' => ['police', '99', HTL_REASON],
    'eleven digits' => ['police', '09112233445', HTL_REASON],
    'a plus sign' => ['police', '+251991', HTL_REASON],
    'letters' => ['police', '99A', HTL_REASON],
    'an empty number' => ['police', '', HTL_REASON],
    'a short reason' => ['police', '992', 'Too short'],
    'a reason over 2000 characters' => ['police', '992', str_repeat('a', 2001)],
    'an unknown kind' => ['coastguard', '992', HTL_REASON],
]);

it('keeps the kinds to the fixed set in the database too', function () {
    $thrown = htlThrown(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.hotlines (kind, number) VALUES ('coastguard', '992')")));
    $nulls = htlAs($this->admin, true, fn () => htlThrown(fn () => DB::transaction(fn () => DB::select(
        "SELECT config.set_hotline('police', '991', NULL, true, ?, NULL)",
        [HTL_REASON],
    ))));
    $nullShown = htlAs($this->admin, true, fn () => htlThrown(fn () => DB::transaction(fn () => DB::select(
        "SELECT config.set_hotline('police', '991', true, NULL, ?, NULL)",
        [HTL_REASON],
    ))));

    expect($thrown)->toBeInstanceOf(QueryException::class)
        ->and($thrown?->getCode())->toBe('23514')
        ->and($nulls?->getCode())->toBe('22023')
        ->and($nullShown?->getCode())->toBe('22023');
});

it('lets staff read the numbers but not write them, administrators read the changes, and the citizen only the shown list', function () {
    [$adminChanges, $officerChanges, $officerRows, $officerWrite] = htlAs($this->admin, true, function () {
        htl()->set($this->admin, 'police', '991', true, true, HTL_REASON);
        $adminChanges = DB::scalar('SELECT count(*) FROM config.hotline_changes');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->officer->id]);

        return [
            $adminChanges,
            DB::scalar('SELECT count(*) FROM config.hotline_changes'),
            DB::scalar('SELECT count(*) FROM config.hotlines'),
            test()->isDenied(fn () => DB::update("UPDATE config.hotlines SET number = '111'")),
        ];
    });

    expect([$adminChanges, $officerChanges, $officerRows, $officerWrite])->toBe([1, 0, 3, true])
        ->and(test()->asRole('gms_citizen', null, fn () => test()->isDenied(fn () => DB::select('SELECT * FROM config.hotlines'))))->toBeTrue()
        ->and(test()->asRole('gms_citizen', null, fn () => count(DB::select('SELECT * FROM citizen.hotlines()'))))->toBe(3)
        ->and(test()->asRole('gms_staff', null, fn () => test()->isDenied(fn () => DB::select('SELECT * FROM citizen.hotlines()'))))->toBeTrue()
        ->and(test()->asRole('gms_worker', null, fn () => test()->isDenied(fn () => DB::select('SELECT * FROM config.hotlines'))))->toBeTrue()
        ->and(test()->asRole('gms_citizen', null, fn () => test()->isDenied(fn () => DB::select("SELECT config.set_hotline('police', '991', true, true, 'x', NULL)"))))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.hotlines()', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'config.set_hotline(text, text, boolean, boolean, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'citizen.hotlines()'::regprocedure"))->toBeTrue()
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'config.hotlines'::regclass"))->toBeTrue()
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'config.hotline_changes'::regclass"))->toBeTrue();
});
