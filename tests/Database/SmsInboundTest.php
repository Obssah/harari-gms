<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterCase;
use App\Actions\Messaging\SendNotices;
use App\Actions\Messaging\SendSmsReplies;
use App\Actions\Sms\QueueSmsReply;
use App\Actions\Sms\ReceiveSms;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Adapters\SmsGateway\FakeSmsGateway;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Sms\InboundSms;
use App\Domain\Sms\SmsKeyword;
use App\Ports\KeyManager;
use App\Support\Messaging\InboundSmsGateway;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\SmsReplyRenderer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/*
| The SMS aggregator's webhook, part a (ADR-0036 point 2; issue #1010):
| a 404 while channel.sms_inbound is off or no gateway is set up, the
| aggregator's signature, the 24-hour replay record, and nothing of the
| body kept or logged. Part b1 (issue #1012): HELP and other text answered
| by a sealed reply that the sender sends. Part b2 (issue #1014):
| STATUS <receipt> <PIN>. Part b3 (issue #1016): STOP. Synthetic
| numbers, words, cases and receipts only.
*/

const SMS_SECRET = 'synthetic-sms-signing-secret';

function smsOn(): void
{
    DB::update(
        'UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = ?',
        [test()->staff('Administrator Sms'), CitizenFlags::SMS_INBOUND],
    );
}

function smsGateway(?string $adapter = 'fake', string $secret = SMS_SECRET, bool $production = false): void
{
    app()->instance(InboundSmsGateway::class, new InboundSmsGateway($adapter, $secret, $production));
}

/**
 * @return array{0: string, 1: array<string, string>}
 */
function smsBody(string $id = 'msg-0001', string $from = '+251900000001', string $text = 'GMS', string $secret = SMS_SECRET): array
{
    $body = (string) json_encode(['id' => $id, 'from' => $from, 'text' => $text], JSON_UNESCAPED_UNICODE);

    return [$body, ['X-Gms-Signature' => FakeSmsGateway::sign($body, $secret), 'Content-Type' => 'application/json']];
}

function smsPost(string $body, array $headers): TestResponse
{
    $server = [];
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $server['CONTENT_TYPE'] = $headers['Content-Type'] ?? 'application/json';

    return test()->call('POST', '/api/v1/sms/inbound', [], [], [], $server, $body);
}

beforeEach(function () {
    config([
        'gms.proof_of_work.mode' => 'always',
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => null],
        'gms.notice_channels' => ['sms'],
        'gms.citizen_host' => 'gms.example.et',
        'app.locale' => 'en',
    ]);
});

/** @return list<object{id: string, kind: string, locale: string, contact_enc: ?string, sent_at: ?string, given_up_at: ?string}> */
function smsReplies(): array
{
    return DB::select('SELECT id, kind, locale, contact_enc, sent_at, given_up_at FROM messaging.sms_replies ORDER BY requested_at, id');
}

/** Runs $callback as $role in a savepoint that is kept, then goes back to the test's own role. */
function smsAs(string $role, Closure $callback): mixed
{
    return DB::transaction(function () use ($role, $callback): mixed {
        DB::statement("SET LOCAL ROLE {$role}");
        try {
            return $callback();
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

/** Posts one signed message as the citizen site. */
function smsSend(string $text, string $id, string $from = '+251900000001'): void
{
    [$body, $headers] = smsBody($id, $from, $text);
    smsAs('gms_citizen', fn () => smsPost($body, $headers)->assertNoContent());
}

function smsFakeGateway(): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for('sms');
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

it('adds the flag off and unlocked, and lets the citizen site read it', function () {
    expect(DB::selectOne("SELECT enabled, locked FROM config.feature_flags WHERE key = 'channel.sms_inbound'"))
        ->toEqual((object) ['enabled' => false, 'locked' => false]);

    test()->asRole('gms_citizen', null, fn () => expect(app(CitizenFlags::class)->on(CitizenFlags::SMS_INBOUND))->toBeFalse());
    smsOn();
    test()->asRole('gms_citizen', null, fn () => expect(app(CitizenFlags::class)->on(CitizenFlags::SMS_INBOUND))->toBeTrue());
});

it('answers 404 while the flag is off, and while no gateway is set up', function () {
    [$body, $headers] = smsBody();

    smsGateway();
    test()->asRole('gms_citizen', null, fn () => smsPost($body, $headers)->assertNotFound());

    smsOn();
    foreach ([[null, SMS_SECRET, false], ['fake', '', false], ['fake', SMS_SECRET, true], ['acme', SMS_SECRET, false]] as [$adapter, $secret, $production]) {
        smsGateway($adapter, $secret, $production);
        test()->asRole('gms_citizen', null, fn () => smsPost($body, $headers)->assertNotFound());
    }
});

it('takes a signed message once, with no proof-of-work, session or cookie, and acknowledges a replay', function () {
    smsOn();
    smsGateway();
    [$body, $headers] = smsBody();

    test()->asRole('gms_citizen', null, function () use ($body, $headers) {
        $first = smsPost($body, $headers)->assertNoContent();
        expect($first->headers->getCookies())->toBe([]);
        smsPost($body, $headers)->assertNoContent();
    });

    $receive = app(ReceiveSms::class);
    expect($receive->handle('fake', new InboundSms('msg-0001', '+251900000001', 'GMS')))->toBeFalse()
        ->and($receive->handle('fake', new InboundSms('msg-0002', '+251900000001', 'GMS')))->toBeTrue()
        // Another aggregator's message with the same id is another message.
        ->and($receive->handle('other', new InboundSms('msg-0001', '+251900000001', 'GMS')))->toBeTrue();
});

it('keeps only a keyed hash of the message id, for 24 hours', function () {
    smsOn();
    smsGateway();
    [$body, $headers] = smsBody('msg-hash-01', '+251900000002', 'STATUS ABCD');
    $key = 'sms-inbound:seen:'.app(KeyManager::class)->hmac('sms-inbound', "fake\nmsg-hash-01");

    test()->asRole('gms_citizen', null, fn () => smsPost($body, $headers)->assertNoContent());

    expect(Cache::has($key))->toBeTrue()
        ->and($key)->not->toContain('msg-hash-01')
        ->and(ReceiveSms::REPLAY_SECONDS)->toBe(86400);

    $this->travel(ReceiveSms::REPLAY_SECONDS + 1)->seconds();
    expect(Cache::has($key))->toBeFalse();
});

it('refuses a missing or wrong signature with 401, and a signed body that is not a message with 400', function () {
    smsOn();
    smsGateway();
    [$body, $headers] = smsBody();

    test()->asRole('gms_citizen', null, function () use ($body, $headers) {
        smsPost($body, ['Content-Type' => 'application/json'])->assertStatus(401);
        smsPost($body, [...$headers, 'X-Gms-Signature' => FakeSmsGateway::sign($body, 'another-secret')])->assertStatus(401);
        smsPost($body.' ', $headers)->assertStatus(401);

        foreach (['not json', '[]', '{"id":"a b","from":"+251900000001","text":"GMS"}', '{"id":"m1","from":"not a number","text":"GMS"}', '{"id":"m1","from":"+251900000001"}'] as $bad) {
            smsPost($bad, ['X-Gms-Signature' => FakeSmsGateway::sign($bad, SMS_SECRET), 'Content-Type' => 'application/json'])->assertStatus(400);
        }
    });
});

it('refuses a body over the limit unread with 413', function () {
    smsOn();
    smsGateway();
    config(['gms.sms_inbound.max_body_bytes' => 200]);
    [$body, $headers] = smsBody(text: str_repeat('ሀ', 100));

    test()->asRole('gms_citizen', null, fn () => smsPost($body, $headers)->assertStatus(413));
});

it('writes nothing of the body to the log and repeats none of it in an answer', function () {
    smsOn();
    smsGateway();
    [$body, $headers] = smsBody('msg-log-01', '+251900000003', 'ቅሬታ synthetic complaint');
    Log::spy();

    test()->asRole('gms_citizen', null, function () use ($body, $headers) {
        foreach ([smsPost($body, $headers), smsPost($body, ['Content-Type' => 'application/json'])] as $response) {
            expect((string) $response->getContent())->toBe('');
        }
    });

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('debug');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
    expect(print_r(new InboundSms('msg-log-01', '+251900000003', 'ቅሬታ'), true))->not->toContain('251900000003')
        ->not->toContain('ቅሬታ');
});

/*
| Part b1 (issue #1012; Q288, Q289): keywords, the help reply, sealed
| replies and the per-number limits.
*/

it('reads the first word as a keyword, without regard to case or spaces', function () {
    expect(SmsKeyword::of('help'))->toBe(SmsKeyword::Help)
        ->and(SmsKeyword::of("  Status  ABCD 1234\n"))->toBe(SmsKeyword::Status)
        ->and(SmsKeyword::of('gms'))->toBe(SmsKeyword::Gms)
        ->and(SmsKeyword::of('Stop'))->toBe(SmsKeyword::Stop)
        ->and(SmsKeyword::of('CALL me'))->toBe(SmsKeyword::Call)
        ->and(SmsKeyword::of('helpme'))->toBeNull()
        ->and(SmsKeyword::of(''))->toBeNull()
        ->and(SmsKeyword::of('ቅሬታ'))->toBeNull();
});

it('answers HELP with a sealed reply in the default language, and other text at most once a day', function () {
    smsOn();
    smsGateway();

    smsSend('HELP', 'b1-1');
    smsSend('hello there', 'b1-2');
    smsSend('CALL me', 'b1-3');
    smsSend('help', 'b1-4');
    smsSend('HELP', 'b1-4'); // a replay
    smsSend('hello', 'b1-5', '+251900000009');

    $rows = smsReplies();
    expect($rows)->toHaveCount(4)
        ->and(array_unique(array_column($rows, 'kind')))->toBe(['help'])
        ->and(array_unique(array_column($rows, 'locale')))->toBe(['en']);
    foreach ($rows as $row) {
        expect($row->contact_enc)->toStartWith('v1.')->not->toContain('251900000');
    }
});

it('sends at most 10 replies a day to one number, and again the next day', function () {
    smsOn();
    smsGateway();

    foreach (range(1, 12) as $i) {
        smsSend('HELP', "b1-limit-{$i}");
    }
    expect(smsReplies())->toHaveCount(ReceiveSms::REPLIES_PER_DAY);

    $this->travel(ReceiveSms::REPLAY_SECONDS + 1)->seconds();
    smsSend('HELP', 'b1-limit-next');
    expect(smsReplies())->toHaveCount(ReceiveSms::REPLIES_PER_DAY + 1);
});

it('queues no reply while the flag is off, and lets only the citizen site queue one', function () {
    expect(fn () => DB::transaction(fn () => app(QueueSmsReply::class)->handle(QueueSmsReply::HELP, '+251900000001')))
        ->toThrow(QueryException::class, 'not taken now');

    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'citizen.queue_sms_reply(text, text, text, text, text)'))->toBe($role === 'gms_citizen', $role)
            ->and($can($role, 'citizen.sms_case_discreet(uuid, text)'))->toBe($role === 'gms_citizen', $role)
            ->and($can($role, 'messaging.claim_sms_replies(integer)'))->toBe($role === 'gms_worker', $role)
            ->and($can($role, 'messaging.record_sms_reply(uuid, boolean)'))->toBe($role === 'gms_worker', $role)
            ->and((bool) DB::scalar("SELECT has_table_privilege(?, 'messaging.sms_replies', 'SELECT, INSERT, UPDATE, DELETE')", [$role]))->toBeFalse($role);
    }
});

it('sends a reply from the sender, opening the number only there, and wipes it', function () {
    smsOn();
    smsGateway();
    smsSend('HELP', 'b1-send', '+251900000004');

    $result = smsAs('gms_worker', fn () => app(SendSmsReplies::class)->handle());
    $sent = smsFakeGateway()->sent;

    expect($result)->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe('+251900000004')
        ->and($sent[0]->text)->toContain('gms.example.et')
        ->and(smsReplies()[0]->contact_enc)->toBeNull()
        ->and(smsReplies()[0]->sent_at)->not->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'sms_reply.sent' AND case_id IS NULL"))->toBe(1);
});

it('retries a failed reply twice, then gives it up; and gives up a reply older than an hour', function () {
    smsOn();
    smsGateway();
    smsSend('HELP', 'b1-fail');
    smsFakeGateway()->answers = [new RuntimeException('down'), new RuntimeException('down'), new RuntimeException('down')];

    $send = fn () => smsAs('gms_worker', fn () => app(SendSmsReplies::class)->handle());
    // The database's own clock does not travel: the retry is made due here.
    $due = fn () => DB::update("UPDATE messaging.sms_replies SET available_at = clock_timestamp() - interval '1 second' WHERE sent_at IS NULL AND given_up_at IS NULL");
    expect($send()['retried'])->toBe(1);
    $due();
    expect($send()['retried'])->toBe(1);
    $due();
    expect($send()['failed'])->toBe(1)
        ->and(smsReplies()[0]->given_up_at)->not->toBeNull()
        ->and(smsReplies()[0]->contact_enc)->toBeNull();

    smsSend('HELP', 'b1-old');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE messaging.sms_replies SET requested_at = clock_timestamp() - interval '61 minutes' WHERE sent_at IS NULL AND given_up_at IS NULL");
    DB::statement('SET LOCAL session_replication_role = DEFAULT');
    expect($send()['claimed'])->toBe(0)
        ->and(smsReplies()[1]->given_up_at)->not->toBeNull();
});

it('leaves the replies waiting while an administrator has paused SMS', function () {
    smsOn();
    smsGateway();
    smsSend('HELP', 'b1-pause');
    DB::update("UPDATE config.channel_settings SET paused = true, changed_by = ?, changed_at = now() WHERE channel = 'sms'", [test()->staff('Administrator Sms Pause')]);

    expect(fn () => smsAs('gms_worker', fn () => app(SendSmsReplies::class)->handle()))->toThrow(ChannelPaused::class)
        ->and(smsReplies()[0]->contact_enc)->not->toBeNull();
});

it('keeps each help reply within one text message', function () {
    $renderer = app(SmsReplyRenderer::class);
    config(['gms.citizen_host' => 'gms.harari.gov.et']);

    foreach ([['en', '6060'], ['am', '6060'], ['en', null], ['am', null]] as [$locale, $hotline]) {
        $text = $renderer->render(QueueSmsReply::HELP, $locale, $hotline);
        $limit = preg_match('/\p{Ethiopic}/u', $text) === 1 ? 67 : 160;
        expect(mb_strlen($text))->toBeLessThanOrEqual($limit, $locale)
            ->and($text)->toContain('gms.harari.gov.et');
    }
});

/** A receipt holding $caseIds, with PIN 492107; returns the receipt as printed. */
function smsReceipt(string ...$caseIds): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    foreach ($caseIds as $caseId) {
        DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);
    }

    return $code->display();
}

/** @return list<string> the kinds of the queued replies */
function smsKinds(): array
{
    return array_column(smsReplies(), 'kind');
}

it('answers STATUS with the public stage only, sealed with the number, and wipes both once sent', function () {
    smsOn();
    smsGateway();
    $case = test()->case('HR-2026-SMS01', null);
    $receipt = smsReceipt($case);

    smsSend("status {$receipt} 492107", 'b2-1', '+251900000021');

    $row = DB::selectOne('SELECT kind, contact_enc, detail_enc FROM messaging.sms_replies');
    expect($row->kind)->toBe(QueueSmsReply::STATUS)
        ->and($row->detail_enc)->toStartWith('v1.')->not->toContain('received');

    smsAs('gms_worker', fn () => app(SendSmsReplies::class)->handle());
    $sent = smsFakeGateway()->sent;
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe('+251900000021')
        ->and($sent[0]->text)->toStartWith('Harari GMS: your grievance: Received. Decision expected by ')
        ->and($sent[0]->text)->toEndWith(' EC. Details at gms.example.et')
        ->and($sent[0]->text)->not->toContain('HR-2026-SMS01')
        ->and(DB::selectOne('SELECT contact_enc, detail_enc FROM messaging.sms_replies'))
        ->toEqual((object) ['contact_enc' => null, 'detail_enc' => null]);
});

it('takes the receipt with spaces or dashes, and refuses a wrong PIN or a short message alike', function () {
    smsOn();
    smsGateway();
    $receipt = smsReceipt(test()->case('HR-2026-SMS02', null));

    smsSend('STATUS '.str_replace('-', ' ', $receipt).' 492107', 'b2-2a');
    smsSend("STATUS {$receipt} 000000", 'b2-2b');
    smsSend('STATUS 492107', 'b2-2c');
    smsSend('STATUS', 'b2-2d');

    expect(smsKinds())->toBe([QueueSmsReply::STATUS, QueueSmsReply::STATUS_REFUSED, QueueSmsReply::STATUS_REFUSED, QueueSmsReply::STATUS_REFUSED]);
});

it('counts each try against the receipt and shares its lockout with the website', function () {
    smsOn();
    smsGateway();
    $receipt = smsReceipt(test()->case('HR-2026-SMS03', null));

    foreach (range(1, 5) as $i) {
        smsSend("STATUS {$receipt} 00000{$i}", "b2-3-{$i}");
    }
    smsSend("STATUS {$receipt} 492107", 'b2-3-right', '+251900000033');

    expect(smsKinds())->toBe([
        ...array_fill(0, 4, QueueSmsReply::STATUS_REFUSED),
        QueueSmsReply::STATUS_LOCKED,
        QueueSmsReply::STATUS_LOCKED,
    ])->and(app(OpenReceipt::class)->handle($receipt, '492107')->outcome)->toBe(ReceiptOutcome::Locked);
});

it('gives a case in discreet mode the same reply as a wrong PIN', function () {
    smsOn();
    smsGateway();
    $receipt = smsReceipt(test()->case('HR-2026-SMS04', null, 'sensitive'));

    smsSend("STATUS {$receipt} 492107", 'b2-4');

    expect(smsKinds())->toBe([QueueSmsReply::STATUS_REFUSED])
        ->and(DB::scalar('SELECT detail_enc FROM messaging.sms_replies'))->toBeNull();
});

it('points a receipt that opens more than one case to the website', function () {
    smsOn();
    smsGateway();
    $receipt = smsReceipt(test()->case('HR-2026-SMS05', null), test()->case('HR-2026-SMS06', null));

    smsSend("STATUS {$receipt} 492107", 'b2-5');

    expect(smsKinds())->toBe([QueueSmsReply::STATUS_MANY]);
});

it('does not try the receipt once the number has had its replies for the day', function () {
    smsOn();
    smsGateway();
    $receipt = smsReceipt(test()->case('HR-2026-SMS07', null));

    foreach (range(1, ReceiveSms::REPLIES_PER_DAY) as $i) {
        smsSend('HELP', "b2-6-{$i}");
    }
    foreach (range(1, 6) as $i) {
        smsSend("STATUS {$receipt} 00000{$i}", "b2-6-status-{$i}");
    }

    expect(smsKinds())->toBe(array_fill(0, ReceiveSms::REPLIES_PER_DAY, QueueSmsReply::HELP))
        ->and(app(OpenReceipt::class)->handle($receipt, '492107')->outcome)->toBe(ReceiptOutcome::Opened);
});

it('keeps each status reply within one text message, with the expected date in the leading calendar', function () {
    $renderer = app(SmsReplyRenderer::class);
    config(['gms.citizen_host' => 'gms.harari.gov.et']);
    $detail = ['stage' => 'being_looked_into', 'expected_by' => '2026-12-31'];

    foreach (['en', 'am'] as $locale) {
        $texts = [
            $renderer->render(QueueSmsReply::STATUS, $locale, null, $detail),
            $renderer->render(QueueSmsReply::STATUS, $locale, null, ['stage' => 'initial_review', 'expected_by' => null]),
            $renderer->render(QueueSmsReply::STATUS_REFUSED, $locale, null),
            $renderer->render(QueueSmsReply::STATUS_LOCKED, $locale, null),
            $renderer->render(QueueSmsReply::STATUS_MANY, $locale, null),
        ];
        foreach ($texts as $text) {
            $limit = preg_match('/\p{Ethiopic}/u', $text) === 1 ? 67 : 160;
            expect(mb_strlen($text))->toBeLessThanOrEqual($limit, "{$locale}: {$text}");
        }
    }

    expect($renderer->render(QueueSmsReply::STATUS, 'en', null, $detail))
        ->toBe('Harari GMS: your grievance: Being looked into. Decision expected by Tahsas 22, 2019 EC. Details at gms.harari.gov.et')
        ->and(fn () => $renderer->render(QueueSmsReply::STATUS, 'en', null, ['stage' => 'Bad stage']))->toThrow(InvalidArgumentException::class);
});

/** A confidential case whose sealed contact is $phone, with SMS chosen for its notices; returns the case. */
function smsNoticeCase(string $phone): string
{
    $case = app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'en', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en'),
        '492107',
        new ConfidentialIdentity(name: 'Synthetic Filer', contactChannel: 'sms', contact: $phone),
    )->caseId;
    DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, updated_at) VALUES (?, '{sms}', clock_timestamp() - interval '1 minute')", [$case]);

    return $case;
}

/** A due SMS notice about $case. */
function smsNotice(string $case): string
{
    return (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
         SELECT c.id, 'sms', 'citizen.notice.generic', c.locale, '{t3}', t.at, t.at FROM cases.cases c, (SELECT clock_timestamp() AS at) t WHERE c.id = ? RETURNING id",
        [$case],
    );
}

it('puts a number that sends STOP on the stop list as a keyed hash only, and confirms once', function () {
    smsOn();
    smsGateway();

    smsSend('STOP', 'b3-1', '+251911000301');
    smsSend('stop please', 'b3-2', '0911000301');

    $stops = DB::select('SELECT number_hash FROM messaging.sms_stops');
    expect($stops)->toHaveCount(1)
        ->and($stops[0]->number_hash)->not->toContain('911000301')
        ->and(smsKinds())->toBe([QueueSmsReply::STOPPED, QueueSmsReply::STOPPED])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'sms.stopped' AND case_id IS NULL AND data = '{}'::jsonb"))->toBe(2);

    smsSend('STOP', 'b3-3', '+442079460000'); // not a number any case can have
    expect(DB::scalar('SELECT count(*) FROM messaging.sms_stops'))->toBe(1);
});

it('sends no SMS notice to a number that stopped, takes SMS off the case, and the case goes on', function () {
    smsOn();
    smsGateway();
    $stopped = smsNoticeCase('0911 000 302');
    $other = smsNoticeCase('0911 000 303');
    smsSend('STOP', 'b3-4', '+251911000302');
    $notices = [smsNotice($stopped), smsNotice($other)];

    $result = smsAs('gms_worker', fn () => app(SendNotices::class)->handle('sms'));
    $sent = smsFakeGateway()->sent;

    expect($result['sent'])->toBe(1)
        ->and(array_column($sent, 'to'))->toBe(['+251911000303'])
        ->and(DB::scalar('SELECT channels::text FROM messaging.notice_preferences WHERE case_id = ?', [$stopped]))->toBe('{}')
        ->and(DB::scalar('SELECT channels::text FROM messaging.notice_preferences WHERE case_id = ?', [$other]))->toBe('{sms}')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'notice.sms_stopped' AND case_id = ?", [$stopped]))->toBe(1);

    // The database's own clock does not travel: the retry is made due here.
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE messaging.notification_outbox SET created_at = created_at - interval '1 minute', available_at = clock_timestamp() - interval '1 second' WHERE id = ?", [$notices[0]]);
    DB::statement('SET LOCAL session_replication_role = DEFAULT');
    smsAs('gms_worker', fn () => app(SendNotices::class)->handle('sms'));
    expect(DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$notices[0]]))->toBe('cancelled')
        ->and(smsFakeGateway()->sent)->toHaveCount(1);
});

it('sends again once the citizen chooses SMS after the stop', function () {
    smsOn();
    smsGateway();
    $case = smsNoticeCase('0911 000 304');
    smsSend('STOP', 'b3-5', '+251911000304');
    DB::update("UPDATE messaging.notice_preferences SET channels = '{sms}', updated_at = clock_timestamp() + interval '1 second' WHERE case_id = ?", [$case]);
    smsNotice($case);

    expect(smsAs('gms_worker', fn () => app(SendNotices::class)->handle('sms'))['sent'])->toBe(1)
        ->and(smsFakeGateway()->sent[0]->to)->toBe('+251911000304');
});

it('takes no STOP while the flag is off, and lets only the citizen site stop and the sender apply it', function () {
    expect(fn () => DB::transaction(fn () => DB::select('SELECT citizen.stop_sms(?)', [str_repeat('a', 40)])))
        ->toThrow(QueryException::class, 'not taken now');

    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        expect($can($role, 'citizen.stop_sms(text)'))->toBe($role === 'gms_citizen', $role)
            ->and($can($role, 'messaging.apply_sms_stop(uuid, text)'))->toBe($role === 'gms_worker', $role)
            ->and((bool) DB::scalar("SELECT has_table_privilege(?, 'messaging.sms_stops', 'SELECT, INSERT, UPDATE, DELETE')", [$role]))->toBeFalse($role);
    }
});

it('keeps the STOP confirmation within one text message', function () {
    $renderer = app(SmsReplyRenderer::class);
    config(['gms.citizen_host' => 'gms.harari.gov.et']);

    foreach (['en', 'am'] as $locale) {
        $text = $renderer->render(QueueSmsReply::STOPPED, $locale, null);
        $limit = preg_match('/\p{Ethiopic}/u', $text) === 1 ? 67 : 160;
        expect(mb_strlen($text))->toBeLessThanOrEqual($limit, $locale)
            ->and($text)->toContain('gms.harari.gov.et');
    }
});
