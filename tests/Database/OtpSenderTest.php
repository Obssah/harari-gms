<?php

use App\Actions\Citizen\PhoneSignIn;
use App\Actions\Messaging\SendOtpCodes;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Sending the phone OTP codes, part b (issue #372; notifications.md §5.3,
| §9; TM-3.5; Q145, Q146). The citizen site asks as gms_citizen; the sender
| sends as gms_worker with a fake gateway. Synthetic numbers only; every
| test is rolled back.
*/

const OTS_PHONE = '+251911000201';
const OTS_OTHER = '+251911000202';

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    app()->forgetInstance(NoticeGateways::class);

    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as $role ('owner' for none) in a savepoint, then goes back to gms_citizen. */
function otsAs(string $role, Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return DB::transaction(function () use ($role, $callback): mixed {
            if ($role !== 'owner') {
                DB::statement("SET LOCAL ROLE {$role}");
            }

            return $callback();
        });
    } finally {
        DB::statement('RESET ROLE');
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

function otsStart(string $phone = OTS_PHONE, string $locale = 'en'): string
{
    return app(PhoneSignIn::class)->start($phone, $locale);
}

function otsRow(string $challenge): object
{
    return otsAs('owner', fn (): object => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
}

/** The code, opened before it is sent, as the sender would. */
function otsCode(string $challenge): string
{
    $row = otsRow($challenge);

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
}

/** @return array{claimed: int, sent: int, failed: int, skipped: int} */
function otsSend(int $limit = 50): array
{
    return otsAs('gms_worker', fn (): array => app(SendOtpCodes::class)->handle($limit));
}

function otsGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('sms');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

/** @return list<string> the audit actions about the challenge, oldest first */
function otsAudit(string $challenge): array
{
    return otsAs('owner', fn (): array => array_column(
        DB::select('SELECT action FROM audit.events WHERE subject = ? ORDER BY id', ['identity.otp_challenges:'.$challenge]),
        'action',
    ));
}

/** Moves a challenge back by $interval, past the guard (rolled back with the test). */
function otsBackdate(string $challenge, string $interval): void
{
    otsAs('owner', function () use ($challenge, $interval) {
        DB::statement('ALTER TABLE identity.otp_challenges DISABLE TRIGGER guard_otp_challenge');
        DB::update('UPDATE identity.otp_challenges SET requested_at = requested_at - ?::interval WHERE id = ?', [$interval, $challenge]);
        DB::statement('ALTER TABLE identity.otp_challenges ENABLE TRIGGER guard_otp_challenge');
    });
}

it('sends the code once, to the number, then forgets both; the code still signs in', function () {
    $challenge = otsStart();
    $code = otsCode($challenge);

    expect(otsSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0]);

    $sent = otsGateway()->sent;
    $row = otsRow($challenge);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe(OTS_PHONE)
        ->and($sent[0]->discreet)->toBeFalse()
        ->and($sent[0]->reference)->not->toBe($challenge)
        ->and($sent[0]->text)->toBe("Harari GMS code: {$code}. It expires in 5 minutes. Never share it.")
        ->and($row->sent_at)->not->toBeNull()
        ->and([$row->wrapped_dek, $row->phone_enc, $row->code_enc, $row->claimed_at, $row->given_up_at])->toBe([null, null, null, null, null])
        ->and($row->phone_p2)->not->toBeNull()
        ->and(otsAudit($challenge))->toBe(['otp.requested', 'otp.sent'])
        ->and(otsSend())->toBe(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and(app(PhoneSignIn::class)->verify($challenge, $code))->toBeInstanceOf(AccountSession::class);
});

it('sends the code in the language it was asked in', function () {
    $challenge = otsStart(OTS_PHONE, 'am');
    $code = otsCode($challenge);
    otsSend();

    expect(otsGateway()->sent[0]->text)->toBe("የሐረሪ GMS ኮድ፦ {$code}። በ5 ደቂቃ ውስጥ ጊዜው ያልፋል። ለማንም አያጋሩት።");
});

it('gives a code up when the send fails, and the code then ends', function () {
    $refused = otsStart();
    $broken = otsStart(OTS_OTHER);
    $code = otsCode($refused);
    otsGateway()->answers = [DeliveryResult::failed('rejected'), new RuntimeException('down')];

    expect(otsSend())->toBe(['claimed' => 2, 'sent' => 0, 'failed' => 2, 'skipped' => 0]);

    foreach ([$refused, $broken] as $challenge) {
        $row = otsRow($challenge);
        expect($row->given_up_at)->not->toBeNull()
            ->and([$row->sent_at, $row->phone_p2, $row->wrapped_dek, $row->phone_enc, $row->code_enc])->toBe([null, null, null, null, null])
            ->and(otsAudit($challenge))->toBe(['otp.requested', 'otp.given_up']);
    }
    expect(fn () => app(PhoneSignIn::class)->verify($refused, $code))->toThrow(OtpCodeEnded::class)
        ->and(otsSend()['claimed'])->toBe(0);
});

it('claims only live codes: not past 5 minutes, not used, not spent', function () {
    $old = otsStart();
    otsBackdate($old, '5 minutes 1 second');
    $used = otsStart(OTS_OTHER);
    app(PhoneSignIn::class)->verify($used, otsCode($used));
    $spent = otsStart(OTS_OTHER);
    $wrong = sprintf('%06d', ((int) otsCode($spent) + 1) % 1_000_000);
    foreach (range(1, 5) as $try) {
        app(PhoneSignIn::class)->verify($spent, $wrong);
    }

    expect(otsSend())->toBe(['claimed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and(otsGateway()->sent)->toBe([]);
});

it('takes back a claim left for a minute, and claims the oldest first up to the limit', function () {
    $first = otsStart();
    $second = otsStart(OTS_OTHER);
    otsBackdate($first, '1 minute');

    $claimed = otsAs('gms_worker', fn (): array => DB::select('SELECT id FROM messaging.claim_otp_codes(1)'));
    expect(array_column($claimed, 'id'))->toBe([$first])
        ->and(otsSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0])
        ->and(otsRow($second)->sent_at)->not->toBeNull();

    otsAs('owner', fn () => DB::update("UPDATE identity.otp_challenges SET claimed_at = clock_timestamp() - interval '61 seconds' WHERE id = ?", [$first]));
    expect(otsSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0])
        ->and(otsRow($first)->sent_at)->not->toBeNull();
});

it('records only a code still claimed, so one used meanwhile is skipped', function () {
    $challenge = otsStart();
    otsAs('gms_worker', fn () => DB::select('SELECT id FROM messaging.claim_otp_codes(10)'));
    app(PhoneSignIn::class)->verify($challenge, otsCode($challenge));

    $record = fn (bool $sent) => otsAs('gms_worker', fn () => DB::scalar('SELECT messaging.record_otp_code(?::uuid, ?)', [$challenge, $sent]));
    $unclaimed = otsStart(OTS_OTHER);

    expect(fn () => $record(true))->toThrow(QueryException::class, 'not claimed')
        ->and(fn () => otsAs('gms_worker', fn () => DB::scalar('SELECT messaging.record_otp_code(?::uuid, false)', [$unclaimed])))->toThrow(QueryException::class, 'not claimed')
        ->and(fn () => otsAs('gms_worker', fn () => DB::scalar("SELECT messaging.record_otp_code('01939a5e-0000-7000-8000-000000000000', true)")))->toThrow(QueryException::class, 'not claimed');
});

it('waits while SMS is paused or has no gateway, and claims nothing', function () {
    $challenge = otsStart();
    $admin = otsAs('owner', fn (): string => test()->staff('Admin Ots'));
    $pause = fn (bool $paused) => otsAs('owner', fn () => DB::update(
        "UPDATE config.channel_settings SET paused = ?, changed_by = ?, changed_at = now() WHERE channel = 'sms'",
        [$paused, $admin],
    ));

    $pause(true);
    expect(fn () => otsSend())->toThrow(ChannelPaused::class);
    $pause(false);

    config(['gms.notice_gateways' => ['sms' => null, 'email' => 'fake']]);
    app()->forgetInstance(NoticeGateways::class);
    expect(fn () => otsSend())->toThrow(GatewayNotConfigured::class)
        ->and(otsRow($challenge)->claimed_at)->toBeNull();
});

it('sends from the command when SMS is enabled, and only then', function () {
    otsStart();

    otsStart(OTS_OTHER);
    otsAs('gms_worker', fn () => $this->artisan('gms:otp-send --limit=1')
        ->expectsOutput('sms: claimed 1, sent 1, failed 0, skipped 0.')
        ->assertSuccessful()
        ->run());
    otsStart();
    otsAs('gms_worker', fn () => $this->artisan('gms:otp-send')
        ->expectsOutput('sms: claimed 2, sent 2, failed 0, skipped 0.')
        ->assertSuccessful()
        ->run());

    config(['gms.notice_channels' => ['email']]);
    otsStart('+251911000203');
    otsAs('gms_worker', fn () => $this->artisan('gms:otp-send')
        ->expectsOutput('SMS is not enabled here; no codes are sent.')
        ->assertSuccessful()
        ->run());
    expect(otsGateway()->sent)->toHaveCount(3);
});

it('tidies from the command on the worker', function () {
    otsAs('gms_worker', fn () => $this->artisan('gms:otp-tidy')
        ->expectsOutput('Deleted 0 codes older than 2 days.')
        ->assertSuccessful()
        ->run());
});

it('lets only the sender claim and record codes', function () {
    foreach (['gms_citizen', 'gms_staff'] as $role) {
        expect(fn () => otsAs($role, fn () => DB::select('SELECT * FROM messaging.claim_otp_codes(1)')))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => otsAs($role, fn () => DB::select("SELECT messaging.record_otp_code('01939a5e-0000-7000-8000-000000000000', true)")))->toThrow(QueryException::class, 'permission denied');
    }
});

it('lets D08 hold the OTP text, with :code only', function () {
    expect(otsAs('owner', fn () => DB::scalar("SELECT config.message_template_variables('citizen.otp')::text")))->toBe('{code}')
        ->and(otsAs('owner', fn () => DB::scalar("SELECT config.message_template_variables('citizen.receipt_copy')::text")))->toBe('{receipt}');
});

it('alerts administrators once the day\'s budget of codes is spent', function () {
    $at = '2027-07-02 10:00:00+03';
    [$admin, $clerk] = otsAs('owner', function (): array {
        $granter = test()->staff('Granter Ots');
        $approver = test()->staff('Approver Ots');
        $ids = [];
        foreach (['administrator' => 'Admin Ots', 'case_officer' => 'Officer Ots'] as $role => $name) {
            $id = test()->staff($name);
            DB::insert(
                "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
                [$id, $role, $granter, $approver],
            );
            $ids[] = $id;
        }

        return $ids;
    });
    $codes = fn (int $count, string $from) => otsAs('owner', fn () => DB::insert(
        "INSERT INTO identity.otp_challenges (id, phone_lookup, locale, code_hash, requested_at)
         SELECT gen_random_uuid(), 'hmac:ots-' || n, 'en', 'hmac:synthetic', ?::timestamptz + make_interval(secs => n)
         FROM generate_series(1, ?) AS n",
        [$from, $count],
    ));
    $alerts = fn (string $staff) => otsAs('owner', function () use ($staff, $at): array {
        DB::select("SELECT set_config('app.staff_id', ?, true), set_config('TimeZone', 'Africa/Addis_Ababa', true)", [$staff]);

        return array_map(
            fn (object $r): string => "{$r->kind} {$r->channel} {$r->tries} @ {$r->at}",
            DB::select("SELECT kind, channel, tries, at::text AS at FROM messaging.staff_system_alerts_at(?::timestamptz) WHERE kind = 'otp_budget_spent'", [$at]),
        );
    });

    // Yesterday's codes do not count; nor do those after the time asked.
    $codes(5, '2027-07-01 23:00:00+03');
    $codes(1999, '2027-07-02 08:00:00+03');
    expect($alerts($admin))->toBe([]);

    $codes(1, '2027-07-02 09:30:00+03');
    $codes(1, '2027-07-02 09:45:00+03');
    $codes(1, '2027-07-02 10:30:00+03');
    expect($alerts($admin))->toBe(['otp_budget_spent sms 2001 @ 2027-07-02 09:30:01+03'])
        ->and($alerts($clerk))->toBe([]);
});

it('ignores quiet hours: a code goes at once, never through the outbox, and no step reads the local hour', function () {
    // Quiet hours (notifications.md §10 rule 7) live in messaging.notice_time,
    // which only the outbox uses. This test passes at any hour; run at night,
    // it also shows the code going while an SMS notice would wait for 07:00.
    $outbox = fn (): int => otsAs('owner', fn (): int => (int) DB::scalar('SELECT count(*) FROM messaging.notification_outbox'));
    $before = $outbox();

    otsStart();

    expect($outbox())->toBe($before)
        ->and(otsSend())->toBe(['claimed' => 1, 'sent' => 1, 'failed' => 0, 'skipped' => 0])
        ->and(otsGateway()->sent)->toHaveCount(1);

    $steps = ['citizen.start_phone_otp', 'citizen.verify_phone_otp', 'identity.guard_otp_challenge',
        'messaging.claim_otp_codes', 'messaging.record_otp_code'];
    $sources = otsAs('owner', fn (): array => DB::select(
        "SELECT n.nspname || '.' || p.proname AS name, p.prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname || '.' || p.proname = ANY (?::text[]) ORDER BY 1",
        ['{'.implode(',', $steps).'}'],
    ));
    sort($steps);

    expect(array_column($sources, 'name'))->toBe($steps);
    foreach ($sources as $source) {
        expect($source->prosrc)->not->toMatch("/notice_time|local_day|::\\s*time\\b|time\\s*'|extract\\s*\\(\\s*hour|date_part\\s*\\(\\s*'hour'/i", $source->name);
    }
});
