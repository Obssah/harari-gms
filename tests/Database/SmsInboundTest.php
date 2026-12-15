<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Sms\ReceiveSms;
use App\Adapters\SmsGateway\FakeSmsGateway;
use App\Domain\Sms\InboundSms;
use App\Ports\KeyManager;
use App\Support\Messaging\InboundSmsGateway;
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
    config(['gms.proof_of_work.mode' => 'always']);
});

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
