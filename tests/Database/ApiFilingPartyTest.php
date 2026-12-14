<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The filer names whom the grievance is about from the app (screen A09;
| ADR-0035 part b; issue #948): GET /api/v1/offices lists the offices and
| the officials an administrator listed for filers, and POST /api/v1/cases
| takes the choice as `party`. Answered as the citizen database role;
| parties read as the owner. Synthetic offices, officials and complaints;
| the translated title is a sample, not an approved translation.
*/

/** @var array<string, string> */
const APF_FILING = [
    'description' => 'Synthetic: the licensing clerk asked for a payment to stamp my form.',
    'description_language' => 'en',
    'pin' => '492107',
];

function apfOffice(string $code, bool $active = true): string
{
    return (string) DB::scalar('INSERT INTO directory.offices (code, name, active) VALUES (?, ?, ?) RETURNING id', [$code, 'Synthetic office '.$code, $active]);
}

function apfPosition(string $office, string $code, int $rank, string $title = 'Synthetic post', bool $active = true): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);

    return (string) DB::scalar(
        'INSERT INTO directory.positions (unit_id, code, title, rank, active) VALUES (?, ?, ?, ?, ?) RETURNING id',
        [$unit, $code, $title, $rank, $active],
    );
}

function apfOfficial(string $position, string $name, bool $shown = true, bool $active = true): string
{
    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, shown_to_citizens, active) VALUES (?, ?, ?, ?) RETURNING id',
        [$position, $name, $shown, $active],
    );
}

/** A request answered as gms_citizen. */
function apfAsCitizen(Closure $request): TestResponse
{
    return test()->asRole('gms_citizen', null, $request);
}

function apfFile(mixed $party): TestResponse
{
    return apfAsCitizen(fn () => test()->postJson('/api/v1/cases', APF_FILING + ['party' => $party]));
}

/**
 * Files as gms_citizen and reads the new case's parties as the owner, in a
 * savepoint that is rolled back.
 *
 * @param  array<string, mixed>  $body
 * @return list<array<string, mixed>>
 */
function apfFiledParties(array $body): array
{
    return test()->asRole('gms_citizen', null, function () use ($body): array {
        $case = test()->postJson('/api/v1/cases', $body)->assertCreated()->json('case_id');
        DB::statement('RESET ROLE');

        return array_map(fn (object $r): array => (array) $r, DB::select(
            'SELECT office_id, official_id, official_hint, added_by, added_by_citizen, added_role FROM cases.case_parties WHERE case_id = ?',
            [$case],
        ));
    });
}

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    $granter = $this->staff('Granter Apf');
    $approver = $this->staff('Approver Apf');

    $this->office = apfOffice('OFF-APF-A');
    $this->other = apfOffice('OFF-APF-B');
    $this->closed = apfOffice('OFF-APF-C', active: false);

    $head = apfPosition($this->office, 'HEAD', 9, 'Head of licensing');
    $clerk = apfPosition($this->office, 'CLERK', 2, 'Licensing clerk');
    $gone = apfPosition($this->office, 'GONE', 5, 'Closed post', active: false);
    $this->head = apfOfficial($head, 'Synthetic Head Apf');
    $this->clerk = apfOfficial($clerk, 'Synthetic Clerk Apf');
    $this->unlisted = apfOfficial($clerk, 'Synthetic Unlisted Apf', shown: false);
    $this->inactive = apfOfficial($clerk, 'Synthetic Former Apf', active: false);
    $this->inGone = apfOfficial($gone, 'Synthetic Gone Apf');
    $this->elsewhere = apfOfficial(apfPosition($this->other, 'HEAD', 9), 'Synthetic Elsewhere Apf');
    $this->inClosed = apfOfficial(apfPosition($this->closed, 'HEAD', 9), 'Synthetic Closed Apf');

    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.positions', ?, 'title', 'om', 'Sample om title', 'Head of licensing', 'approved', ?, ?, now())",
        [$head, $granter, $approver],
    );
});

it('lists the active offices, each with only its listed officials, the most senior first', function () {
    $offices = collect(apfAsCitizen(fn () => test()->getJson('/api/v1/offices?lang=en'))->assertOk()->json('offices'))->keyBy('id');

    expect($offices->keys()->all())->toContain($this->office, $this->other)->not->toContain($this->closed)
        ->and($offices[$this->office]['officials'])->toBe([
            ['id' => $this->head, 'display_name' => 'Synthetic Head Apf', 'position_title' => 'Head of licensing', 'position_title_lang' => 'en'],
            ['id' => $this->clerk, 'display_name' => 'Synthetic Clerk Apf', 'position_title' => 'Licensing clerk', 'position_title_lang' => 'en'],
        ])
        ->and(array_column($offices[$this->other]['officials'], 'id'))->toBe([$this->elsewhere])
        ->and(array_keys($offices[$this->office]))->toBe(['id', 'code', 'name', 'name_lang', 'woreda_id', 'woreda_name', 'woreda_name_lang', 'officials']);
});

it('gives the position title in the answer language when it has an approved translation, and caches per language', function () {
    $response = apfAsCitizen(fn () => test()->getJson('/api/v1/offices?lang=om'))->assertOk()->assertHeader('Content-Language', 'om');
    $office = collect($response->json('offices'))->firstWhere('id', $this->office);

    expect($office['officials'][0])->toMatchArray(['position_title' => 'Sample om title', 'position_title_lang' => 'om'])
        ->and($office['officials'][1])->toMatchArray(['position_title' => 'Licensing clerk', 'position_title_lang' => 'en'])
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language');
});

it('files with a listed official as the case first party, added by the citizen', function () {
    expect(apfFiledParties(APF_FILING + ['party' => ['office_id' => $this->office, 'official_id' => $this->clerk]]))->toBe([[
        'office_id' => $this->office, 'official_id' => $this->clerk, 'official_hint' => null,
        'added_by' => null, 'added_by_citizen' => true, 'added_role' => 'citizen',
    ]]);
});

it('files with the office alone, and a hint trimmed, when the filer does not know the name', function () {
    $hinted = apfFiledParties(APF_FILING + ['party' => ['office_id' => $this->office, 'hint' => '  The tall man at the second window.  ']]);
    $bare = apfFiledParties(APF_FILING + ['party' => ['office_id' => $this->office, 'official_id' => null, 'hint' => ' ']]);

    expect($hinted[0])->toMatchArray(['office_id' => $this->office, 'official_id' => null, 'official_hint' => 'The tall man at the second window.'])
        ->and($bare[0])->toMatchArray(['office_id' => $this->office, 'official_id' => null, 'official_hint' => null]);
});

it('files with no party as before', function (mixed $party) {
    expect(apfFiledParties($party === 'absent' ? APF_FILING : APF_FILING + ['party' => $party]))->toBe([]);
})->with(['absent' => ['absent'], 'null' => [null]]);

it('refuses an official who is not listed in that office, the same way whatever the reason, and files nothing', function (string $official) {
    $before = (int) DB::scalar('SELECT count(*) FROM cases.cases');

    apfFile(['office_id' => $this->office, 'official_id' => $this->{$official}])->assertUnprocessable()
        ->assertJsonValidationErrors(['party' => __('api.filing.party')]);

    expect((int) DB::scalar('SELECT count(*) FROM cases.cases'))->toBe($before);
})->with(['unlisted', 'inactive', 'inGone', 'elsewhere', 'inClosed']);

it('refuses an office the filer may not name', function (string $office) {
    $id = $office === 'unknown' ? '0193f7a1-2b3c-7d4e-8f50-6a7b8c9d0e1f' : $this->closed;

    apfFile(['office_id' => $id])->assertUnprocessable()->assertJsonValidationErrors(['party' => __('api.filing.party')]);
})->with(['unknown', 'closed']);

it('refuses a hint with an official, or a hint that is too long, on party.hint', function () {
    apfFile(['office_id' => $this->office, 'official_id' => $this->clerk, 'hint' => 'The one at the second window.'])->assertUnprocessable()
        ->assertJsonValidationErrors(['party.hint' => __('api.filing.party_hint')]);

    apfFile(['office_id' => $this->office, 'hint' => str_repeat('x', 301)])->assertUnprocessable()->assertJsonValidationErrors(['party.hint']);
});

it('refuses a party of the wrong shape', function (mixed $party, string $field) {
    apfFile($party)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'not an object' => ['OFF-APF-A', 'party'],
    'another key' => [['office_id' => '0193f7a1-2b3c-7d4e-8f50-6a7b8c9d0e1f', 'staff_user_id' => 'x'], 'party'],
    'no office' => [['official_id' => '0193f7a1-2b3c-7d4e-8f50-6a7b8c9d0e1f'], 'party.office_id'],
    'office not a uuid' => [['office_id' => 'OFF-APF-A'], 'party.office_id'],
    'official not a uuid' => [['office_id' => '0193f7a1-2b3c-7d4e-8f50-6a7b8c9d0e1f', 'official_id' => 7], 'party.official_id'],
    'hint not text' => [['office_id' => '0193f7a1-2b3c-7d4e-8f50-6a7b8c9d0e1f', 'hint' => ['x']], 'party.hint'],
]);
