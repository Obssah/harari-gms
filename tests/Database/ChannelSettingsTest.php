<?php

use App\Actions\Config\ChannelSettings;
use App\Actions\Intake\RegisterCase;
use App\Actions\Messaging\SendNotices;
use App\Actions\Messaging\SendStaffAlerts;
use App\Domain\Config\ChannelChangeRefused;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Domain\Messaging\ChannelPaused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Channel settings (D16; issue #268; notifications.md §2, §7; ADR-0016;
| Q100). Synthetic staff, reasons and sender names only.
*/

const CHS_REASON = 'Synthetic: the aggregator reports an outage.';

function chsStaff(string $name, ?string $role): StaffUser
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
function chsAs(StaffUser $user, ?string $stepUp, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, function () use ($stepUp, $callback) {
        if ($stepUp !== null) {
            DB::select('SELECT access.record_step_up(?, NULL)', [$stepUp]);
        }

        return $callback();
    });
}

/** What $callback throws, or null. */
function chsThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function chs(): ChannelSettings
{
    return app(ChannelSettings::class);
}

/** @return array<string, bool> */
function chsPaused(): array
{
    return collect(DB::select('SELECT channel, paused FROM config.channel_settings ORDER BY channel'))
        ->mapWithKeys(fn (object $row) => [$row->channel => $row->paused])->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Chs');
    $this->approver = $this->staff('Approver Chs');
    $this->admin = chsStaff('Admin Chs', 'administrator');
    $this->officer = chsStaff('Officer Chs', 'case_officer');
});

it('starts with SMS and email running and no sender, and has no row for Telegram or USSD', function () {
    expect(chsPaused())->toBe(['email' => false, 'sms' => false])
        ->and(chsAs($this->officer, null, fn () => chs()->list($this->officer)))->toBe([
            ['channel' => 'sms', 'paused' => false, 'sms_sender_id' => null, 'sms_short_code' => null, 'changed_by_name' => null, 'changed_at' => null],
            ['channel' => 'email', 'paused' => false, 'sms_sender_id' => null, 'sms_short_code' => null, 'changed_by_name' => null, 'changed_at' => null],
        ]);

    foreach (['telegram', 'ussd', 'push'] as $channel) {
        $thrown = chsThrown(fn () => DB::transaction(fn () => DB::insert('INSERT INTO config.channel_settings (channel) VALUES (?)', [$channel])));
        expect($thrown)->toBeInstanceOf(QueryException::class)
            ->and($thrown?->getCode())->toBe('23514')
            ->and(DB::scalar('SELECT config.channel_paused(?)', [$channel]))->toBeFalse();
    }
});

it('pauses a channel at once without a step-up, and resumes it only after one, keeping each change', function () {
    $paused = chsAs($this->admin, null, fn () => [
        chs()->pause($this->admin, 'sms', CHS_REASON, '192.0.2.20'),
        chs()->pause($this->admin, 'sms', CHS_REASON),
        chsPaused(),
        DB::scalar("SELECT config.channel_paused('sms')"),
        chsThrown(fn () => chs()->resume($this->admin, 'sms', 'Synthetic: the aggregator is back.')),
    ]);
    expect($paused[0])->toBeTrue()
        ->and($paused[1])->toBeFalse()
        ->and($paused[2])->toBe(['email' => false, 'sms' => true])
        ->and($paused[3])->toBeTrue()
        ->and($paused[4])->toBeInstanceOf(StepUpRequired::class)
        ->and($paused[4]->action)->toBe(ChannelSettings::RESUME_STEP_UP);

    $resumed = chsAs($this->admin, ChannelSettings::RESUME_STEP_UP, function () {
        chs()->pause($this->admin, 'email', CHS_REASON);
        DB::select('SELECT access.record_step_up(?, NULL)', [ChannelSettings::RESUME_STEP_UP]);

        return [
            chs()->resume($this->admin, 'email', '  Synthetic: the mail relay is back.  '),
            chs()->resume($this->admin, 'email', 'Synthetic: the mail relay is back.'),
            chsPaused(),
            array_map(fn (object $r): array => (array) $r, DB::select(
                'SELECT channel, change, reason, changed_by, step_up_id IS NOT NULL AS stepped FROM config.channel_setting_changes ORDER BY changed_at',
            )),
            array_map(fn (object $r): array => [$r->action, $r->subject, json_decode($r->data, true), $r->ip], DB::select(
                "SELECT action, subject, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'config.channel%' ORDER BY id",
            )),
            DB::scalar("SELECT changed_by FROM config.channel_settings WHERE channel = 'email'"),
        ];
    });

    expect($resumed[0])->toBeTrue()
        ->and($resumed[1])->toBeFalse()
        ->and($resumed[2])->toBe(['email' => false, 'sms' => false])
        ->and($resumed[3])->toBe([
            ['channel' => 'email', 'change' => 'paused', 'reason' => CHS_REASON, 'changed_by' => $this->admin->id, 'stepped' => false],
            ['channel' => 'email', 'change' => 'resumed', 'reason' => 'Synthetic: the mail relay is back.', 'changed_by' => $this->admin->id, 'stepped' => true],
        ])
        ->and($resumed[4])->toBe([
            ['config.channel_paused', 'config.channel_settings:email', ['channel' => 'email'], null],
            ['config.channel_resumed', 'config.channel_settings:email', ['channel' => 'email'], null],
        ])
        ->and($resumed[5])->toBe($this->admin->id);
});

it('sets the SMS sender ID and short code after a step-up, and clears them', function () {
    expect(chsThrown(fn () => chsAs($this->admin, null, fn () => chs()->setSmsSender($this->admin, 'HarariGMS', '8044', CHS_REASON))))
        ->toBeInstanceOf(StepUpRequired::class);

    $set = chsAs($this->admin, ChannelSettings::SMS_SENDER_STEP_UP, function () {
        $first = chs()->setSmsSender($this->admin, ' HarariGMS ', '8044', CHS_REASON, '192.0.2.21');
        $again = chs()->setSmsSender($this->admin, 'HarariGMS', '8044', CHS_REASON);
        $row = (array) DB::selectOne("SELECT sms_sender_id, sms_short_code FROM config.channel_settings WHERE channel = 'sms'");
        DB::select('SELECT access.record_step_up(?, NULL)', [ChannelSettings::SMS_SENDER_STEP_UP]);
        $cleared = chs()->setSmsSender($this->admin, '', null, 'Synthetic: the sender ID was withdrawn.');

        return [
            $first, $again, $row, $cleared,
            (array) DB::selectOne("SELECT sms_sender_id, sms_short_code FROM config.channel_settings WHERE channel = 'sms'"),
            array_map(fn (object $r): array => (array) $r, DB::select(
                "SELECT change, sms_sender_id, sms_short_code, step_up_id IS NOT NULL AS stepped FROM config.channel_setting_changes WHERE channel = 'sms' ORDER BY changed_at",
            )),
            array_map(fn (object $r): array => [$r->action, json_decode($r->data, true), $r->ip], DB::select(
                "SELECT action, data, host(source_ip) AS ip FROM audit.events WHERE action = 'config.channel_sms_sender_changed' ORDER BY id",
            )),
        ];
    });

    expect($set[0])->toBeTrue()
        ->and($set[1])->toBeFalse()
        ->and($set[2])->toBe(['sms_sender_id' => 'HarariGMS', 'sms_short_code' => '8044'])
        ->and($set[3])->toBeTrue()
        ->and($set[4])->toBe(['sms_sender_id' => null, 'sms_short_code' => null])
        ->and($set[5])->toBe([
            ['change' => 'sms_sender', 'sms_sender_id' => 'HarariGMS', 'sms_short_code' => '8044', 'stepped' => true],
            ['change' => 'sms_sender', 'sms_sender_id' => null, 'sms_short_code' => null, 'stepped' => true],
        ])
        ->and($set[6])->toBe([
            ['config.channel_sms_sender_changed', ['sender_id' => 'HarariGMS', 'short_code' => '8044'], '192.0.2.21'],
            ['config.channel_sms_sender_changed', ['sender_id' => null, 'short_code' => null], null],
        ]);
});

it('refuses a sender ID or short code the networks would not take, and a short reason', function (?string $sender, ?string $code, string $reason) {
    $thrown = chsThrown(fn () => chsAs($this->admin, ChannelSettings::SMS_SENDER_STEP_UP, fn () => chs()->setSmsSender($this->admin, $sender, $code, $reason)));

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and(DB::scalar("SELECT sms_sender_id IS NULL AND sms_short_code IS NULL FROM config.channel_settings WHERE channel = 'sms'"))->toBeTrue();
})->with([
    'a sender ID of 12 characters' => ['HarariGMS123', null, CHS_REASON],
    'a sender ID of 2 characters' => ['HG', null, CHS_REASON],
    'a sender ID of digits only' => ['80440', null, CHS_REASON],
    'a sender ID with a dash' => ['Harari-GMS', null, CHS_REASON],
    'a sender ID in Ethiopic' => ['ሐረሪ', null, CHS_REASON],
    'a short code with a letter' => [null, '80A4', CHS_REASON],
    'a short code of 7 digits' => [null, '8044000', CHS_REASON],
    'a short code of 2 digits' => [null, '80', CHS_REASON],
    'a reason of 9 characters' => ['HarariGMS', '8044', 'Too short'],
]);

it('lets only an administrator in force change a channel', function () {
    $refused = fn (StaffUser $user, Closure $call): ?Throwable => chsThrown(fn () => chsAs($user, ChannelSettings::RESUME_STEP_UP, $call));

    expect($refused($this->officer, fn () => chs()->pause($this->officer, 'sms', CHS_REASON)))->toBeInstanceOf(ChannelChangeRefused::class)
        ->and($refused($this->officer, fn () => chs()->setSmsSender($this->officer, 'HarariGMS', null, CHS_REASON)))->toBeInstanceOf(ChannelChangeRefused::class)
        ->and($refused($this->admin, fn () => chs()->pause($this->admin, 'telegram', CHS_REASON)))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($refused($this->admin, fn () => chs()->pause($this->admin, 'sms', 'Too short')))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(chsPaused())->toBe(['email' => false, 'sms' => false]);

    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 minute', valid_from = now() - interval '1 day' WHERE staff_user_id = ?", [$this->admin->id]);
    expect($refused($this->admin, fn () => chs()->pause($this->admin, 'sms', CHS_REASON)))->toBeInstanceOf(ChannelChangeRefused::class);

    foreach (['INSERT', 'UPDATE', 'DELETE'] as $right) {
        expect(DB::scalar("SELECT has_table_privilege('gms_staff', 'config.channel_settings', ?)", [$right]))->toBeFalse()
            ->and(DB::scalar("SELECT has_table_privilege('gms_staff', 'config.channel_setting_changes', ?)", [$right]))->toBeFalse()
            ->and(DB::scalar("SELECT has_table_privilege('gms_worker', 'config.channel_settings', ?)", [$right]))->toBeFalse();
    }
    expect(DB::scalar("SELECT has_function_privilege('gms_worker', 'config.channel_paused(text)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'config.set_channel_paused(text, boolean, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'config.channel_paused(text)', 'EXECUTE')"))->toBeFalse();
});

it('shows the change history to administrators only', function () {
    chsAs($this->admin, null, fn () => chs()->pause($this->admin, 'sms', CHS_REASON));
    DB::insert(
        "INSERT INTO config.channel_setting_changes (channel, change, reason, changed_by, changed_at) VALUES ('sms', 'paused', ?, ?, now())",
        [CHS_REASON, $this->admin->id],
    );

    expect(chsAs($this->admin, null, fn () => DB::scalar('SELECT count(*) FROM config.channel_setting_changes')))->toBe(1)
        ->and(chsAs($this->officer, null, fn () => DB::scalar('SELECT count(*) FROM config.channel_setting_changes')))->toBe(0)
        ->and(test()->asRole('gms_worker', null, fn () => DB::scalar("SELECT paused FROM config.channel_settings WHERE channel = 'sms'")))->toBeFalse();
});

it('keeps each change row whole', function () {
    $insert = fn (string $change, ?string $sender, ?string $stepUp, string $channel = 'sms'): string => (function () use ($change, $sender, $stepUp, $channel): string {
        try {
            DB::transaction(fn () => DB::insert(
                'INSERT INTO config.channel_setting_changes (channel, change, sms_sender_id, reason, changed_by, changed_at, step_up_id) VALUES (?, ?, ?, ?, ?, now(), ?)',
                [$channel, $change, $sender, CHS_REASON, $this->admin->id, $stepUp],
            ));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    })();
    $grant = (string) DB::scalar(
        "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'config.channel_resume', now(), now() + interval '5 minutes') RETURNING id",
        [$this->admin->id],
    );

    expect($insert('resumed', null, null))->toBe('23514')
        ->and($insert('sms_sender', 'HarariGMS', null))->toBe('23514')
        ->and($insert('paused', null, $grant))->toBe('23514')
        ->and($insert('paused', 'HarariGMS', null))->toBe('23514')
        ->and($insert('sms_sender', 'HarariGMS', $grant, 'email'))->toBe('23514')
        ->and($insert('sms_sender', 'HarariGMS', $grant))->toBe('')
        ->and($insert('resumed', null, $grant, 'email'))->toBe('')
        ->and(chsThrown(fn () => DB::transaction(fn () => DB::update("UPDATE config.channel_settings SET sms_sender_id = 'HarariGMS' WHERE channel = 'email'"))))
        ->toBeInstanceOf(QueryException::class)
        ->and(chsThrown(fn () => DB::transaction(fn () => DB::update("UPDATE config.channel_settings SET changed_at = now() WHERE channel = 'sms'"))))
        ->toBeInstanceOf(QueryException::class);
});

it('stops the senders on a paused channel and leaves its notices and alerts waiting', function () {
    config(['gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'], 'gms.citizen_host' => 'gms.example.gov.et', 'gms.notice_channels' => ['sms', 'email']]);
    $registered = app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en'),
        '492107',
        new ConfidentialIdentity(name: 'Synthetic Filer', contactChannel: 'sms', contact: '0911 22 33 44'),
    );
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{sms}')", [$registered->caseId]);
    $notice = (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
         SELECT c.id, 'sms', 'citizen.notice.generic', c.locale, '{t3}', t.at, t.at FROM cases.cases c, (SELECT clock_timestamp() AS at) t WHERE c.id = ? RETURNING id",
        [$registered->caseId],
    );
    DB::update("UPDATE config.channel_settings SET paused = true, changed_by = ?, changed_at = now() WHERE channel = 'sms'", [$this->admin->id]);

    $asWorker = fn (Closure $call): mixed => test()->asRole('gms_worker', null, $call);
    expect(chsThrown(fn () => $asWorker(fn () => app(SendNotices::class)->handle('sms'))))->toBeInstanceOf(ChannelPaused::class)
        ->and(chsThrown(fn () => $asWorker(fn () => app(SendStaffAlerts::class)->handle('sms'))))->toBeInstanceOf(ChannelPaused::class)
        ->and(DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$notice]))->toBe('queued')
        ->and($asWorker(fn () => app(SendNotices::class)->handle('email')))->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'paused' => false]);

    $this->artisan('gms:notices-send')
        ->expectsOutputToContain('An administrator has paused sms; its notices wait.')
        ->expectsOutputToContain('email: claimed 0')
        ->assertSuccessful();
    $this->artisan('gms:staff-alerts-send')
        ->expectsOutputToContain('An administrator has paused sms; its alerts wait.')
        ->assertSuccessful();
    expect(DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$notice]))->toBe('queued');

    DB::update("UPDATE config.channel_settings SET paused = false WHERE channel = 'sms'");
    expect($asWorker(fn () => app(SendNotices::class)->handle('sms'))['sent'])->toBe(1);
});

it('gives each refusal its own SQL state, keeps the source address of a pause, and reads a blank short code as none', function () {
    $state = fn (string $sql, array $bindings): string => (function () use ($sql, $bindings): string {
        try {
            DB::transaction(fn () => DB::select($sql, $bindings));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    })();

    $seen = chsAs($this->admin, ChannelSettings::SMS_SENDER_STEP_UP, fn () => [
        $state('SELECT config.set_channel_paused(?, NULL, ?, NULL)', ['sms', CHS_REASON]),
        $state('SELECT config.set_channel_paused(?, true, ?, NULL)', ['telegram', CHS_REASON]),
        chs()->pause($this->admin, 'sms', CHS_REASON, '192.0.2.20'),
        DB::scalar("SELECT host(source_ip) FROM audit.events WHERE action = 'config.channel_paused' ORDER BY id DESC LIMIT 1"),
        chs()->setSmsSender($this->admin, 'HarariGMS', '   ', CHS_REASON),
        (array) DB::selectOne("SELECT sms_sender_id, sms_short_code FROM config.channel_settings WHERE channel = 'sms'"),
    ]);

    expect($seen[0])->toBe('22023')
        ->and($seen[1])->toBe('P0002')
        ->and($seen[2])->toBeTrue()
        ->and($seen[3])->toBe('192.0.2.20')
        ->and($seen[4])->toBeTrue()
        ->and($seen[5])->toBe(['sms_sender_id' => 'HarariGMS', 'sms_short_code' => null]);
});
