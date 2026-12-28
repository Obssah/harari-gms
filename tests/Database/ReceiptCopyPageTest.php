<?php

use App\Http\Controllers\Citizen\FilingWizard;
use Illuminate\Support\Facades\DB;

/*
| One copy of the receipt by SMS or email from the receipt screen of the
| citizen site (screen A15; issue #882; notifications.md §5.4; Q141,
| Q256). The receipt comes from the session, never the form; the address
| is sealed for the sender only. A confidential filer who gave a phone or
| email when filing gets the copy without asking twice. Synthetic data
| only.
*/

const RCW_PIN = '492107';

const RCW_TEXT = 'Synthetic: the permit office kept my papers for three months without an answer.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function rcwAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** The key the review page gives its send form (A14; Q270). */
function rcwKey(): string
{
    test()->get('/en/file/online/review');

    return (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
}

/**
 * Files through the wizard and lands on the receipt screen; the case id.
 *
 * @param  array<string, string>  $how
 */
function rcwFile(array $how = ['mode' => 'anonymous']): string
{
    test()->post('/en/file/online', $how)->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => RCW_TEXT, 'description_language' => 'om'])->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    test()->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
    test()->post('/en/file/online/send', ['pin' => RCW_PIN, 'pin_confirmation' => RCW_PIN, 'consent' => '1', 'send_key' => rcwKey()])->assertRedirect('/en/file/online/receipt');

    return (string) rcwAsOwner(fn (): mixed => DB::scalar('SELECT id FROM cases.cases ORDER BY created_at DESC LIMIT 1'));
}

/** @return list<object{channel: string, sealed: bool}> */
function rcwCopies(string $case): array
{
    return rcwAsOwner(fn (): array => DB::select(
        'SELECT channel, (contact_enc IS NOT NULL AND receipt_enc IS NOT NULL AND wrapped_dek IS NOT NULL) AS sealed FROM messaging.receipt_copies WHERE case_id = ?',
        [$case],
    ));
}

function rcwPage(): string
{
    return (string) test()->get('/en/file/online/receipt')->assertOk()->getContent();
}

it('offers one copy by SMS or email on the receipt screen, with what it risks', function () {
    rcwFile();

    $page = rcwPage();

    expect($page)->toContain('data-filing="copy-form"')
        ->and($page)->toContain('action="'.e(route('citizen.filing.copy')).'"')
        ->and($page)->toContain('name="channel" value="sms"')
        ->and($page)->toContain('name="channel" value="email"')
        ->and($page)->toContain(e(__('filing.copy.warn')))
        ->and($page)->not->toContain('name="receipt"');
});

it('asks for the copy with the receipt from the session, sealed, and says it will come', function () {
    $case = rcwFile();

    $this->post('/en/file/online/receipt/copy', ['channel' => 'sms', 'contact' => ' 0911 22 33 44 '])
        ->assertRedirect(route('citizen.filing.receipt').'#copy');

    expect(rcwCopies($case))->toEqual([(object) ['channel' => 'sms', 'sealed' => true]]);
    $page = rcwPage();
    expect($page)->toContain('data-filing="copied"')
        ->and($page)->toContain(e(__('filing.copy.sent.sms')))
        ->and($page)->not->toContain('data-filing="copy-form"')
        ->and($page)->not->toContain('0911');

    // The session never keeps the address.
    expect(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('0911')->not->toContain('911223344');

    // Asking again does nothing more.
    $this->post('/en/file/online/receipt/copy', ['channel' => 'email', 'contact' => 'filer@example.org'])->assertRedirect(route('citizen.filing.receipt').'#copy');
    expect(rcwCopies($case))->toHaveCount(1);
});

it('asks again for a channel, an address, or an address that is not one, and keeps what was typed', function (array $form, string $error) {
    $case = rcwFile();

    $this->post('/en/file/online/receipt/copy', $form)->assertRedirect(route('citizen.filing.receipt').'#copy');

    expect(rcwCopies($case))->toBe([]);
    $page = rcwPage();
    expect($page)->toContain(e(__($error)));
    if (($form['contact'] ?? '') !== '') {
        expect($page)->toContain('value="'.e(trim($form['contact'])).'"');
    }
})->with([
    'no channel' => [['contact' => '0911223344'], 'filing.copy.channel_needed'],
    'an unknown channel' => [['channel' => 'push', 'contact' => '0911223344'], 'filing.copy.channel_needed'],
    'no address' => [['channel' => 'sms', 'contact' => '  '], 'filing.copy.contact_needed'],
    'not a phone' => [['channel' => 'sms', 'contact' => '12345'], 'filing.copy.contact_sms'],
    'not an email' => [['channel' => 'email', 'contact' => 'not-an-address'], 'filing.copy.contact_email'],
]);

it('sends no copy in discreet mode, and says it cannot now', function () {
    $case = rcwFile();
    rcwAsOwner(fn () => DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels, discreet) VALUES (?, '{sms}', true)", [$case]));

    $this->post('/en/file/online/receipt/copy', ['channel' => 'sms', 'contact' => '0911223344'])
        ->assertSessionHasErrors(['copy' => __('filing.copy.not_now')]);

    expect(rcwCopies($case))->toBe([]);
});

it('sends no copy once the filer has left the case, or the receipt screen has closed', function () {
    $case = rcwFile();
    $this->post('/en/track/leave');

    $this->post('/en/file/online/receipt/copy', ['channel' => 'sms', 'contact' => '0911223344'])
        ->assertRedirect();
    expect(rcwCopies($case))->toBe([]);

    $this->flushSession();
    $this->post('/en/file/online/receipt/copy', ['channel' => 'sms', 'contact' => '0911223344'])
        ->assertRedirect(route('citizen.filing.how'));
    expect(rcwCopies($case))->toBe([]);
});

it('sends the copy at once to a confidential filer who gave a phone when filing', function () {
    $case = rcwFile(['mode' => 'confidential', 'name' => 'Synthetic Filer', 'contact_channel' => 'sms', 'contact' => '0911000000']);

    expect(rcwCopies($case))->toEqual([(object) ['channel' => 'sms', 'sealed' => true]]);
    $page = rcwPage();
    expect($page)->toContain(e(__('filing.copy.sent.sms')))
        ->and($page)->not->toContain('data-filing="copy-form"');
});

it('sends no copy to a confidential filer who gave no contact, and offers it on the receipt screen', function () {
    $case = rcwFile(['mode' => 'confidential', 'name' => 'Synthetic Filer']);

    expect(rcwCopies($case))->toBe([]);
    expect(rcwPage())->toContain('data-filing="copy-form"');
});

it('asks a filer who asked for no copy to copy the code or take a screenshot, at the end of the page (issue #1260)', function () {
    rcwFile();

    $page = rcwPage();
    expect($page)->toContain('data-filing="keep"')
        ->and($page)->toContain(e(__('filing.receipt.keep')))
        ->and(strpos($page, 'data-filing="keep"'))->toBeGreaterThan(strpos($page, 'data-filing="copy-form"'))
        ->and(strpos($page, 'data-filing="keep"'))->toBeLessThan(strpos($page, 'data-filing="done"'));

    // Once a copy is on its way, the page says so instead.
    $this->post('/en/file/online/receipt/copy', ['channel' => 'email', 'contact' => 'filer@example.invalid']);
    expect(rcwPage())->toContain('data-filing="copied"')
        ->not->toContain('data-filing="keep"');
});

it('does not ask a confidential filer who gave an email when filing to copy the code', function () {
    rcwFile(['mode' => 'confidential', 'name' => 'Synthetic Filer', 'contact_channel' => 'email', 'contact' => 'filer@example.invalid']);

    expect(rcwPage())->toContain(e(__('filing.copy.sent.email')))
        ->not->toContain('data-filing="keep"');
});

it('offers the copy by email only while SMS is paused, and sends it (issue #1260)', function () {
    rcwAsOwner(fn () => DB::update("UPDATE config.channel_settings SET paused = true WHERE channel = 'sms'"));
    $case = rcwFile();

    $page = rcwPage();
    expect($page)->not->toContain('value="sms"')
        ->and($page)->not->toContain('type="radio" name="channel"')
        ->and($page)->toContain('<input type="hidden" name="channel" value="email">')
        ->and($page)->toContain(e(__('filing.copy.title_email')))
        ->and($page)->not->toContain(e(__('filing.copy.title')))
        ->and($page)->toContain(e(__('filing.copy.text_email')))
        ->and($page)->toContain(e(__('filing.copy.warn_email')))
        ->and($page)->toContain('<label for="copy-contact">'.e(__('filing.how.contact_email')).'</label>')
        ->and($page)->toContain('id="copy-contact" name="contact" type="email"')
        ->and($page)->toContain('data-filing="keep"');

    $this->post('/en/file/online/receipt/copy', ['channel' => 'email', 'contact' => 'filer@example.invalid'])
        ->assertRedirect(route('citizen.filing.receipt').'#copy');
    expect(rcwCopies($case))->toEqual([(object) ['channel' => 'email', 'sealed' => true]]);
});
