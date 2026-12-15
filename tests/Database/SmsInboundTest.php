<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Messaging\SendSmsReplies;
use App\Actions\Sms\QueueSmsReply;
use App\Actions\Sms\ReceiveSms;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Adapters\SmsGateway\FakeSmsGateway;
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
| body kept or logged. Synthetic numbers and words only.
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
    smsSend('STATUS ABC 123', 'b1-3');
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
        expect($can($role, 'citizen.queue_sms_reply(text, text, text, text)'))->toBe($role === 'gms_citizen', $role)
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
