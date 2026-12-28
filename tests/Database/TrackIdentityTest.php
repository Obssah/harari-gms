<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Sealing your name on an anonymous case, on the citizen site (screen A23
| part b; issue #876; Q159, Q253), with the proof the session holds. The
| rules are the API's (SealCaseIdentity); the page never shows the name
| or contact back once sealed. Synthetic names, numbers and text only.
*/

const TID_PIN = '492107';

const TID_NAME = 'Synthetic Filer Tid';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TID_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TID_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tidAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Sends the form; the redirect lands on the page, whose HTML is returned. */
function tidSeal(array $data): string
{
    test()->post('/en/track/case/'.test()->case.'/identity', $data)
        ->assertRedirect(url('/en/track/case').'#identity-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

/** The case's identity as stored, read as the owner. */
function tidStored(): object
{
    return tidAsOwner(fn (): object => DB::selectOne(
        "SELECT c.identity_mode,
                (SELECT count(*) FROM identity.vault_entries v WHERE v.case_id = c.id) AS entries,
                (SELECT string_agg(v.name_enc || coalesce(v.represented_person_enc, ''), '') FROM identity.vault_entries v WHERE v.case_id = c.id) AS sealed,
                (SELECT string_agg(k.channel, ',') FROM identity.vault_contacts k WHERE k.case_id = c.id) AS contacts
           FROM cases.cases c WHERE c.id = ?",
        [test()->case],
    ));
}

it('offers an anonymous filer the form, saying it is one-way, with no represented person for their own case', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<div class="identity" id="identity-'.$this->case.'" data-case="identity">')
        ->and($html)->toContain('data-identity="form"')
        ->and($html)->toContain('action="'.route('citizen.track.identity', ['case' => $this->case]).'"')
        ->and($html)->toContain('data-identity="one-way"')
        ->and($html)->toContain('<input type="checkbox" name="understood" value="1" required>')
        ->and($html)->not->toContain('data-identity="represented"');
});

it('seals the name and contact, makes the case confidential, and never shows them back', function () {
    $html = tidSeal(['name' => '  '.TID_NAME.'  ', 'contact_channel' => 'sms', 'contact' => '0911 000 111', 'understood' => '1']);

    $stored = tidStored();
    expect($stored)->identity_mode->toBe('confidential')->entries->toBe(1)->contacts->toBe('sms')
        ->and($stored->sealed)->not->toContain('Synthetic')
        ->and($html)->toContain('data-identity="sealed"')
        ->and($html)->not->toContain('data-identity="form"')
        ->and($html)->not->toContain(TID_NAME)
        // The whole number, as typed and as stored: "0911" alone once
        // turned up inside a random token on the page.
        ->and($html)->not->toContain('0911 000 111')
        ->and($html)->not->toContain('911000111')
        // The sealed phone now lets the filer choose SMS notices (A26).
        ->and($html)->toContain('<input type="checkbox" name="channels[]" value="sms" >');

    // Next time, nothing to show: the case is no longer anonymous.
    expect((string) $this->get('/en/track/case')->getContent())->not->toContain('data-case="identity"');
});

it('seals a name alone, without a contact', function () {
    tidSeal(['name' => TID_NAME, 'contact_channel' => 'email', 'contact' => '', 'understood' => '1']);

    expect(tidStored())->identity_mode->toBe('confidential')->contacts->toBeNull();
});

it('asks for what is missing and puts back what was written, sealing nothing', function (array $data, string $key) {
    $html = tidSeal($data);

    expect($html)->toContain('<p class="error" id="identity-'.$this->case.'-error" role="alert">'.e(__($key, [], 'en')).'</p>')
        ->and(tidStored())->identity_mode->toBe('anonymous')->entries->toBe(0);
    if (trim($data['name']) !== '') {
        expect($html)->toContain('value="'.e(trim($data['name'])).'"');
    }
})->with([
    'no name' => [['name' => '  ', 'understood' => '1'], 'track.identity.name_needed'],
    'not confirmed' => [['name' => TID_NAME], 'track.identity.confirm_needed'],
    'a contact that is not a phone number' => [['name' => TID_NAME, 'contact_channel' => 'sms', 'contact' => 'not a phone', 'understood' => '1'], 'api.filing.identity'],
    'a name too long' => [['name' => str_repeat('a', 201), 'understood' => '1'], 'api.filing.identity'],
]);

it('takes a control character out of the name at the door and seals the rest (issue #1048)', function () {
    tidSeal(['name' => "Synthetic\u{0007}Name", 'understood' => '1']);

    expect(tidStored())->identity_mode->toBe('confidential')->entries->toBe(1);
});

it('needs the represented person on a representative\'s case, and seals it too', function () {
    tidAsOwner(fn () => DB::update("UPDATE cases.cases SET filed_by = 'representative' WHERE id = ?", [$this->case]));

    $html = (string) $this->get('/en/track/case')->getContent();
    expect($html)->toContain('data-identity="represented"');

    $html = tidSeal(['name' => TID_NAME, 'understood' => '1']);
    expect($html)->toContain(e(__('track.identity.represented_needed', [], 'en')))
        ->and(tidStored()->entries)->toBe(0);

    tidSeal(['name' => TID_NAME, 'represented' => 'Synthetic Relative', 'understood' => '1']);
    $stored = tidStored();
    expect($stored)->identity_mode->toBe('confidential')->entries->toBe(1)
        ->and($stored->sealed)->not->toContain('Synthetic');
});

it('offers nothing on a closed case, and says so if a form comes in anyway', function () {
    tidAsOwner(function (): void {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now(), state_changed_at = now() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });

    expect((string) $this->get('/en/track/case')->getContent())->not->toContain('data-case="identity"');

    $html = tidSeal(['name' => TID_NAME, 'understood' => '1']);
    expect($html)->toContain('data-identity="error"')
        ->and($html)->toContain(e(__('track.identity.closed', [], 'en')))
        ->and(tidStored())->identity_mode->toBe('anonymous');
});

it('offers nothing on a confidential case', function () {
    $this->flushSession();
    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TID_PIN,
        'confidential' => ['name' => TID_NAME],
    ])->assertCreated();
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TID_PIN])->assertRedirect('/en/track/case');

    expect((string) $this->get('/en/track/case')->getContent())->not->toContain('data-case="identity"');
});

it('takes nothing for a case this session has not opened', function () {
    $this->post('/en/track/case/00000000-0000-7000-8000-00000000f0f2/identity', ['name' => TID_NAME, 'understood' => '1'])
        ->assertRedirect(url('/en/track/case'));

    expect(tidStored())->identity_mode->toBe('anonymous');
});

it('says whether the case takes a name only with the case\'s proof, and only the citizen role may ask', function () {
    expect(fn () => DB::transaction(fn () => DB::select('SELECT * FROM citizen.case_takes_identity(?::uuid, ?)', [$this->case, 'not-the-proof'])))
        ->toThrow(QueryException::class, 'P0002');

    expect(tidAsOwner(fn (): array => array_map(
        fn (string $role): bool => (bool) DB::scalar("SELECT has_function_privilege(?, 'citizen.case_takes_identity(uuid, text)', 'EXECUTE')", [$role]),
        ['public', 'gms_staff', 'gms_worker', 'gms_citizen'],
    )))->toBe([false, false, false, true]);
});

it('asks for an email address only while SMS is paused, and seals it (issue #1260)', function () {
    tidAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = true WHERE channel = 'sms'"));

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain('<input type="hidden" name="contact_channel" value="email">')
        ->and($html)->not->toContain('value="sms"')
        ->and($html)->toContain(e(__('filing.how.contact_email')).'</label>')
        ->and($html)->toContain('name="contact" type="email"');

    tidSeal(['name' => TID_NAME, 'contact_channel' => 'email', 'contact' => 'filer@example.invalid', 'understood' => '1']);
    expect(tidStored()->contacts)->toBe('email');
});
