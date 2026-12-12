<?php

use App\Actions\Messaging\SendReceiptCopies;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\GatewayNotConfigured;
use App\Support\Messaging\NoticeGateways;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The opt-in receipt copy (issue #362; notifications.md §5.4; ADR-0017
| control 6; Q141). The filer asks on /api/v1 as gms_citizen; the sender
| sends as gms_worker with a fake gateway. Synthetic data only; every test
| is rolled back. Nothing kept holds the address, the receipt or the text.
*/

const RCP_PHONE = '+251911223344';

const RCP_EMAIL = 'synthetic.filer@example.org';

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    [$this->case, $this->proof, $this->receipt] = rcpFile();
});

afterEach(function () {
    DB::rollBack();
});

/**
 * Files a case on /api/v1 as gms_citizen.
 *
 * @return array{0: string, 1: string, 2: string} the case, its proof and its receipt
 */
function rcpFile(string $lang = 'en'): array
{
    $filed = test()->postJson("/api/v1/cases?lang={$lang}", [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();

    return [(string) $filed->json('case_id'), (string) $filed->json('proof'), (string) $filed->json('receipt')];
}

/** @param array<string, string> $body */
function rcpAsk(array $body = [], ?string $proof = null, ?string $case = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];

    return test()->postJson('/api/v1/cases/'.($case ?? test()->case).'/receipt-copy', $body + [
        'receipt' => test()->receipt,
        'channel' => 'sms',
        'contact' => '0911 22 33 44',
    ], $headers);
}

/** Runs $callback as $role in a savepoint, so a refusal leaves the test's transaction usable, then goes back to gms_citizen. */
function rcpAs(string $role, Closure $callback): mixed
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

/** Moves a copy's request back by $interval, past the guard, as the owner (rolled back with the test). */
function rcpBackdate(string $case, string $interval): void
{
    rcpAs('owner', function () use ($case, $interval): void {
        DB::statement('ALTER TABLE messaging.receipt_copies DISABLE TRIGGER guard_receipt_copy');
        DB::update('UPDATE messaging.receipt_copies SET requested_at = clock_timestamp() - ?::interval WHERE case_id = ?', [$interval, $case]);
        DB::statement('ALTER TABLE messaging.receipt_copies ENABLE TRIGGER guard_receipt_copy');
    });
}

/** @return array{claimed: int, sent: int, retried: int, failed: int} */
function rcpSend(string $channel = 'sms'): array
{
    return rcpAs('gms_worker', fn (): array => app(SendReceiptCopies::class)->handle($channel));
}

function rcpGateway(string $channel = 'sms'): FakeNoticeGateway
{
    $gateway = app(NoticeGateways::class)->for($channel);
    if (! $gateway instanceof FakeNoticeGateway) {
        throw new RuntimeException('Not the fake gateway.');
    }

    return $gateway;
}

/** The copy's row, read as the owner. */
function rcpRow(?string $case = null): ?object
{
    return rcpAs('owner', fn (): ?object => DB::selectOne('SELECT * FROM messaging.receipt_copies WHERE case_id = ?', [$case ?? test()->case]));
}

/** @return list<string> the audit actions about the copy, oldest first */
function rcpAudit(?string $case = null): array
{
    return rcpAs('owner', fn (): array => array_map(
        fn (object $row): string => $row->action.' '.$row->data,
        DB::select('SELECT action, data::text AS data FROM audit.events WHERE subject = ? ORDER BY id', ['messaging.receipt_copies:'.($case ?? test()->case)]),
    ));
}

it('keeps the asked-for copy sealed, in the case language, and audits only the channel', function () {
    rcpAsk()->assertStatus(202)->assertExactJson(['requested' => true])->assertHeader('Cache-Control', 'no-store, private');

    $row = rcpRow();
    $kept = json_encode($row, JSON_THROW_ON_ERROR);
    $plainReceipt = str_replace('-', '', test()->receipt);

    expect($row)->toMatchArray(['channel' => 'sms', 'locale' => 'en', 'attempts' => 0, 'claimed_at' => null, 'sent_at' => null, 'given_up_at' => null])
        ->and($row->wrapped_dek)->not->toBeNull()
        ->and($row->contact_enc)->toStartWith('v1.')
        ->and($row->receipt_enc)->toStartWith('v1.')
        ->and($kept)->not->toContain('911223344')
        ->and($kept)->not->toContain(test()->receipt)
        ->and($kept)->not->toContain(substr($plainReceipt, 0, 8))
        ->and(rcpAudit())->toBe(['receipt_copy.requested {"channel": "sms"}']);
});

it('sends the copy once, to the address given, with the receipt, then forgets them', function () {
    rcpAsk()->assertStatus(202);

    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0]);

    $sent = rcpGateway()->sent;
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->to)->toBe(RCP_PHONE)
        ->and($sent[0]->discreet)->toBeFalse()
        ->and($sent[0]->reference)->not->toBe(test()->case)
        ->and($sent[0]->text)->toBe('Harari GMS receipt: '.test()->receipt.'. Keep it secret. You also need your PIN.');

    $row = rcpRow();
    expect($row->sent_at)->not->toBeNull()
        ->and([$row->wrapped_dek, $row->contact_enc, $row->receipt_enc, $row->claimed_at, $row->given_up_at])->toBe([null, null, null, null, null])
        ->and(rcpAudit())->toBe([
            'receipt_copy.requested {"channel": "sms"}',
            'receipt_copy.claimed {}',
            'receipt_copy.sent {"channel": "sms"}',
        ])
        ->and(rcpSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0]);
});

it('sends an email copy on the email channel only, in the case language', function () {
    [$case, $proof, $receipt] = rcpFile('am');
    test()->receipt = $receipt;
    rcpAsk(['channel' => 'email', 'contact' => ' '.RCP_EMAIL.' '], $proof, $case)->assertStatus(202);

    expect(rcpSend('sms'))->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0])
        ->and(rcpSend('email'))->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0]);

    $sent = rcpGateway('email')->sent;
    expect(rcpRow($case)->locale)->toBe('am')
        ->and($sent[0]->to)->toBe(RCP_EMAIL)
        ->and($sent[0]->text)->toBe("የሐረሪ GMS ደረሰኝ፦ {$receipt}። በሚስጥር ይያዙት፤ ፒንዎም ያስፈልጋል።");
});

it('takes one request per case, ever', function () {
    rcpAsk()->assertStatus(202);
    rcpAsk(['channel' => 'email', 'contact' => RCP_EMAIL])->assertStatus(409);

    rcpSend();
    rcpAsk()->assertStatus(409);

    expect(rcpGateway()->sent)->toHaveCount(1);
});

it('refuses a receipt that is not this case\'s own, and a mistyped one', function () {
    [, , $other] = rcpFile();

    rcpAsk(['receipt' => $other])->assertStatus(409);
    $typo = substr(test()->receipt, 0, -1).(str_ends_with(test()->receipt, '0') ? '1' : '0');
    rcpAsk(['receipt' => $typo])->assertStatus(422);

    expect(rcpRow())->toBeNull();
});

it('refuses an address that is not one, and an unknown channel', function () {
    rcpAsk(['contact' => '0811 22 33 44'])->assertStatus(422);
    rcpAsk(['channel' => 'email', 'contact' => 'not-an-address'])->assertStatus(422);
    rcpAsk(['channel' => 'push'])->assertStatus(422)->assertJsonValidationErrors('channel');
    rcpAsk(['contact' => ''])->assertStatus(422)->assertJsonValidationErrors('contact');

    expect(rcpRow())->toBeNull();
});

it('answers not found without the proof of this case', function () {
    [$other, $otherProof] = rcpFile();

    rcpAsk([], '')->assertNotFound();
    rcpAsk([], 'r.1.00000000-0000-7000-8000-000000000000.'.test()->case.'.9999999999.'.str_repeat('a', 64))->assertNotFound();
    rcpAsk([], $otherProof)->assertNotFound();

    expect(rcpRow())->toBeNull()->and(rcpRow($other))->toBeNull();
});

it('takes a request only within the hour of filing', function () {
    rcpAs('owner', fn () => DB::update("UPDATE cases.cases SET created_at = clock_timestamp() - interval '59 minutes' WHERE id = ?", [test()->case]));
    rcpAsk()->assertStatus(202);

    [$late, $lateProof, $lateReceipt] = rcpFile();
    rcpAs('owner', fn () => DB::update("UPDATE cases.cases SET created_at = clock_timestamp() - interval '61 minutes' WHERE id = ?", [$late]));
    rcpAsk(['receipt' => $lateReceipt], $lateProof, $late)->assertStatus(409);

    expect(rcpRow($late))->toBeNull();
});

it('never offers a copy in discreet mode, chosen or by default', function () {
    rcpAs('owner', fn () => DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{sms}', true)", [test()->case]));
    rcpAsk()->assertStatus(409);

    [$sensitive, $sensitiveProof, $sensitiveReceipt] = rcpFile();
    rcpAs('owner', fn () => DB::update("UPDATE cases.cases SET sensitivity = 'sensitive' WHERE id = ?", [$sensitive]));
    rcpAsk(['receipt' => $sensitiveReceipt], $sensitiveProof, $sensitive)->assertStatus(409);

    // a sensitive case whose filer turned discreet mode off may have one
    rcpAs('owner', fn () => DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{sms}', false)", [$sensitive]));
    rcpAsk(['receipt' => $sensitiveReceipt], $sensitiveProof, $sensitive)->assertStatus(202);

    expect(rcpRow())->toBeNull();
});

it('gives up a copy not sent within the hour, or once the case goes discreet, and sends neither', function () {
    rcpAsk()->assertStatus(202);
    [$other, $otherProof, $otherReceipt] = rcpFile();
    rcpAsk(['receipt' => $otherReceipt], $otherProof, $other)->assertStatus(202);
    [$third, $thirdProof, $thirdReceipt] = rcpFile();
    rcpAsk(['receipt' => $thirdReceipt], $thirdProof, $third)->assertStatus(202);

    rcpBackdate(test()->case, '61 minutes');
    rcpBackdate($third, '59 minutes');
    rcpAs('owner', fn () => DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{sms}', true)", [$other]));

    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0])
        ->and(rcpGateway()->sent)->toHaveCount(1)
        ->and(rcpGateway()->sent[0]->text)->toContain($thirdReceipt);

    foreach ([test()->case, $other] as $case) {
        $row = rcpRow($case);
        expect($row->given_up_at)->not->toBeNull()
            ->and([$row->sent_at, $row->wrapped_dek, $row->contact_enc, $row->receipt_enc])->toBe([null, null, null, null])
            ->and(rcpAudit($case))->toBe(['receipt_copy.requested {"channel": "sms"}', 'receipt_copy.given_up {}']);
    }
});

it('tries a failed copy twice more, 10 and 20 minutes later, then gives up and forgets it', function () {
    rcpAsk()->assertStatus(202);
    rcpGateway()->answers = [DeliveryResult::failed('rejected'), new RuntimeException('down'), DeliveryResult::failed('rejected')];

    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 1, 'failed' => 0]);
    $row = rcpRow();
    expect($row->attempts)->toBe(1)
        ->and($row->claimed_at)->toBeNull()
        ->and($row->contact_enc)->not->toBeNull()
        ->and((float) rcpAs('owner', fn () => DB::scalar('SELECT extract(epoch FROM available_at - clock_timestamp()) / 60 FROM messaging.receipt_copies WHERE case_id = ?', [test()->case])))->toBeBetween(9.0, 10.0)
        ->and(rcpSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0]);

    $due = fn () => rcpAs('owner', fn () => DB::update('UPDATE messaging.receipt_copies SET available_at = clock_timestamp() WHERE case_id = ?', [test()->case]));
    $due();
    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 1, 'failed' => 0])
        ->and((float) rcpAs('owner', fn () => DB::scalar('SELECT extract(epoch FROM available_at - clock_timestamp()) / 60 FROM messaging.receipt_copies WHERE case_id = ?', [test()->case])))->toBeBetween(19.0, 20.0);

    $due();
    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 0, 'retried' => 0, 'failed' => 1]);

    $row = rcpRow();
    expect($row->attempts)->toBe(3)
        ->and($row->given_up_at)->not->toBeNull()
        ->and([$row->sent_at, $row->wrapped_dek, $row->contact_enc, $row->receipt_enc])->toBe([null, null, null, null])
        ->and(rcpGateway()->sent)->toHaveCount(3)
        ->and(rcpAudit())->toBe([
            'receipt_copy.requested {"channel": "sms"}',
            'receipt_copy.claimed {}', 'receipt_copy.claimed {}', 'receipt_copy.claimed {}',
            'receipt_copy.given_up {}',
        ]);
});

it('takes back a claim left for 15 minutes', function () {
    rcpAsk()->assertStatus(202);
    rcpAs('gms_worker', fn () => DB::select("SELECT * FROM messaging.claim_receipt_copies(10, 'sms')"));

    expect(rcpSend())->toBe(['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0]);

    rcpAs('owner', fn () => DB::update("UPDATE messaging.receipt_copies SET claimed_at = clock_timestamp() - interval '16 minutes' WHERE case_id = ?", [test()->case]));
    expect(rcpSend())->toBe(['claimed' => 1, 'sent' => 1, 'retried' => 0, 'failed' => 0]);
});

it('claims the oldest first, up to the limit', function () {
    [$second, $secondProof, $secondReceipt] = rcpFile();
    rcpAsk(['receipt' => $secondReceipt], $secondProof, $second)->assertStatus(202);
    rcpAsk()->assertStatus(202);
    rcpBackdate(test()->case, '5 minutes');

    $claimed = rcpAs('gms_worker', fn (): array => DB::select("SELECT case_id FROM messaging.claim_receipt_copies(1, 'sms')"));

    expect(array_column($claimed, 'case_id'))->toBe([test()->case]);
});

it('waits while the channel is paused or has no gateway, and claims nothing', function () {
    rcpAsk()->assertStatus(202);

    $admin = rcpAs('owner', fn (): string => test()->staff('Admin Rcp'));
    $pause = fn (bool $paused) => rcpAs('owner', fn () => DB::update(
        "UPDATE config.channel_settings SET paused = ?, changed_by = ?, changed_at = now() WHERE channel = 'sms'",
        [$paused, $admin],
    ));
    $pause(true);
    expect(fn () => rcpSend())->toThrow(ChannelPaused::class);
    $pause(false);

    config(['gms.notice_gateways' => ['sms' => null, 'email' => 'fake']]);
    app()->forgetInstance(NoticeGateways::class);
    expect(fn () => rcpSend())->toThrow(GatewayNotConfigured::class)
        ->and(fn () => rcpSend('push'))->toThrow(InvalidArgumentException::class)
        ->and(rcpRow()->claimed_at)->toBeNull();
});

it('sends from the command on each enabled channel', function () {
    rcpAsk()->assertStatus(202);

    rcpAs('gms_worker', fn () => $this->artisan('gms:receipt-copies-send')
        ->expectsOutput('sms: claimed 1, sent 1, retried 0, failed 0.')
        ->expectsOutput('email: claimed 0, sent 0, retried 0, failed 0.')
        ->assertSuccessful()
        ->run());
});

it('never changes what was asked, never brings a copy back, and never deletes one', function () {
    rcpAsk()->assertStatus(202);

    expect(fn () => rcpAs('owner', fn () => DB::update("UPDATE messaging.receipt_copies SET channel = 'email' WHERE case_id = ?", [test()->case])))->toThrow(QueryException::class, 'only sent or given up')
        ->and(fn () => rcpAs('owner', fn () => DB::update("UPDATE messaging.receipt_copies SET contact_enc = 'v1.a.b.c' WHERE case_id = ?", [test()->case])))->toThrow(QueryException::class, 'only sent or given up')
        ->and(fn () => rcpAs('owner', fn () => DB::delete('DELETE FROM messaging.receipt_copies WHERE case_id = ?', [test()->case])))->toThrow(QueryException::class, 'never deleted')
        ->and(fn () => rcpAs('gms_worker', fn () => DB::select('SELECT messaging.record_receipt_copy(?::uuid, true)', [test()->case])))->toThrow(QueryException::class, 'not claimed');

    rcpSend();

    expect(fn () => rcpAs('owner', fn () => DB::update('UPDATE messaging.receipt_copies SET sent_at = NULL, given_up_at = clock_timestamp() WHERE case_id = ?', [test()->case])))->toThrow(QueryException::class, 'only sent or given up')
        ->and(fn () => rcpAs('gms_worker', fn () => DB::select('SELECT messaging.record_receipt_copy(?::uuid, true)', [test()->case])))->toThrow(QueryException::class, 'not claimed');
});

it('keeps the copies from the site, the staff and the sender except through the functions', function () {
    rcpAsk()->assertStatus(202);

    foreach (['gms_citizen', 'gms_staff', 'gms_worker'] as $role) {
        expect(fn () => rcpAs($role, fn () => DB::select('SELECT * FROM messaging.receipt_copies')))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => rcpAs('gms_citizen', fn () => DB::select("SELECT * FROM messaging.claim_receipt_copies(1, 'sms')")))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => rcpAs('gms_staff', fn () => DB::select("SELECT * FROM messaging.claim_receipt_copies(1, 'sms')")))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => rcpAs('gms_citizen', fn () => DB::select('SELECT messaging.record_receipt_copy(?::uuid, true)', [test()->case])))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => rcpAs('gms_worker', fn () => DB::select("SELECT citizen.request_receipt_copy(?::uuid, 'p', 'h', 'sms', 'a', 'b', 'c')", [test()->case])))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => rcpAs('gms_staff', fn () => DB::select("SELECT citizen.request_receipt_copy(?::uuid, 'p', 'h', 'sms', 'a', 'b', 'c')", [test()->case])))->toThrow(QueryException::class, 'permission denied');
});

it('lets D08 hold the receipt copy text, with :receipt only', function () {
    expect(rcpAs('owner', fn () => DB::scalar("SELECT config.message_template_variables('citizen.receipt_copy')::text")))->toBe('{receipt}')
        ->and(rcpAs('owner', fn () => DB::scalar("SELECT config.message_template_text_fits('citizen.receipt_copy', 'Receipt :receipt, case :tag')")))->toBeFalse()
        ->and(rcpAs('owner', fn () => DB::scalar("SELECT config.message_template_variables('letter.opening')::text")))->toBe('{date,reference}');
});
