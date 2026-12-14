<?php

use App\Http\Controllers\Citizen\FilingWizard;
use Illuminate\Support\Facades\DB;

/*
| The office and the official, on the citizen site (screen A09; ADR-0035
| part c; issue #950): the where page offers the office, optional; with
| one, the next page offers its listed officials or "I don't know the
| name" with a hint, and the review, the filing and the receipt follow.
| Every request runs as gms_citizen; synthetic offices, officials and
| texts only.
*/

const FOS_OFFICE = '0b7c4a10-5d6e-4f70-8a91-000000000b01';

const FOS_OTHER_OFFICE = '0b7c4a10-5d6e-4f70-8a91-000000000b02';

const FOS_SEND = ['pin' => '492107', 'pin_confirmation' => '492107', 'consent' => '1'];

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-FOS-A', 'Synthetic licensing office')", [FOS_OFFICE]);
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-FOS-B', 'Synthetic water office')", [FOS_OTHER_OFFICE]);
    $unit = DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [FOS_OFFICE]);
    $head = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'HEAD', 'Head of licensing', 9) RETURNING id", [$unit]);
    $clerk = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'CLERK', 'Licensing clerk', 2) RETURNING id", [$unit]);
    $this->head = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic Head Fos', true) RETURNING id", [$head]);
    $this->clerk = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic Clerk Fos', true) RETURNING id", [$clerk]);
    $this->unlisted = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name) VALUES (?, 'Synthetic Unlisted Fos') RETURNING id", [$clerk]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** The steps up to where and when, as an anonymous filer. */
function fosStart(): void
{
    test()->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => 'Synthetic: the licensing clerk asked for a payment to stamp my form.', 'description_language' => 'en'])
        ->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
}

/** Sends the reviewed filing. */
function fosSend(): void
{
    test()->get('/en/file/online/review')->assertOk();
    test()->post('/en/file/online/send', FOS_SEND + ['send_key' => (string) (session(FilingWizard::DRAFT)['send_key'] ?? '')])
        ->assertRedirect('/en/file/online/receipt');
}

/** The newest case's parties, read as the owner. */
function fosParties(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT p.office_id, p.official_id, p.official_hint, p.added_by_citizen FROM cases.case_parties p
             WHERE p.case_id = (SELECT id FROM cases.cases ORDER BY created_at DESC LIMIT 1)',
        ));
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

it('offers the office on the where page, optional, and goes on to the review without one', function () {
    fosStart();
    $html = (string) $this->get('/en/file/online/where')->assertOk()->getContent();

    expect($html)->toContain('data-filing="office"')
        ->toContain('<option value="">It is not about one office, or I prefer not to say</option>')
        ->toContain('<option value="'.FOS_OFFICE.'" lang="en">Synthetic licensing office</option>');

    $this->post('/en/file/online/where', ['office' => ''])->assertRedirect('/en/file/online/review');
    $this->get('/en/file/online/official')->assertRedirect('/en/file/online/where');
    $review = (string) $this->get('/en/file/online/review')->getContent();
    expect($review)->toContain('<dd data-filing="review-office">Not given</dd>')->not->toContain('data-filing="review-official"');

    fosSend();
    expect(fosParties())->toBe([]);
});

it('refuses an office not in the list', function () {
    fosStart();

    $this->post('/en/file/online/where', ['office' => '0b7c4a10-5d6e-4f70-8a91-0000000000ff'])->assertRedirect('/en/file/online/where')
        ->assertSessionHasErrors(['office' => __('filing.who.office_unknown')]);
});

it('asks for the official once an office is chosen, listing only its listed officials, the most senior first', function () {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE])->assertRedirect('/en/file/online/official');
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/official');

    $html = (string) $this->get('/en/file/online/official')->assertOk()->getContent();

    expect($html)->toContain('<dd lang="en" data-filing="official-office">Synthetic licensing office</dd>')
        ->toContain('data-filing="official-excluded"')
        ->toContain('data-filing="official-unknown"')
        ->not->toContain('Synthetic Unlisted Fos')
        ->and(strpos($html, 'Synthetic Head Fos'))->toBeLessThan(strpos($html, 'Synthetic Clerk Fos'));
});

it('files with the official named, shows them on the review, and tells the filer they cannot see it', function () {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE]);
    $this->post('/en/file/online/official', ['official' => $this->clerk])->assertRedirect('/en/file/online/review');

    $review = (string) $this->get('/en/file/online/review')->getContent();
    expect($review)->toContain('<dd lang="en" data-filing="review-office">Synthetic licensing office</dd>')
        ->toContain('<dd data-filing="review-official">Synthetic Clerk Fos, <span lang="en">Licensing clerk</span></dd>');

    fosSend();
    expect(fosParties())->toBe([['office_id' => FOS_OFFICE, 'official_id' => $this->clerk, 'official_hint' => null, 'added_by_citizen' => true]])
        ->and((string) $this->get('/en/file/online/receipt')->getContent())->toContain('data-filing="excluded"');
});

it('files with the office and a hint when the filer does not know the name, and says nothing of exclusion on the receipt', function () {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE]);
    $this->post('/en/file/online/official', ['official' => FilingWizard::UNKNOWN_OFFICIAL, 'hint' => '  The man at window 3.  '])->assertRedirect('/en/file/online/review');

    $review = (string) $this->get('/en/file/online/review')->getContent();
    expect($review)->toContain('<dd data-filing="review-official">Name not known</dd>')
        ->toContain('<dd data-filing="review-hint">The man at window 3.</dd>');

    fosSend();
    expect(fosParties())->toBe([['office_id' => FOS_OFFICE, 'official_id' => null, 'official_hint' => 'The man at window 3.', 'added_by_citizen' => true]])
        ->and((string) $this->get('/en/file/online/receipt')->getContent())->not->toContain('data-filing="excluded"');
});

it('refuses no choice, an official not listed at the office, a hint with an official, and a hint too long', function (string $official, string $hint, string $field, string $message) {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE]);
    $official = match ($official) {
        'unlisted' => $this->unlisted,
        'clerk' => $this->clerk,
        default => $official,
    };

    $this->post('/en/file/online/official', ['official' => $official, 'hint' => $hint])->assertSessionHasErrors([$field => __($message)]);
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('official_done');
})->with([
    'nothing chosen' => ['', '', 'official', 'filing.official.choose'],
    'not listed' => ['unlisted', '', 'official', 'api.filing.party'],
    'hint with an official' => ['clerk', 'The man at window 3.', 'hint', 'api.filing.party_hint'],
    'hint too long' => [FilingWizard::UNKNOWN_OFFICIAL, str_repeat('x', 301), 'hint', 'api.filing.party_hint'],
]);

it('asks for the official again when the office changes, and forgets it when the office is taken away', function () {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE]);
    $this->post('/en/file/online/official', ['official' => $this->clerk]);

    $this->post('/en/file/online/where', ['office' => FOS_OFFICE])->assertRedirect('/en/file/online/review');
    $this->post('/en/file/online/where', ['office' => FOS_OTHER_OFFICE])->assertRedirect('/en/file/online/official');
    expect((string) $this->get('/en/file/online/official')->getContent())->toContain('data-filing="official-none-listed"');

    $this->post('/en/file/online/where', ['office' => ''])->assertRedirect('/en/file/online/review');
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('party_official_id');
    fosSend();
    expect(fosParties())->toBe([]);
});

it('sends the filer back to choose again when the official was taken off the list after they chose', function () {
    fosStart();
    $this->post('/en/file/online/where', ['office' => FOS_OFFICE]);
    $this->post('/en/file/online/official', ['official' => $this->clerk]);
    $this->get('/en/file/online/review');

    DB::statement('RESET ROLE');
    DB::update('UPDATE directory.officials SET shown_to_citizens = false WHERE id = ?', [$this->clerk]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    // The refusal aborts the test's transaction, as it ends the request's: a savepoint keeps the rest.
    DB::statement('SAVEPOINT fos_send');
    $this->post('/en/file/online/send', FOS_SEND + ['send_key' => (string) session(FilingWizard::DRAFT)['send_key']])
        ->assertRedirect('/en/file/online/where')->assertSessionHasErrors(['office' => __('filing.who.changed')]);
    DB::statement('ROLLBACK TO SAVEPOINT fos_send');
    expect(fosParties())->toBe([]);
});
