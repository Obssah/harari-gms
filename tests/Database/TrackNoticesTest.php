<?php

use Illuminate\Support\Facades\DB;

/*
| How the filer is told about the case, on the citizen site (screen A26;
| issue #872; Q251), with the proof the session holds. The rules are the
| API's; the page never shows a contact. Synthetic data only.
*/

const TNC_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TNC_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->proof = (string) $filed->json('proof');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TNC_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tncAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** A sealed contact for the case, as confidential filing stores it (synthetic ciphertext). */
function tncContact(string $channel): void
{
    tncAsOwner(fn () => DB::insert(
        "INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek) VALUES (?, ?, 'v1.c3ludGhldGlj.bm9uY2U.dGFn', 'contact-kek', 'synthetic-dek')",
        [test()->case, $channel],
    ));
}

/** The case's stored choices, read as the owner. */
function tncStored(): ?object
{
    return tncAsOwner(fn (): ?object => DB::selectOne(
        'SELECT array_to_json(channels)::text AS channels, discreet FROM messaging.notice_preferences WHERE case_id = ?',
        [test()->case],
    ));
}

/** Sends the form; the redirect lands on the page. */
function tncSave(array $data): string
{
    test()->post('/en/track/case/'.test()->case.'/notices', $data)
        ->assertRedirect(url('/en/track/case').'#notices-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('says it cannot tell an anonymous filer anything, and offers no form', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<div class="notices" id="notices-'.$this->case.'" data-case="notices">')
        ->and($html)->toContain('<p data-notices="none">'.e(__('track.notices.none', [], 'en')).'</p>')
        ->and($html)->not->toContain('data-notices="form"');
});

it('offers only the channels the case holds a contact for, never app push, and never shows the contact', function () {
    tncContact('sms');
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('data-notices="form"')
        ->and($html)->toContain('<input type="checkbox" name="channels[]" value="sms" >')
        ->and($html)->not->toContain('name="channels[]" value="email"')
        ->and($html)->not->toContain('name="channels[]" value="push"')
        ->and($html)->toContain('<input type="checkbox" name="discreet" value="1" >')
        ->and($html)->not->toContain('c3ludGhldGlj');
});

it('saves a channel, leaving discreet mode to follow the case until the filer changes it', function () {
    tncContact('sms');
    tncContact('email');

    $html = tncSave(['channels' => ['sms']]);
    expect($html)->toContain('data-notices="saved"')
        ->and($html)->toContain('value="sms" checked')
        ->and(tncStored())->channels->toBe('["sms"]')->discreet->toBeNull();

    tncSave(['channels' => ['sms', 'email'], 'discreet' => '1']);
    expect(tncStored())->channels->toBe('["email","sms"]')->discreet->toBeTrue();

    $html = tncSave(['channels' => []]);
    expect($html)->toContain('<input type="checkbox" name="discreet" value="1" >')
        ->and(tncStored())->channels->toBe('[]')->discreet->toBeFalse();
});

it('keeps app push as the app set it', function () {
    tncContact('sms');
    $this->putJson('/api/v1/cases/'.$this->case.'/notices', ['channels' => ['push']], ['Authorization' => 'Bearer '.$this->proof])->assertOk();

    tncSave(['channels' => ['sms']]);
    expect(tncStored()->channels)->toBe('["push","sms"]');

    tncSave([]);
    expect(tncStored()->channels)->toBe('["push"]');
});

it('cancels queued notices that are not discreet once discreet mode goes on', function () {
    tncContact('sms');
    tncSave(['channels' => ['sms']]);
    $outbox = tncAsOwner(fn (): string => (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, available_at)
         VALUES (?, 'sms', 'citizen.notice.generic', 'en', '{t3}', clock_timestamp() + interval '1 hour') RETURNING id",
        [$this->case],
    ));

    tncSave(['channels' => ['sms'], 'discreet' => '1']);

    expect(tncAsOwner(fn () => DB::scalar('SELECT status FROM messaging.notification_outbox WHERE id = ?', [$outbox])))->toBe('cancelled');
});

it('says so when a channel cannot be used, and saves nothing', function () {
    tncContact('sms');
    $html = tncSave(['channels' => ['email']]);

    expect($html)->toContain('<p class="error" id="notices-'.$this->case.'-error" role="alert">'.e(__('track.notices.invalid', [], 'en')).'</p>')
        ->and(tncStored())->toBeNull();
});

it('drops anything that is not a channel the page offers', function () {
    tncContact('sms');
    tncSave(['channels' => ['sms', 'telegram', ['x']]]);

    expect(tncStored()->channels)->toBe('["sms"]');
});

it('takes nothing for a case this session has not opened', function () {
    $this->post('/en/track/case/00000000-0000-7000-8000-00000000f0f2/notices', ['channels' => ['sms']])
        ->assertRedirect(url('/en/track/case'));
});
