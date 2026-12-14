<?php

use App\Actions\Citizen\NamedOffice;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Support\Facades\DB;

/*
| The office the filer named, on the tracked case (screen A09; ADR-0035
| part c3; issue #954; Q279): on /api/v1 and the website, in the reader's
| language, with whether the official named is kept out, and never the
| official's name or the note about them. Synthetic offices, officials and
| complaints; requests run as gms_citizen.
*/

const NOF_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    $granter = $this->staff('Granter Nof');
    $approver = $this->staff('Approver Nof');
    $this->remover = $this->staff('Supervisor Nof');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-NOF', 'Synthetic Licensing Office Nof') RETURNING id");
    $unit = DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$this->office]);
    $position = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'CLERK', 'Licensing clerk', 2) RETURNING id", [$unit]);
    $this->official = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, shown_to_citizens) VALUES (?, 'Synthetic Clerk Nof', true) RETURNING id", [$position]);
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.offices', ?, 'name', 'om', 'Sample om office name', 'Synthetic Licensing Office Nof', 'approved', ?, ?, now())",
        [$this->office, $granter, $approver],
    );

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/**
 * Files a case on /api/v1 with $party: its id, proof and receipt.
 *
 * @return array{case: string, proof: string, receipt: string}
 */
function nofFile(?array $party): array
{
    $filed = test()->postJson('/api/v1/cases', [
        'description' => 'Synthetic: the licensing clerk asked for a payment to stamp my form.',
        'description_language' => 'en',
        'pin' => NOF_PIN,
    ] + ($party === null ? [] : ['party' => $party]))->assertCreated();

    return ['case' => (string) $filed->json('case_id'), 'proof' => (string) $filed->json('proof'), 'receipt' => (string) $filed->json('receipt')];
}

/** The case as /api/v1 gives it, in $lang. @return array<string, mixed> */
function nofView(array $filed, string $lang = 'en'): array
{
    $response = test()->getJson("/api/v1/cases/{$filed['case']}?lang={$lang}", ['Authorization' => 'Bearer '.$filed['proof']])->assertOk();
    expect((string) $response->getContent())->not->toContain('Synthetic Clerk Nof')->not->toContain('window 3');

    return $response->json();
}

it('gives the office named with an official, and that the official is kept out, never the official', function () {
    $filed = nofFile(['office_id' => $this->office, 'official_id' => $this->official]);

    expect(nofView($filed)['named_office'])->toBe(['name' => 'Synthetic Licensing Office Nof', 'name_lang' => 'en', 'official_excluded' => true]);
});

it('gives the office named with a note, in the reader\'s language where a translation is approved, never the note', function () {
    $filed = nofFile(['office_id' => $this->office, 'hint' => 'The man at window 3.']);

    expect(nofView($filed, 'om')['named_office'])->toBe(['name' => 'Sample om office name', 'name_lang' => 'om', 'official_excluded' => false])
        ->and(nofView($filed, 'am')['named_office'])->toMatchArray(['name' => 'Synthetic Licensing Office Nof', 'name_lang' => 'en']);
});

it('gives no office when the filer named none, nor one staff added', function () {
    $filed = nofFile(null);
    DB::statement('RESET ROLE');
    DB::insert('INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_role) VALUES (?, ?, ?, ?, ?)', [$filed['case'], $this->office, $this->official, $this->remover, 'supervisor']);
    DB::statement('SET LOCAL ROLE gms_citizen');

    expect(nofView($filed)['named_office'])->toBeNull();
});

it('says the official is no longer kept out once a supervisor removed the party', function () {
    $filed = nofFile(['office_id' => $this->office, 'official_id' => $this->official]);
    DB::statement('RESET ROLE');
    DB::update("UPDATE cases.case_parties SET removed_at = clock_timestamp(), removed_by = ?, remove_reason = 'Synthetic: named in error.' WHERE case_id = ?", [$this->remover, $filed['case']]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    expect(nofView($filed)['named_office'])->toMatchArray(['name' => 'Synthetic Licensing Office Nof', 'official_excluded' => false]);
});

it('answers only the holder of the case proof, alike for an unknown case', function () {
    $filed = nofFile(['office_id' => $this->office, 'official_id' => $this->official]);
    $other = nofFile(null);

    expect(fn () => app(NamedOffice::class)->find($filed['case'], $other['proof'], 'en'))->toThrow(CaseNotFound::class)
        ->and(fn () => app(NamedOffice::class)->find('00000000-0000-4000-8000-000000000000', $filed['proof'], 'en'))->toThrow(CaseNotFound::class);
});

it('shows the office and that the official is kept out on the tracked case, never the official', function () {
    $filed = nofFile(['office_id' => $this->office, 'official_id' => $this->official]);
    $plain = nofFile(null);

    $this->post('/en/track', ['receipt' => $filed['receipt'], 'pin' => NOF_PIN])->assertRedirect('/en/track/case');
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('data-case="office"')->toContain('<span lang="en">Synthetic Licensing Office Nof</span>')
        ->toContain('data-case="excluded"')->toContain(e(__('track.office_excluded', [], 'en')))
        ->not->toContain('Synthetic Clerk Nof');

    $this->post('/en/track', ['receipt' => $plain['receipt'], 'pin' => NOF_PIN])->assertRedirect('/en/track/case');
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->not->toContain('data-case="office"');
});
