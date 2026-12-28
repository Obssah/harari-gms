<?php

use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\ReceiptCopies;
use App\Domain\Messaging\ChannelPaused;
use App\Http\Controllers\Citizen\CitizenSignIn;
use Illuminate\Support\Facades\DB;

/*
| The citizen site and the app follow the SMS pause on the staff site's
| Channels page (D16; issue #1108; Q100): while SMS is paused they offer
| no sign-in by a phone code, no receipt copy by SMS and no SMS for
| updates, and refuse them. Requests run as gms_citizen; the pause is set
| as the owner. Synthetic numbers and names only.
*/

const SPZ_PHONE = '+251911000701';

const SPZ_CASE = '01939a5e-0000-7000-8000-000000000000';

function spzPause(bool $paused): void
{
    DB::statement('RESET ROLE');
    DB::update("UPDATE config.channel_settings SET paused = ? WHERE channel = 'sms'", [$paused]);
    DB::statement('SET LOCAL ROLE gms_citizen');
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

it('lets the citizen role ask whether SMS is open, and follows the pause', function () {
    expect(DB::scalar('SELECT citizen.sms_open()'))->toBeTrue()
        ->and(app(CitizenChannels::class)->contactChannels())->toBe(['sms', 'email'])
        ->and(app(CitizenChannels::class)->signInOffered())->toBeTrue();

    spzPause(true);

    expect(DB::scalar('SELECT citizen.sms_open()'))->toBeFalse()
        ->and(app(CitizenChannels::class)->contactChannels())->toBe(['email'])
        ->and(app(CitizenChannels::class)->signInOffered())->toBeTrue();
});

it('shows no phone form, says nothing of SMS and starts no code on the web while SMS is paused, and again once resumed', function () {
    spzPause(true);

    // The password form stays (ADR-0046; issue #1118): an account does not need SMS.
    $page = (string) $this->get('/en/sign-in')->assertOk()->getContent();
    expect($page)->toContain('data-account="password-form"')
        ->and($page)->not->toContain('data-account="sms-way"')
        ->and($page)->not->toContain('data-account="phone-form"')
        ->and($page)->not->toContain('data-account="code-form"')
        ->and($page)->not->toContain('data-account="sms-off"')
        ->and($page)->not->toContain(e(__('account.sign_in.sms_off', [], 'en')))
        ->and($page)->not->toContain(e(__('account.sign_in.sms_way', [], 'en')))
        ->and($page)->toContain(e(__('account.sign_in.track_link', [], 'en')));

    $this->post('/en/sign-in', ['phone' => SPZ_PHONE])
        ->assertRedirect(route('citizen.sign-in'))
        ->assertSessionHasErrors(['phone' => __('account.sign_in.sms_off', [], 'en')]);
    expect(session(CitizenSignIn::CHALLENGE))->toBeNull();

    spzPause(false);

    expect((string) $this->get('/en/sign-in')->getContent())->toContain('data-account="phone-form"');
    $this->post('/en/sign-in', ['phone' => SPZ_PHONE])->assertRedirect(route('citizen.sign-in.code'));
});

it('answers the app 503 for a phone code while SMS is paused', function () {
    spzPause(true);

    $this->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => SPZ_PHONE])
        ->assertStatus(503)
        ->assertJson(['message' => __('api.sms_off', [], 'en')]);
});

it('keeps the links to sign in, and offers no SMS for updates, while SMS is paused', function () {
    expect((string) $this->get('/en/track')->getContent())->toContain('data-track="sign-in"');
    $how = (string) $this->get('/en/file/online')->getContent();
    expect($how)->toContain('data-filing="sign-in"')
        ->and($how)->toContain('name="contact_channel" value="sms" checked');

    spzPause(true);

    expect((string) $this->get('/en/track')->assertOk()->getContent())->toContain('data-track="sign-in"');
    $how = (string) $this->get('/en/file/online')->assertOk()->getContent();
    // Email is then the only way, so the box asks for an email address and names no phone (issue #1260).
    expect($how)->toContain('data-filing="sign-in"')
        ->and($how)->not->toContain('value="sms"')
        ->and($how)->not->toContain('type="radio" name="contact_channel"')
        ->and($how)->toContain('<input type="hidden" name="contact_channel" value="email">')
        ->and($how)->toContain(e(__('filing.how.contact_hint_email', [], 'en')))
        ->and($how)->not->toContain(e(__('filing.how.contact_hint', [], 'en')))
        ->and($how)->toContain('<label for="contact">'.e(__('filing.how.contact_email', [], 'en')).'</label>')
        ->and($how)->toContain('id="contact" name="contact" type="email"');

    $this->from('/en/file/online')
        ->post('/en/file/online', ['mode' => 'confidential', 'name' => 'Synthetic Filer', 'contact_channel' => 'sms', 'contact' => '0911000000'])
        ->assertRedirect('/en/file/online')
        ->assertSessionHasErrors('contact_channel');
});

it('refuses a receipt copy by SMS while SMS is paused, and leaves email to the usual checks', function () {
    spzPause(true);
    $copies = app(ReceiptCopies::class);

    expect(fn () => $copies->request(SPZ_CASE, 'synthetic-proof', 'not a receipt', 'sms', SPZ_PHONE))->toThrow(ChannelPaused::class)
        ->and(fn () => $copies->request(SPZ_CASE, 'synthetic-proof', 'not a receipt', 'email', 'filer@example.invalid'))->toThrow(InvalidArgumentException::class);

    $this->withToken('synthetic-proof')
        ->postJson('/api/v1/cases/'.SPZ_CASE.'/receipt-copy?lang=en', ['receipt' => 'GMS-AAAA-BBBB-CCCC', 'channel' => 'sms', 'contact' => SPZ_PHONE])
        ->assertStatus(503)
        ->assertJson(['message' => __('api.sms_off', [], 'en')]);
});
