<?php

use App\Actions\Intake\RegisterCase;
use App\Actions\Messaging\SendNotices;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Adapters\NoticeGateway\MailNoticeGateway;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Domain\Messaging\NoticeMessage;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
| The notice sender process (issue #148; notifications.md §5.3, §7), run as
| gms_worker with fake gateways. Synthetic data only; every test is rolled
| back. Nothing stored or audited holds the contact or the text.
*/

const SND_PHONE = '+251911223344';

const SND_EMAIL = 'synthetic.filer@example.org';

/** Register a confidential case with a sealed contact, in $locale. */
function sndCase(string $channel = 'sms', string $locale = 'om'): string
{
    $registered = app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: $locale, description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en'),
        '492107',
        new ConfidentialIdentity(name: 'Synthetic Filer', contactChannel: $channel, contact: $channel === 'sms' ? '0911 22 33 44' : SND_EMAIL),
    );

    return $registered->caseId;
}

/** A due notice, as the outbox would hold it. */
function sndNotice(string $case, string $channel = 'sms', string $template = 'citizen.notice.generic', ?string $channels = null): string
{
    DB::insert(
        'INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, ?::text[]) ON CONFLICT (case_id) DO UPDATE SET channels = EXCLUDED.channels',
        [$case, $channels ?? '{'.$channel.'}'],
    );
    if ($template === 'citizen.notice.discreet') {
        DB::update('UPDATE messaging.notice_preferences SET discreet = true WHERE case_id = ?', [$case]);
    }

    return (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
         SELECT c.id, ?, ?, c.locale, '{t3}', t.at, t.at FROM cases.cases c, (SELECT clock_timestamp() AS at) t WHERE c.id = ? RETURNING id",
        [$channel, $template, $case],
    );
}

/** Send as the sender would, as gms_worker. */
function sndRun(string $channel = 'sms'): array
{
    DB::statement('SET LOCAL ROLE gms_worker');
    try {
        return app(SendNotices::class)->handle($channel);
    } finally {
        DB::statement('RESET ROLE');
    }
}

function sndGateway(string $channel = 'sms'): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for($channel);
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

function sndStatus(string $notice): string
{
    return (string) DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$notice]);
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.citizen_host' => 'gms.example.gov.et',
    ]);
});

it('sends a due SMS to the opened contact with the generic text, and records it', function () {
    $case = sndCase();
    $notice = sndNotice($case);
    $tag = DB::scalar('SELECT notice_tag FROM cases.cases WHERE id = ?', [$case]);

    expect(sndRun())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0, 'paused' => false]);

    $sent = sndGateway()->sent;
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->reference)->toBe($notice)
        ->and($sent[0]->to)->toBe(SND_PHONE)
        ->and($sent[0]->discreet)->toBeFalse()
        ->and($sent[0]->text)->toBe("Harari GMS: your case {$tag} has an update. Open the app or gms.example.gov.et to see it.")
        ->and(sndStatus($notice))->toBe('sent')
        ->and((array) DB::selectOne('SELECT provider, provider_message_id, outcome FROM messaging.delivery_attempts WHERE outbox_id = ?', [$notice]))
        ->toBe(['provider' => 'fake', 'provider_message_id' => 'fake-1', 'outcome' => 'accepted'])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'contact.resolved' AND case_id = ?", [$case]))->toBe(1);
});

it('sends an email notice to the opened address', function () {
    $case = sndCase('email');
    sndNotice($case, 'email');

    expect(sndRun('email')['sent'])->toBe(1)
        ->and(sndGateway('email')->sent[0]->to)->toBe(SND_EMAIL);
});

it('renders in the case locale, falling back to English while a text is not translated', function (string $locale, string $expected) {
    $case = sndCase(locale: $locale);
    sndNotice($case);
    $tag = (string) DB::scalar('SELECT notice_tag FROM cases.cases WHERE id = ?', [$case]);

    sndRun();

    expect(sndGateway()->sent[0]->text)->toBe(str_replace('TAG', $tag, $expected));
})->with([
    'am' => ['am', 'ሐረሪ GMS፦ ጉዳይዎ TAG አዲስ መረጃ አለው። gms.example.gov.et ይክፈቱ።'],
    'om, not yet translated' => ['om', 'Harari GMS: your case TAG has an update. Open the app or gms.example.gov.et to see it.'],
    'har, not yet translated: Amharic' => ['har', 'ሐረሪ GMS፦ ጉዳይዎ TAG አዲስ መረጃ አለው። gms.example.gov.et ይክፈቱ።'],
]);

it('sends the discreet text in discreet mode, with no case word', function () {
    $case = sndCase();
    sndNotice($case, template: 'citizen.notice.discreet');
    $tag = DB::scalar('SELECT notice_tag FROM cases.cases WHERE id = ?', [$case]);

    sndRun();

    $message = sndGateway()->sent[0];
    expect($message->discreet)->toBeTrue()
        ->and($message->text)->toBe("Harari Service: you have a new message. Code {$tag}.")
        ->and(strtolower($message->text))->not->toContain('case')->not->toContain('grievance')->not->toContain('gms');
});

it('puts a refused or broken try back in the queue with its error code', function (DeliveryResult|RuntimeException $answer, string $code) {
    $notice = sndNotice(sndCase());
    sndGateway()->answers = [$answer];

    expect(sndRun())->toMatchArray(['claimed' => 1, 'sent' => 0, 'retried' => 1])
        ->and(sndStatus($notice))->toBe('queued')
        ->and(DB::scalar('SELECT error_code FROM messaging.delivery_attempts WHERE outbox_id = ?', [$notice]))->toBe($code);
})->with([
    'refused' => [fn () => DeliveryResult::failed('provider_rejected'), 'provider_rejected'],
    'broken' => [fn () => new RuntimeException('connection reset'), 'gateway_error'],
]);

it('counts a notice that fails for good after 24 hours of tries', function () {
    $case = sndCase();
    DB::insert('INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, ?)', [$case, '{sms}']);
    $notice = (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, created_at, available_at)
         VALUES (?, 'sms', 'citizen.notice.generic', 'om', '{t3}', clock_timestamp() - interval '23 hours 58 minutes', clock_timestamp()) RETURNING id",
        [$case],
    );
    sndGateway()->answers = [DeliveryResult::failed('provider_rejected')];

    expect(sndRun())->toMatchArray(['claimed' => 1, 'failed' => 1])
        ->and(sndStatus($notice))->toBe('failed');
});

it('records a try for a notice whose channel has no contact, and does not send it', function () {
    $case = sndCase();
    $notice = sndNotice($case, 'email', channels: '{sms,email}');

    expect(sndRun('email'))->toMatchArray(['claimed' => 1, 'retried' => 1])
        ->and(sndGateway('email')->sent)->toBe([])
        ->and(DB::scalar('SELECT error_code FROM messaging.delivery_attempts WHERE outbox_id = ?', [$notice]))->toBe('not_allowed');
});

it('stops at the contact cap, leaving the claimed notices for later', function () {
    $notice = sndNotice(sndCase());
    DB::insert('INSERT INTO messaging.contact_reads (outbox_id) SELECT ? FROM generate_series(1, 600)', [$notice]);

    expect(sndRun())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'paused' => true])
        ->and(sndGateway()->sent)->toBe([])
        ->and(sndStatus($notice))->toBe('sending')
        ->and(DB::scalar('SELECT count(*) FROM messaging.delivery_attempts'))->toBe(0);
});

it('reads no contact and claims nothing on a channel without a gateway', function () {
    config(['gms.notice_gateways' => ['sms' => null, 'email' => 'fake']]);
    app()->forgetInstance(NoticeGateways::class);
    $notice = sndNotice(sndCase());

    expect(fn () => sndRun())->toThrow(GatewayNotConfigured::class)
        ->and(sndStatus($notice))->toBe('queued')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'contact.resolved'"))->toBe(0);
});

it('has no sender for push yet', function () {
    $notice = sndNotice(sndCase(), 'push');

    expect(fn () => sndRun('push'))->toThrow(InvalidArgumentException::class)
        ->and(sndStatus($notice))->toBe('queued');
});

it('never stores or audits the contact or the text', function () {
    $case = sndCase();
    sndNotice($case);
    sndGateway()->answers = [DeliveryResult::failed('provider_rejected')];
    sndRun();
    $text = sndGateway()->sent[0]->text;

    $stored = DB::scalar(
        "SELECT string_agg(x, ' ') FROM (
           SELECT data::text AS x FROM audit.events WHERE case_id = ?
           UNION ALL SELECT row_to_json(a)::text FROM messaging.delivery_attempts a JOIN messaging.notification_outbox o ON o.id = a.outbox_id WHERE o.case_id = ?
           UNION ALL SELECT row_to_json(o)::text FROM messaging.notification_outbox o WHERE o.case_id = ?
         ) s",
        [$case, $case, $case],
    );

    expect($stored)->not->toContain('911223344')->not->toContain($text);
});

it('leaves the contact and the text in no table and no log, sent or failed', function (string $channel, ?string $failure) {
    // notifications.md §10 rule 3. Every table in the database is read whole,
    // as the owner, past row security, with bytea as hex.
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged): void {
        $logged[] = $log->message.' '.print_r($log->context, true);
    });

    $case = sndCase($channel);
    sndNotice($case, $channel);
    if ($failure !== null) {
        sndGateway($channel)->answers = [DeliveryResult::failed($failure)];
    }
    sndRun($channel);
    $sent = sndGateway($channel)->sent;

    $needles = $channel === 'sms' ? ['911223344', '22 33 44'] : [SND_EMAIL];
    $needles[] = $sent[0]->text;
    $needles = array_merge($needles, array_map(bin2hex(...), $needles));

    $tables = array_column(DB::select(
        "SELECT format('%I.%I', n.nspname, c.relname) AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
         ORDER BY 1",
    ), 'name');
    $holding = [];
    foreach ($tables as $table) {
        $where = implode(' OR ', array_fill(0, count($needles), 'strpos(x::text, ?) > 0'));
        if ((int) DB::scalar("SELECT count(*) FROM {$table} x WHERE {$where}", $needles) > 0) {
            $holding[] = $table;
        }
    }

    expect($sent)->toHaveCount(1)
        ->and(count($tables))->toBeGreaterThan(100)
        ->and($holding)->toBe([])
        ->and(array_filter($logged, fn (string $line): bool => array_filter($needles, fn (string $n): bool => str_contains($line, $n)) !== []))->toBe([]);
})->with([
    'sms sent' => ['sms', null],
    'sms failed' => ['sms', 'provider_rejected'],
    'email sent' => ['email', null],
]);

describe('gateways', function () {
    it('fail closed: none set, an unknown one, mail for SMS, or the fake in production', function (array $config, string $channel, bool $production, string $from) {
        $gateways = new NoticeGateways($config, $production, app('mailer'), $from);

        expect(fn () => $gateways->for($channel))->toThrow(GatewayNotConfigured::class);
    })->with([
        'none' => [[], 'sms', false, 'notices@example.org'],
        'unknown' => [['sms' => 'aggregator_x'], 'sms', false, 'notices@example.org'],
        'mail for sms' => [['sms' => 'mail'], 'sms', false, 'notices@example.org'],
        'mail without a sender address' => [['email' => 'mail'], 'email', false, ''],
        'fake in production' => [['email' => 'fake'], 'email', true, 'notices@example.org'],
    ]);

    it('send email as plain text, from a neutral name in discreet mode, with the reference', function (bool $discreet, string $name) {
        config(['mail.default' => 'array']);
        $gateway = (new NoticeGateways(['email' => 'mail'], false, app('mailer'), 'notices@example.org'))->for('email');

        $result = $gateway->send(new NoticeMessage('01890000-0000-7000-8000-000000000001', SND_EMAIL, 'Harari Service: you have a new message. Code AB12.', $discreet));

        $sent = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        expect($gateway)->toBeInstanceOf(MailNoticeGateway::class)
            ->and($result->accepted)->toBeTrue()
            ->and($gateway->provider())->toBe('mail')
            ->and($sent->getFrom()[0]->getName())->toBe($name)
            ->and($sent->getFrom()[0]->getAddress())->toBe('notices@example.org')
            ->and($sent->getTo()[0]->getAddress())->toBe(SND_EMAIL)
            ->and($sent->getSubject())->toBe('Harari Service: you have a new message. Code AB12.')
            ->and($sent->getTextBody())->toBe('Harari Service: you have a new message. Code AB12.')
            ->and($sent->getHtmlBody())->toBeNull()
            ->and($sent->getHeaders()->get('X-GMS-Reference')?->getBodyAsString())->toBe('01890000-0000-7000-8000-000000000001');
    })->with([
        'generic' => [false, 'Harari GMS'],
        'discreet' => [true, 'Harari Service'],
    ]);
});

describe('gms:notices-send', function () {
    it('sends on the enabled channels and says what it did', function () {
        config(['gms.notice_channels' => ['sms']]);
        sndNotice(sndCase());
        DB::statement('SET LOCAL ROLE gms_worker');

        $this->artisan('gms:notices-send')
            ->expectsOutput('sms: claimed 1, sent 1, retried 0, failed 0.')
            ->assertExitCode(0);

        DB::statement('RESET ROLE');
    });

    it('sends nothing when no channel is enabled', function () {
        config(['gms.notice_channels' => []]);
        $notice = sndNotice(sndCase());

        $this->artisan('gms:notices-send')->assertExitCode(0);

        expect(sndStatus($notice))->toBe('queued');
    });

    it('fails for an enabled channel without a gateway, and goes on with the others', function () {
        config(['gms.notice_channels' => ['sms', 'email'], 'gms.notice_gateways' => ['sms' => null, 'email' => 'fake']]);
        app()->forgetInstance(NoticeGateways::class);
        $case = sndCase('email');
        sndNotice($case, 'email');
        DB::statement('SET LOCAL ROLE gms_worker');

        $this->artisan('gms:notices-send')
            ->expectsOutput('No notice gateway for sms on this deployment.')
            ->expectsOutput('email: claimed 1, sent 1, retried 0, failed 0.')
            ->assertExitCode(1);

        DB::statement('RESET ROLE');
    });

    it('fails when it stops at the contact cap', function () {
        config(['gms.notice_channels' => ['sms']]);
        $notice = sndNotice(sndCase());
        DB::insert('INSERT INTO messaging.contact_reads (outbox_id) SELECT ? FROM generate_series(1, 600)', [$notice]);
        DB::statement('SET LOCAL ROLE gms_worker');

        $this->artisan('gms:notices-send')
            ->expectsOutput('sms: claimed 1, sent 0, retried 0, failed 0, paused at the contact cap.')
            ->assertExitCode(1);

        DB::statement('RESET ROLE');
    });
});
