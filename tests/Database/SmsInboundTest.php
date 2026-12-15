<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterCase;
use App\Actions\Messaging\LintNoticeTemplates;
use App\Actions\Messaging\SendNotices;
use App\Actions\Messaging\SendSmsReplies;
use App\Actions\Sms\FileBySms;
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
use App\Support\Crypto\VaultCipher;
use App\Support\Messaging\InboundSmsGateway;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\SmsReplyRenderer;
use App\Support\Messaging\TemplateLinter;
use App\Support\Messaging\TemplateTexts;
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
| STATUS <receipt> <PIN>. Part b3 (issue #1016): STOP. Part c1 (issue
| #1018): GMS, the language, then the complaint, filed as confidential
| with the receipt and PIN sent back sealed. Part c2 (issue #1020): CALL
| puts a call-back in the desk's queue with the number sealed. Part d1
| (issue #1022): each reply is a D08 template. Part d2 (issue #1024):
| each language's keyword aliases. Synthetic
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
    smsSend('thanks', 'b1-3'); // other text again: not answered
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

/** The HMAC of a number, as the counters and the filing are keyed. */
function smsNumberKey(string $number): string
{
    return app(KeyManager::class)->hmac('sms-inbound', "number\n".$number);
}

/** Sends the queued replies as the sender; returns the texts sent. */
function smsSendReplies(): array
{
    smsAs('gms_worker', fn () => app(SendSmsReplies::class)->handle());

    return array_map(fn (object $m): string => $m->text, smsFakeGateway()->sent);
}

it('files a complaint by text in the language chosen, confidential on channel sms with the number sealed', function () {
    smsOn();
    smsGateway();
    smsSend('gms', 'c1-1', '+251900000031');
    smsSend(' 3 ', 'c1-2', '+251900000031');
    smsSend('The water point in kebele 01 has been dry for a month.', 'c1-3', '+251900000031');

    expect(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::FILED])
        ->and(array_column(smsReplies(), 'locale'))->toBe(['en', 'am', 'am']);

    $case = DB::selectOne('SELECT id, channel, identity_mode, filed_by, locale, description, description_language, category_id, woreda_id FROM cases.cases');
    expect($case)->toMatchArray([
        'channel' => 'sms', 'identity_mode' => 'confidential', 'filed_by' => 'self', 'locale' => 'am',
        'description' => 'The water point in kebele 01 has been dry for a month.', 'description_language' => 'am',
        'category_id' => null, 'woreda_id' => null,
    ]);
    $contact = DB::selectOne('SELECT channel, contact_enc FROM identity.vault_contacts WHERE case_id = ?', [$case->id]);
    expect($contact->channel)->toBe('sms')
        ->and($contact->contact_enc)->toStartWith('v1.')->not->toContain('900000031')
        ->and(DB::scalar("SELECT count(*) FROM messaging.sms_replies WHERE detail_enc ~ '[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}'"))->toBe(0);

    $texts = smsSendReplies();
    expect($texts)->toHaveCount(3)
        ->and($texts[0])->toBe('Harari GMS, your language? '.SmsReplyRenderer::menu())
        ->and(smsFakeGateway()->sent[2]->to)->toBe('+251900000031')
        ->and(preg_match('/ደረሰኝ ([0-9A-Z*~$=-]+) ፒን ([0-9]{6})/u', $texts[2], $m))->toBe(1)
        ->and(DB::selectOne('SELECT contact_enc, detail_enc FROM messaging.sms_replies WHERE kind = ?', [QueueSmsReply::FILED]))
        ->toEqual((object) ['contact_enc' => null, 'detail_enc' => null]);

    $opened = test()->asRole('gms_citizen', null, fn () => app(OpenReceipt::class)->handle($m[1], $m[2]));
    expect($opened->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($opened->proofs))->toBe([$case->id]);
});

it('keeps only the step and the language of a filing, for 30 minutes between steps', function () {
    smsOn();
    smsGateway();
    $key = 'sms-inbound:filing:'.smsNumberKey('+251900000032');

    smsSend('GMS', 'c1-open-1', '+251900000032');
    expect(Cache::get($key))->toBe(['step' => ReceiveSms::LANGUAGE]);
    smsSend('4', 'c1-open-2', '+251900000032');
    expect(Cache::get($key))->toBe(['step' => ReceiveSms::COMPLAINT, 'locale' => 'en'])
        ->and(ReceiveSms::FILING_SECONDS)->toBe(1800);

    $this->travel(ReceiveSms::FILING_SECONDS + 1)->seconds();
    smsSend('My complaint, too late.', 'c1-open-3', '+251900000032');

    expect(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::HELP])
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);

    // A menu reply that is not a language's number is other text.
    smsSend('GMS', 'c1-open-4', '+251900000033');
    smsSend('7', 'c1-open-5', '+251900000033');
    expect(array_slice(smsKinds(), 3))->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::HELP])
        ->and(Cache::get('sms-inbound:filing:'.smsNumberKey('+251900000033')))->toBe(['step' => ReceiveSms::LANGUAGE]);
});

it('takes a keyword alone during a filing, and any other message as the complaint', function () {
    smsOn();
    smsGateway();
    smsSend('GMS', 'c1-kw-1', '+251900000034');
    smsSend('4', 'c1-kw-2', '+251900000034');
    smsSend('help', 'c1-kw-3', '+251900000034');
    smsSend('Help: the clinic in kebele 02 turns people away.', 'c1-kw-4', '+251900000034');

    expect(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::HELP, QueueSmsReply::FILED])
        ->and(DB::scalar('SELECT description FROM cases.cases'))->toBe('Help: the clinic in kebele 02 turns people away.');

    // CALL alone in place of the complaint asks for a call-back (part c2)
    // and ends the filing, so the next message is other text.
    smsSend('GMS', 'c1-kw-5', '+251900000035');
    smsSend('1', 'c1-kw-6', '+251900000035');
    smsSend('CALL', 'c1-kw-7', '+251900000035');
    smsSend('Another message.', 'c1-kw-8', '+251900000035');
    expect(array_slice(smsKinds(), 4))->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::CALL_QUEUED, QueueSmsReply::HELP])
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(1)
        ->and(DB::scalar('SELECT count(*) FROM intake.call_backs'))->toBe(1);
});

it('cuts a complaint over 1000 characters there, and the reply says so', function () {
    smsOn();
    smsGateway();
    smsSend('GMS', 'c1-cut-1', '+251900000036');
    smsSend('4', 'c1-cut-2', '+251900000036');
    smsSend(str_repeat('The road is broken. ', 60), 'c1-cut-3', '+251900000036');

    expect(mb_strlen((string) DB::scalar('SELECT description FROM cases.cases')))->toBeLessThanOrEqual(FileBySms::COMPLAINT_MAX)
        ->and(FileBySms::COMPLAINT_MAX)->toBe(1000)
        ->and(smsSendReplies()[2])->toStartWith('Harari GMS: filed, cut at 1000 characters; add the rest at gms.example.et.');
});

it('files at most 3 a day from one number, and answers only the first refusal', function () {
    smsOn();
    smsGateway();
    $number = '+251900000037';
    Cache::put('sms-inbound:filings:'.smsNumberKey($number), ReceiveSms::FILINGS_PER_DAY, ReceiveSms::REPLAY_SECONDS);

    foreach ([1, 2] as $i) {
        smsSend('GMS', "c1-lim-{$i}a", $number);
        smsSend('4', "c1-lim-{$i}b", $number);
        smsSend("Complaint number {$i}.", "c1-lim-{$i}c", $number);
    }

    expect(smsKinds())->toBe([
        QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::FILE_LIMIT,
        QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK,
    ])->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0)
        ->and(ReceiveSms::FILINGS_PER_DAY)->toBe(3);
});

it('files nothing when the number has had its replies for the day, since the reply carries the receipt', function () {
    smsOn();
    smsGateway();
    $number = '+251900000038';
    smsSend('GMS', 'c1-rep-1', $number);
    smsSend('4', 'c1-rep-2', $number);
    Cache::put('sms-inbound:replies:'.smsNumberKey($number), ReceiveSms::REPLIES_PER_DAY, ReceiveSms::REPLAY_SECONDS);
    smsSend('A complaint with no reply left.', 'c1-rep-3', $number);

    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0)
        ->and(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK]);
});

it('files nothing and queues no receipt when the filing fails, in one transaction', function () {
    smsOn();
    smsGateway();
    DB::statement("UPDATE config.feature_flags SET enabled = false WHERE key = 'channel.sms_inbound'");

    expect(fn () => smsAs('gms_citizen', fn () => app(FileBySms::class)->handle('+251900000039', 'A complaint.', 'en')))
        ->toThrow(QueryException::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0)
        ->and(smsReplies())->toBe([])
        ->and(app(FileBySms::class)->handle('+251900000039', "  \n ", 'en'))->toBeNull();
});

it('makes a six-digit PIN within the PIN rules', function () {
    foreach (range(1, 200) as $_) {
        $pin = FileBySms::pin();
        expect($pin)->toMatch('/^[0-9]{6}$/')
            ->and(ReceiptPin::isAcceptable($pin))->toBeTrue();
    }
});

it('keeps the filing replies within one text message, but a cut complaint in Ge\'ez', function () {
    $renderer = app(SmsReplyRenderer::class);
    config(['gms.citizen_host' => 'gms.harari.gov.et']);
    $filed = ['receipt' => 'ABCD-EFGH-JKLM-NPQR-S', 'pin' => '482913', 'cut' => false];

    foreach (['en', 'am'] as $locale) {
        foreach ([
            [QueueSmsReply::FILE_MENU, null, 1], [QueueSmsReply::FILE_ASK, null, 1], [QueueSmsReply::FILE_LIMIT, null, 1],
            [QueueSmsReply::FILED, $filed, 1], [QueueSmsReply::FILED, ['cut' => true] + $filed, $locale === 'am' ? 2 : 1],
        ] as [$kind, $detail, $segments]) {
            $text = $renderer->render($kind, $locale, null, $detail);
            $limit = preg_match('/\p{Ethiopic}/u', $text) === 1 ? 67 : 160;
            expect(mb_strlen($text))->toBeLessThanOrEqual($limit * $segments, "{$locale} {$kind}");
        }
    }

    expect(fn () => $renderer->render(QueueSmsReply::FILED, 'en', null, ['receipt' => 'ABCD', 'pin' => '1']))->toThrow(InvalidArgumentException::class)
        ->and($renderer->render(QueueSmsReply::FILED, 'en', null, $filed))->toContain('ABCD-EFGH-JKLM-NPQR-S')->toContain('482913');

    // The check character of a receipt may be one of * ~ $ = U (ReceiptCode::CHECK_ALPHABET).
    foreach (['*', '~', '$', '=', 'U'] as $check) {
        expect($renderer->render(QueueSmsReply::FILED, 'en', null, ['receipt' => "ABCD-EFGH-JKMN-PQRS-{$check}"] + $filed))
            ->toContain("ABCD-EFGH-JKMN-PQRS-{$check}");
    }
});

it('queues a call-back for CALL with the number sealed under callback-kek, and says so', function () {
    smsOn();
    smsGateway();
    smsSend(' call ', 'c2-1', '+251900000041');

    expect(smsKinds())->toBe([QueueSmsReply::CALL_QUEUED])
        ->and(array_column(smsReplies(), 'locale'))->toBe([QueueSmsReply::defaultLocale()]);

    $row = DB::selectOne('SELECT id, locale, wrapped_dek, number_enc, shown_at, closed_at, outcome FROM intake.call_backs');
    expect($row->locale)->toBe(QueueSmsReply::defaultLocale())
        ->and($row->number_enc)->toStartWith('v1.')->not->toContain('900000041')
        ->and([$row->shown_at, $row->closed_at, $row->outcome])->toBe([null, null, null])
        ->and(app(VaultCipher::class)->open($row->wrapped_dek, ['number_enc' => $row->number_enc], VaultCipher::CALLBACK_KEK, 'intake.call_backs'))
        ->toBe(['number_enc' => '+251900000041'])
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);

    $audit = DB::selectOne("SELECT actor_kind, actor_ref, subject, data->>'locale' AS locale FROM audit.events WHERE action = 'call_back.requested'");
    expect($audit)->toEqual((object) [
        'actor_kind' => 'citizen', 'actor_ref' => null,
        'subject' => 'intake.call_backs:'.$row->id, 'locale' => QueueSmsReply::defaultLocale(),
    ]);

    $texts = smsSendReplies();
    expect($texts)->toHaveCount(1)
        ->and(smsFakeGateway()->sent[0]->to)->toBe('+251900000041');
});

it('calls back in the language of the filing when CALL comes in place of the complaint', function () {
    smsOn();
    smsGateway();
    smsSend('GMS', 'c2-lang-1', '+251900000042');
    smsSend('3', 'c2-lang-2', '+251900000042');
    smsSend('CALL', 'c2-lang-3', '+251900000042');

    expect(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK, QueueSmsReply::CALL_QUEUED])
        ->and(array_column(smsReplies(), 'locale'))->toBe(['en', 'am', 'am'])
        ->and(DB::scalar('SELECT locale FROM intake.call_backs'))->toBe('am')
        ->and(Cache::get('sms-inbound:filing:'.smsNumberKey('+251900000042')))->toBeNull()
        ->and(smsSendReplies()[2])->toBe('የሐረሪ ቅሬታ፦ ባለሙያ ወደዚህ ቁጥር ይደውላል። ወይም በ gms.example.et ያቅርቡ');

    // A CALL within a longer complaint is the complaint.
    smsSend('GMS', 'c2-lang-4', '+251900000043');
    smsSend('4', 'c2-lang-5', '+251900000043');
    smsSend('Call the woreda office, they never answer.', 'c2-lang-6', '+251900000043');
    expect(DB::scalar('SELECT count(*) FROM intake.call_backs'))->toBe(1)
        ->and(DB::scalar('SELECT description FROM cases.cases'))->toBe('Call the woreda office, they never answer.');
});

it('counts a call-back against the 3 filings a day, and answers only the first refusal', function () {
    smsOn();
    smsGateway();
    $number = '+251900000044';
    Cache::put('sms-inbound:filings:'.smsNumberKey($number), ReceiveSms::FILINGS_PER_DAY - 1, ReceiveSms::REPLAY_SECONDS);

    smsSend('CALL', 'c2-lim-1', $number);
    smsSend('CALL', 'c2-lim-2', $number);
    smsSend('GMS', 'c2-lim-3', $number);
    smsSend('4', 'c2-lim-4', $number);
    smsSend('The market road is flooded.', 'c2-lim-5', $number);
    smsSend('CALL', 'c2-lim-6', $number);

    expect(smsKinds())->toBe([
        QueueSmsReply::CALL_QUEUED, QueueSmsReply::FILE_LIMIT, QueueSmsReply::FILE_MENU, QueueSmsReply::FILE_ASK,
    ])
        ->and(DB::scalar('SELECT count(*) FROM intake.call_backs'))->toBe(1)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

it('lets only the citizen site request a call-back, and only while the flag is on', function () {
    $sealed = app(VaultCipher::class)->seal(['number_enc' => '+251900000045'], VaultCipher::CALLBACK_KEK, 'intake.call_backs');
    $request = fn () => DB::scalar('SELECT citizen.request_call_back(?, ?, ?)', ['en', $sealed['wrapped_dek'], $sealed['fields']['number_enc']]);

    expect(fn () => test()->asRole('gms_citizen', null, $request))->toThrow(QueryException::class, 'not taken now');

    smsOn();
    foreach (['gms_staff', 'gms_worker', 'gms_report'] as $role) {
        expect(fn () => test()->asRole($role, null, $request))->toThrow(QueryException::class, 'permission denied');
    }
    expect(test()->asRole('gms_citizen', null, $request))->toMatch('/^[0-9a-f-]{36}$/')
        ->and(fn () => test()->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM intake.call_backs')))
        ->toThrow(QueryException::class, 'permission denied');
});

/** Stores an approved D08 template version, as saving and approving leave it (part d1). */
function smsTemplate(string $template, string $locale, string $text): void
{
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at)
         VALUES (?, ?, 1, ?, 'approved', ?, ?, now())",
        [$template, $locale, $text, test()->staff("Translator Sms {$template} {$locale}"), test()->staff("Reviewer Sms {$template} {$locale}")],
    );
}

it('sends each reply from its approved D08 template, else the language file, down the fallback chain', function () {
    smsOn();
    smsGateway();
    smsTemplate('sms.reply.stopped', 'en', 'Harari GMS: stopped. Your case goes on at :site');
    smsTemplate('sms.reply.file_ask', 'am', 'ቅሬታዎን ይላኩ ወይም CALL። :site');

    smsSend('STOP', 'd1-1', '+251900000061');
    smsSend('GMS', 'd1-2', '+251900000062');
    smsSend('1', 'd1-3', '+251900000062');

    expect(smsSendReplies())->toBe([
        'Harari GMS: stopped. Your case goes on at gms.example.et',
        'Harari GMS, your language? '.SmsReplyRenderer::menu(),
        'ቅሬታዎን ይላኩ ወይም CALL። gms.example.et',
    ])->and(array_column(smsReplies(), 'locale'))->toBe(['en', 'en', 'har']);
});

it('knows every reply template and its variables in the database as the linter does, and refuses another variable', function () {
    foreach (array_keys(SmsReplyRenderer::KEYS) as $template) {
        $variables = DB::scalar('SELECT array_to_string(config.message_template_variables(?), \',\')', [$template]);
        $expected = TemplateLinter::VARIABLES[$template];
        sort($expected);
        expect($variables)->toBe(implode(',', $expected), $template)
            ->and(TemplateTexts::KEYS[$template])->toBe($template);
    }

    expect(fn () => smsTemplate('sms.reply.filed', 'en', 'Filed. Receipt :receipt PIN :pin at :site'))
        ->toThrow(QueryException::class, 'message_templates_variables');
});

it('lints the replies: one message each, the language menu in UCS-2 in every language, the stage named only after the PIN', function () {
    $linter = (new LintNoticeTemplates)->linter('gms.example.et');
    $problems = fn (string $template, string $locale, string $text, string $english): array => array_map(
        fn (array $p): string => $p['problem']->value.' '.$p['detail'], $linter->lint($template, $locale, $text, $english),
    );

    expect($problems('sms.reply.file_menu', 'en', 'Harari GMS, your language? :languages', 'Harari GMS, your language? :languages'))->toBe([])
        ->and($problems('sms.reply.file_menu', 'en', 'Harari GMS: which language will you use for your complaint? Reply :languages', 'x :languages'))
        ->toBe(['too_long 103 > 67'])
        ->and($problems('sms.reply.file_menu', 'om', 'Afaan kam? € :languages', 'x :languages'))->toBe([])
        ->and($problems('sms.reply.stopped', 'en', 'Harari GMS: stopped, see :site ✓', 'x :site'))->toBe(['not_gsm U+2713'])
        ->and($problems('sms.reply.status_by', 'en', 'Harari GMS: :stage. Decision by :date. :site', 'x :stage :date :site'))->toBe([])
        ->and($problems('sms.reply.stopped', 'en', 'Harari GMS: no decision by text. :site', 'x :site'))->toBe(['denied_word decision'])
        ->and($problems('sms.reply.filed_cut', 'am', str_repeat('ቅ', 70).' :receipt :pin :site', 'x :receipt :pin :site'))->toBe([])
        ->and($problems('sms.reply.filed', 'am', str_repeat('ቅ', 70).' :receipt :pin', 'x :receipt :pin'))->toBe(['too_long 99 > 67'])
        ->and(LintNoticeTemplates::longestStage()['en'])->toBe('Being looked into')
        ->and(TemplateLinter::PARTS)->toBe(['sms.reply.filed_cut' => 2]);
});

/*
| Part d2 (issue #1024; Q280, Q295): each language's keyword aliases,
| approved in D08. Synthetic words only; no Harari text.
*/

it('takes the aliases approved for a language as keywords, and answers in that language', function () {
    smsOn();
    smsGateway();
    smsTemplate('sms.keyword.help', 'am', 'እርዳታ፣ እገዛ');
    smsTemplate('sms.keyword.gms', 'om', 'Komii, GALMEE');

    smsSend('እገዛ!', 'd2-1', '+251900000071');
    smsSend('komii', 'd2-2', '+251900000072');
    smsSend('Synthetic complaint words', 'd2-3', '+251900000072');

    expect(smsKinds())->toBe([QueueSmsReply::HELP, QueueSmsReply::FILE_ASK, QueueSmsReply::FILED])
        ->and(array_column(smsReplies(), 'locale'))->toBe(['am', 'om', 'om'])
        ->and(DB::scalar("SELECT locale FROM cases.cases WHERE channel = 'sms'"))->toBe('om');
});

it('gives the language menu for an alias of two languages, and takes no word that two keywords share', function () {
    smsOn();
    smsGateway();
    smsTemplate('sms.keyword.gms', 'am', 'SHIKAYA');
    smsTemplate('sms.keyword.gms', 'om', 'shikaya');
    smsTemplate('sms.keyword.help', 'am', 'DUBBII');
    smsTemplate('sms.keyword.stop', 'om', 'DUBBII');

    smsSend('Shikaya', 'd2-4', '+251900000073');
    smsSend('dubbii', 'd2-5', '+251900000074');

    expect(smsKinds())->toBe([QueueSmsReply::FILE_MENU, QueueSmsReply::HELP])
        ->and(array_column(smsReplies(), 'locale'))->toBe(['en', 'en'])
        ->and(DB::scalar('SELECT count(*) FROM messaging.sms_stops'))->toBe(0);
});

it('lints the aliases: words of letters only, no other keyword, and no alias of another keyword in any language', function () {
    smsTemplate('sms.keyword.help', 'am', 'እርዳታ');
    $linter = (new LintNoticeTemplates)->linter('gms.example.et');
    $problems = fn (string $template, string $locale, string $text): array => array_map(
        fn (array $p): string => $p['problem']->value.' '.$p['detail'], $linter->lint($template, $locale, $text, ''),
    );

    expect($problems('sms.keyword.gms', 'om', 'Komii, GALMEE'))->toBe([])
        ->and($problems('sms.keyword.gms', 'om', 'Komii 12 x'))->toBe(['bad_alias 12', 'bad_alias X'])
        ->and($problems('sms.keyword.gms', 'om', 'GMS'))->toBe([])
        ->and($problems('sms.keyword.gms', 'om', 'help'))->toBe(['alias_taken HELP HELP'])
        ->and($problems('sms.keyword.stop', 'om', 'እርዳታ'))->toBe(['alias_taken እርዳታ sms.keyword.help'])
        ->and($problems('sms.keyword.help', 'om', 'እርዳታ'))->toBe([]);
});

it('knows the keyword templates in the database with no variables and no language file text, and lets the citizen site read only the approved aliases', function () {
    foreach (SmsKeyword::cases() as $keyword) {
        expect(DB::scalar('SELECT array_length(config.message_template_variables(?), 1)', [$keyword->template()]))->toBeNull()
            ->and(DB::scalar('SELECT config.message_template_variables(?) IS NOT NULL', [$keyword->template()]))->toBeTrue()
            ->and(TemplateLinter::VARIABLES[$keyword->template()])->toBe([])
            ->and(array_key_exists($keyword->template(), TemplateTexts::KEYS))->toBeFalse()
            ->and(SmsKeyword::ofTemplate($keyword->template()))->toBe($keyword);
    }
    smsTemplate('sms.keyword.call', 'am', 'ደውሉ');

    expect(smsAs('gms_citizen', fn () => DB::select('SELECT template, locale, text FROM citizen.sms_keyword_aliases()')))
        ->toEqual([(object) ['template' => 'sms.keyword.call', 'locale' => 'am', 'text' => 'ደውሉ']])
        ->and(fn () => test()->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM config.message_templates')))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(SmsKeyword::aliasesIn(' Komii,komii ፣ ደውሉ። '))->toBe(['KOMII', 'ደውሉ'])
        ->and(SmsKeyword::of('ደውሉ', ['ደውሉ' => SmsKeyword::Call]))->toBe(SmsKeyword::Call);
});
