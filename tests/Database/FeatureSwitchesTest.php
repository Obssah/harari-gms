<?php

use App\Actions\Config\ListFeatureSwitches;
use App\Actions\Config\SetCapabilitySwitch;
use App\Actions\Config\SetFeatureFlag;
use App\Domain\Config\FeatureChangeRefused;
use App\Domain\Config\FeatureLocked;
use App\Domain\Config\FeatureNotFound;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Feature flags and AI kill switches (D13; issue #252; ADR-0012; ADR-0016;
| Q93). Synthetic staff and reasons only.
*/

const FSW_REASON = 'Synthetic: pilot in two woredas.';

function fswStaff(string $name, ?string $role): StaffUser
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

/** As gms_staff acting as $user, with a fresh step-up for $stepUp unless it is null; rolled back at the end. */
function fswAs(StaffUser $user, ?string $stepUp, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, function () use ($stepUp, $callback) {
        if ($stepUp !== null) {
            DB::select('SELECT access.record_step_up(?, NULL)', [$stepUp]);
        }

        return $callback();
    });
}

/** What $callback throws, or null. */
function fswThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** @return array<string, bool> */
function fswSwitches(string $capability): array
{
    return collect(DB::select('SELECT locale, enabled FROM ai.capability_switches WHERE capability = ?', [$capability]))
        ->mapWithKeys(fn (object $row) => [$row->locale => $row->enabled])->sortKeys()->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Fsw');
    $this->approver = $this->staff('Approver Fsw');
    $this->admin = fswStaff('Admin Fsw', 'administrator');
    $this->officer = fswStaff('Officer Fsw', 'case_officer');
});

it('starts with every flag and every kill switch off, and the foreign channels locked', function () {
    expect(DB::select('SELECT key, locked FROM config.feature_flags WHERE enabled ORDER BY key'))->toBe([])
        ->and(array_column(DB::select('SELECT key FROM config.feature_flags WHERE locked ORDER BY key'), 'key'))
        ->toBe(['channel.foreign_email', 'channel.foreign_sms', 'channel.push', 'channel.telegram'])
        ->and(array_column(DB::select('SELECT key FROM config.feature_flags WHERE NOT locked ORDER BY key'), 'key'))
        ->toBe(['channel.sms_inbound', 'citizen.fayda_sign_in', 'intake.voice_notes', 'locale.so', 'public.statistics'])
        ->and(DB::scalar('SELECT count(*) FROM ai.capability_switches'))->toBe(32)
        ->and(DB::scalar('SELECT count(*) FROM ai.capability_switches WHERE enabled'))->toBe(0)
        ->and(DB::scalar('SELECT count(DISTINCT locale) FROM ai.capability_switches'))->toBe(4);
});

it('turns a flag on after a step-up, and off without one, keeping each change', function () {
    $outcome = fswAs($this->admin, SetFeatureFlag::STEP_UP_ACTION, function () {
        $on = app(SetFeatureFlag::class)->handle($this->admin, 'locale.so', true, '  '.FSW_REASON.'  ', '192.0.2.30');
        $again = app(SetFeatureFlag::class)->handle($this->admin, 'locale.so', true, FSW_REASON);
        $asStaff = DB::selectOne("SELECT config.feature_enabled('locale.so') AS so, config.feature_enabled('intake.voice_notes') AS voice, config.feature_enabled('no.such') AS unknown");
        $row = DB::selectOne("SELECT enabled, changed_by, changed_at IS NOT NULL AS dated FROM config.feature_flags WHERE key = 'locale.so'");
        $off = app(SetFeatureFlag::class)->handle($this->admin, 'locale.so', false, 'Synthetic: pilot ended early.');

        return [$on, $again, $asStaff, $row, $off,
            DB::select("SELECT enabled, reason, changed_by, step_up_id IS NOT NULL AS stepped FROM config.feature_flag_changes WHERE key = 'locale.so' ORDER BY changed_at"),
            DB::scalar("SELECT config.feature_enabled('locale.so')"),
        ];
    });

    expect($outcome[0])->toBeTrue()
        ->and($outcome[1])->toBeFalse()
        ->and($outcome[2])->toEqual((object) ['so' => true, 'voice' => false, 'unknown' => false])
        ->and($outcome[3])->toEqual((object) ['enabled' => true, 'changed_by' => $this->admin->id, 'dated' => true])
        ->and($outcome[4])->toBeTrue()
        ->and($outcome[5])->toEqual([
            (object) ['enabled' => true, 'reason' => FSW_REASON, 'changed_by' => $this->admin->id, 'stepped' => true],
            (object) ['enabled' => false, 'reason' => 'Synthetic: pilot ended early.', 'changed_by' => $this->admin->id, 'stepped' => false],
        ])
        ->and($outcome[6])->toBeFalse();
});

it('puts each change on the audit chain', function () {
    $events = fswAs($this->admin, SetCapabilitySwitch::STEP_UP_ACTION, function () {
        DB::select("SELECT access.record_step_up('config.feature_enable', NULL)");
        app(SetFeatureFlag::class)->handle($this->admin, 'public.statistics', true, FSW_REASON, '192.0.2.30');
        app(SetCapabilitySwitch::class)->handle($this->admin, 'category', 'am', true, FSW_REASON);
        app(SetCapabilitySwitch::class)->handle($this->admin, 'category', null, false, 'Synthetic: wrong suggestions seen.');
        DB::statement('RESET ROLE');

        return DB::select("SELECT action, actor_ref, subject, data, source_ip::text AS ip FROM audit.events WHERE action LIKE '%.%_changed' AND action IN ('config.feature_flag_changed', 'ai.capability_switch_changed') ORDER BY id");
    });

    expect(array_column($events, 'action'))->toBe(['config.feature_flag_changed', 'ai.capability_switch_changed', 'ai.capability_switch_changed'])
        ->and(array_unique(array_column($events, 'actor_ref')))->toBe([$this->admin->id])
        ->and(array_column($events, 'subject'))->toBe(['config.feature_flags:public-statistics', 'ai.capability_switches:category', 'ai.capability_switches:category'])
        ->and($events[0]->ip)->toBe('192.0.2.30/32')
        ->and(json_decode($events[0]->data, true))->toBe(['key' => 'public.statistics', 'enabled' => true])
        ->and(json_decode($events[1]->data, true))->toBe(['locale' => 'am', 'enabled' => true, 'switches' => 1, 'capability' => 'category'])
        ->and(json_decode($events[2]->data, true))->toBe(['locale' => null, 'enabled' => false, 'switches' => 1, 'capability' => 'category']);
});

it('keeps a flag that sends data abroad off', function () {
    $outcome = fswAs($this->admin, SetFeatureFlag::STEP_UP_ACTION, fn () => [
        fswThrown(fn () => app(SetFeatureFlag::class)->handle($this->admin, 'channel.telegram', true, FSW_REASON)),
        app(SetFeatureFlag::class)->handle($this->admin, 'channel.telegram', false, FSW_REASON),
        DB::scalar("SELECT enabled FROM config.feature_flags WHERE key = 'channel.telegram'"),
    ]);

    expect($outcome[0])->toBeInstanceOf(FeatureLocked::class)
        ->and($outcome[1])->toBeFalse()
        ->and($outcome[2])->toBeFalse()
        ->and(fn () => DB::transaction(fn () => DB::update("UPDATE config.feature_flags SET enabled = true WHERE key = 'channel.push'")))
        ->toThrow(QueryException::class, 'feature_flags_locked_stays_off');
});

it('refuses a flag change by anyone but an administrator in force, or without what it needs', function () {
    $former = fswStaff('Former Admin Fsw', null);
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'administrator', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$former->id, $this->granter, $this->approver]);

    foreach ([$this->officer, $former] as $user) {
        expect(fswAs($user, SetFeatureFlag::STEP_UP_ACTION, fn () => fswThrown(fn () => app(SetFeatureFlag::class)->handle($user, 'locale.so', true, FSW_REASON))))
            ->toBeInstanceOf(FeatureChangeRefused::class)
            ->and(fswAs($user, null, fn () => fswThrown(fn () => app(SetFeatureFlag::class)->handle($user, 'locale.so', false, FSW_REASON))))
            ->toBeInstanceOf(FeatureChangeRefused::class);
    }

    $thrown = fswAs($this->admin, null, fn () => [
        fswThrown(fn () => app(SetFeatureFlag::class)->handle($this->admin, 'locale.so', true, FSW_REASON)),
        fswThrown(fn () => app(SetFeatureFlag::class)->handle($this->admin, 'no.such', false, FSW_REASON)),
        fswThrown(fn () => DB::select("SELECT config.set_feature_flag('locale.so', NULL, ?, NULL)", [FSW_REASON])),
    ]);
    $short = fswAs($this->admin, SetFeatureFlag::STEP_UP_ACTION, fn () => fswThrown(fn () => app(SetFeatureFlag::class)->handle($this->admin, 'locale.so', true, 'Too short')));

    expect($thrown[0])->toBeInstanceOf(StepUpRequired::class)
        ->and($thrown[0]->action)->toBe(SetFeatureFlag::STEP_UP_ACTION)
        ->and($thrown[1])->toBeInstanceOf(FeatureNotFound::class)
        ->and($thrown[2])->toBeInstanceOf(QueryException::class)
        ->and($thrown[2]->getCode())->toBe('22023')
        ->and($short)->toBeInstanceOf(InvalidArgumentException::class);
});

it('turns an AI capability on for one language after a step-up, and off for all at once without one', function () {
    $outcome = fswAs($this->admin, SetCapabilitySwitch::STEP_UP_ACTION, function () {
        $on = app(SetCapabilitySwitch::class)->handle($this->admin, 'duplicate', 'am', true, '  '.FSW_REASON.'  ');
        DB::select('SELECT access.record_step_up(?, NULL)', [SetCapabilitySwitch::STEP_UP_ACTION]);
        $second = app(SetCapabilitySwitch::class)->handle($this->admin, 'duplicate', 'om', true, FSW_REASON);
        $again = app(SetCapabilitySwitch::class)->handle($this->admin, 'duplicate', 'om', true, FSW_REASON);
        $seen = [fswSwitches('duplicate'), DB::scalar("SELECT ai.capability_enabled('duplicate', 'am')"), DB::scalar("SELECT ai.capability_enabled('duplicate', 'en')"),
            DB::scalar("SELECT ai.capability_enabled('summary', 'am')"), fswSwitches('spam')];
        $allOff = app(SetCapabilitySwitch::class)->handle($this->admin, 'duplicate', null, false, 'Synthetic: wrong suggestions seen.');
        $offAgain = app(SetCapabilitySwitch::class)->handle($this->admin, 'duplicate', null, false, 'Synthetic: wrong suggestions seen.');

        return [$on, $second, $again, $seen, $allOff, $offAgain, fswSwitches('duplicate'),
            DB::select("SELECT locale, enabled, reason, step_up_id IS NOT NULL AS stepped FROM ai.capability_switch_changes WHERE capability = 'duplicate' ORDER BY changed_at"),
            DB::selectOne("SELECT changed_by, changed_at IS NOT NULL AS dated FROM ai.capability_switches WHERE capability = 'duplicate' AND locale = 'am'"),
            DB::selectOne("SELECT changed_by, changed_at FROM ai.capability_switches WHERE capability = 'duplicate' AND locale = 'en'"),
        ];
    });
    $off = ['am' => false, 'en' => false, 'har' => false, 'om' => false];

    expect($outcome[0])->toBe(1)
        ->and($outcome[1])->toBe(1)
        ->and($outcome[2])->toBe(0)
        ->and($outcome[3])->toBe([['am' => true, 'en' => false, 'har' => false, 'om' => true], true, false, false, $off])
        ->and($outcome[4])->toBe(2)
        ->and($outcome[5])->toBe(0)
        ->and($outcome[6])->toBe($off)
        ->and($outcome[7])->toEqual([
            (object) ['locale' => 'am', 'enabled' => true, 'reason' => FSW_REASON, 'stepped' => true],
            (object) ['locale' => 'om', 'enabled' => true, 'reason' => FSW_REASON, 'stepped' => true],
            (object) ['locale' => null, 'enabled' => false, 'reason' => 'Synthetic: wrong suggestions seen.', 'stepped' => false],
        ])
        ->and($outcome[8])->toEqual((object) ['changed_by' => $this->admin->id, 'dated' => true])
        ->and($outcome[9])->toEqual((object) ['changed_by' => null, 'changed_at' => null]);
});

it('never turns on translation or transcription for Harari', function () {
    $outcome = fswAs($this->admin, SetCapabilitySwitch::STEP_UP_ACTION, fn () => [
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'translation', 'har', true, FSW_REASON)),
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'transcription', 'har', true, FSW_REASON)),
        app(SetCapabilitySwitch::class)->handle($this->admin, 'redaction', 'har', true, FSW_REASON),
    ]);

    expect($outcome[0])->toBeInstanceOf(FeatureLocked::class)
        ->and($outcome[1])->toBeInstanceOf(FeatureLocked::class)
        ->and($outcome[2])->toBe(1)
        ->and(fn () => DB::transaction(fn () => DB::update("UPDATE ai.capability_switches SET enabled = true WHERE capability = 'translation' AND locale = 'har'")))
        ->toThrow(QueryException::class, 'capability_switches_harari_human_only');
});

it('refuses a switch change by anyone but an administrator, or that it cannot make', function () {
    $refused = fswAs($this->officer, SetCapabilitySwitch::STEP_UP_ACTION, fn () => [
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->officer, 'spam', 'am', true, FSW_REASON)),
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->officer, 'spam', null, false, FSW_REASON)),
    ]);
    $thrown = fswAs($this->admin, null, fn () => [
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'spam', 'am', true, FSW_REASON)),
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'spam', null, true, FSW_REASON)),
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'summary', 'am', false, FSW_REASON)),
        fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'spam', 'so', false, FSW_REASON)),
        fswThrown(fn () => DB::select("SELECT ai.set_capability_switch('spam', 'am', NULL, ?, NULL)", [FSW_REASON])),
    ]);
    $short = fswAs($this->admin, SetCapabilitySwitch::STEP_UP_ACTION, fn () => fswThrown(fn () => app(SetCapabilitySwitch::class)->handle($this->admin, 'spam', 'am', true, 'Too short')));

    expect($refused[0])->toBeInstanceOf(FeatureChangeRefused::class)
        ->and($refused[1])->toBeInstanceOf(FeatureChangeRefused::class)
        ->and($thrown[0])->toBeInstanceOf(StepUpRequired::class)
        ->and($thrown[0]->action)->toBe(SetCapabilitySwitch::STEP_UP_ACTION)
        ->and($thrown[1])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($thrown[2])->toBeInstanceOf(FeatureNotFound::class)
        ->and($thrown[3])->toBeInstanceOf(FeatureNotFound::class)
        ->and($thrown[4])->toBeInstanceOf(QueryException::class)
        ->and($thrown[4]->getCode())->toBe('22023')
        ->and($short)->toBeInstanceOf(InvalidArgumentException::class);
});

it('lists the flags and switches to any staff member, and the change history to administrators only', function () {
    DB::update("UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'intake.voice_notes'", [$this->admin->id]);
    DB::insert("INSERT INTO config.feature_flag_changes (key, enabled, reason, changed_by, changed_at, step_up_id) VALUES ('intake.voice_notes', false, ?, ?, now(), NULL)", [FSW_REASON, $this->admin->id]);
    DB::insert("INSERT INTO ai.capability_switch_changes (capability, locale, enabled, reason, changed_by, changed_at) VALUES ('spam', NULL, false, ?, ?, now())", [FSW_REASON, $this->admin->id]);

    $list = fswAs($this->officer, null, fn () => app(ListFeatureSwitches::class)->handle($this->officer));
    $history = fn (StaffUser $user) => fswAs($user, null, fn () => [
        (int) DB::scalar('SELECT count(*) FROM config.feature_flag_changes'),
        (int) DB::scalar('SELECT count(*) FROM ai.capability_switch_changes'),
    ]);

    expect(array_column($list['flags'], 'key'))->toBe(['channel.sms_inbound', 'citizen.fayda_sign_in', 'intake.voice_notes', 'locale.so', 'public.statistics',
        'channel.foreign_email', 'channel.foreign_sms', 'channel.push', 'channel.telegram'])
        ->and($list['flags'][2])->toMatchArray(['enabled' => true, 'locked' => false, 'changed_by_name' => 'Admin Fsw'])
        ->and($list['flags'][2]['changed_at'])->toBeString()
        ->and($list['flags'][8])->toMatchArray(['enabled' => false, 'locked' => true, 'changed_by_name' => null, 'changed_at' => null])
        ->and(count($list['switches']))->toBe(32)
        ->and(array_slice(array_column($list['switches'], 'locale'), 0, 4))->toBe(['har', 'om', 'am', 'en'])
        ->and($list['switches'][0])->toMatchArray(['capability' => 'category', 'enabled' => false])
        ->and($history($this->admin))->toBe([1, 1])
        ->and($history($this->officer))->toBe([0, 0]);
});

it('tells the citizen site only about its own flags', function () {
    DB::update("UPDATE config.feature_flags SET enabled = true WHERE key IN ('locale.so', 'public.statistics')");
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE config.feature_flags SET locked = false, enabled = true WHERE key = 'channel.push'");
    DB::statement('SET LOCAL session_replication_role = DEFAULT');

    $seen = test()->asRole('gms_citizen', null, fn () => DB::selectOne(
        "SELECT citizen.feature_enabled('locale.so') AS so, citizen.feature_enabled('public.statistics') AS stats,
                citizen.feature_enabled('intake.voice_notes') AS voice, citizen.feature_enabled('channel.push') AS push,
                citizen.feature_enabled('no.such') AS unknown, citizen.feature_enabled('channel.sms_inbound') AS sms",
    ));
    DB::update("UPDATE config.feature_flags SET enabled = true WHERE key = 'channel.sms_inbound'");
    $sms = test()->asRole('gms_citizen', null, fn () => DB::scalar("SELECT citizen.feature_enabled('channel.sms_inbound')"));

    expect($seen)->toEqual((object) ['so' => true, 'stats' => true, 'voice' => false, 'push' => false, 'unknown' => false, 'sms' => false])
        ->and($sms)->toBeTrue();
});

it('lets staff change flags and switches only through the functions', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $writes = fn (string $role, string $table): bool => (bool) DB::scalar("SELECT has_table_privilege(?, ?, 'INSERT, UPDATE, DELETE, TRUNCATE')", [$role, $table]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'config.set_feature_flag(text, boolean, text, inet)'))->toBe($role === 'gms_staff', $role)
            ->and($can($role, 'ai.set_capability_switch(text, text, boolean, text, inet)'))->toBe($role === 'gms_staff', $role)
            ->and($can($role, 'config.feature_enabled(text)'))->toBe(in_array($role, ['gms_staff', 'gms_worker'], true), $role)
            ->and($can($role, 'ai.capability_enabled(text, text)'))->toBe(in_array($role, ['gms_staff', 'gms_worker'], true), $role)
            ->and($can($role, 'citizen.feature_enabled(text)'))->toBe($role === 'gms_citizen', $role);
        foreach (['config.feature_flags', 'config.feature_flag_changes', 'ai.capability_switches', 'ai.capability_switch_changes'] as $table) {
            expect($writes($role, $table))->toBeFalse("{$role} {$table}");
        }
    }
});

it('refuses a change row without a step-up to turn something on, or a reason', function () {
    $insert = function (string $sql, array $values): string {
        try {
            DB::transaction(fn () => DB::insert($sql, $values));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };
    $a = $this->admin->id;
    $grant = (string) DB::scalar("INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'ai.capability_enable', now(), now() + interval '5 minutes') RETURNING id", [$a]);
    $flag = 'INSERT INTO config.feature_flag_changes (key, enabled, reason, changed_by, changed_at) VALUES (?, ?, ?, ?, now())';
    $switch = 'INSERT INTO ai.capability_switch_changes (capability, locale, enabled, reason, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, now())';

    expect($insert($flag, ['locale.so', false, FSW_REASON, $a]))->toBe('')
        ->and($insert($flag, ['locale.so', true, FSW_REASON, $a]))->toBe('23514')
        ->and($insert($flag, ['locale.so', false, 'Too short', $a]))->toBe('23514')
        ->and($insert($switch, ['spam', null, false, FSW_REASON, $a]))->toBe('')
        ->and($insert($switch, ['spam', 'am', true, FSW_REASON, $a]))->toBe('23514')
        ->and($insert('INSERT INTO ai.capability_switch_changes (capability, locale, enabled, reason, changed_by, changed_at, step_up_id) VALUES (?, ?, true, ?, ?, now(), ?)',
            ['spam', 'am', FSW_REASON, $a, $grant]))->toBe('')
        ->and($insert('INSERT INTO ai.capability_switch_changes (capability, locale, enabled, reason, changed_by, changed_at, step_up_id) VALUES (?, NULL, true, ?, ?, now(), ?)',
            ['spam', FSW_REASON, $a, $grant]))->toBe('23514')
        ->and($insert($switch, ['summary', 'am', false, FSW_REASON, $a]))->toBe('23514')
        ->and($insert($switch, ['spam', 'so', false, FSW_REASON, $a]))->toBe('23514')
        ->and(fn () => DB::transaction(fn () => DB::update("UPDATE config.feature_flags SET changed_by = ? WHERE key = 'locale.so'", [$a])))->toThrow(QueryException::class, 'feature_flags_change_named')
        ->and(fn () => DB::transaction(fn () => DB::update("UPDATE ai.capability_switches SET changed_at = now() WHERE capability = 'spam' AND locale = 'am'")))->toThrow(QueryException::class, 'capability_switches_change_named')
        ->and(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.feature_flags (key) VALUES ('NoDots')")))->toThrow(QueryException::class, '23514');
});
