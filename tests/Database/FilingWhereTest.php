<?php

use App\Http\Controllers\Citizen\FilingWizard;
use App\Support\Assets;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Where and when, the optional step of filing on the citizen site (screen
| A10; issue #864; Q247): a woreda or one of its kebeles from the list, and
| a day by the Ethiopian calendar. Every request runs as gms_citizen;
| synthetic woredas, kebeles and texts only.
*/

const FWH_WOREDA = '0b7c4a10-5d6e-4f70-8a91-000000000a01';

const FWH_KEBELE = '0b7c4a10-5d6e-4f70-8a91-000000000a02';

const FWH_OTHER_WOREDA = '0b7c4a10-5d6e-4f70-8a91-000000000a03';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-FWH', 'Synthetic Jugol woreda', 'urban')", [FWH_WOREDA]);
    DB::insert("INSERT INTO directory.kebeles (id, woreda_id, code, name) VALUES (?, ?, 'K-FWH', 'Synthetic kebele 01')", [FWH_KEBELE, FWH_WOREDA]);
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-FWH-2', 'Synthetic Sofi woreda', 'rural')", [FWH_OTHER_WOREDA]);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** The first two steps, as an anonymous filer. */
function fwhStart(): void
{
    test()->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    test()->post('/en/file/online/what', ['description' => 'Synthetic: the water office cut our supply without notice.', 'description_language' => 'en'])
        ->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
}

/** The key the last step gives its send form (A14; Q270). */
function fwhKey(): string
{
    test()->get('/en/file/online/review');

    return (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
}

/** Tomorrow in Addis Ababa, as the three parts of an Ethiopian date. @return array<string, string> */
function fwhTomorrow(): array
{
    $tomorrow = app(EthiopianCalendar::class)->toEthiopian(CarbonImmutable::now(EthiopianCalendar::timezone())->addDay());

    return ['day' => (string) $tomorrow->day, 'month' => (string) $tomorrow->month, 'year' => (string) $tomorrow->year];
}

/** The newest case, read as the owner. */
function fwhCase(): object
{
    DB::statement('RESET ROLE');
    try {
        return DB::selectOne('SELECT * FROM cases.cases ORDER BY created_at DESC LIMIT 1');
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

it('comes after what happened, lists each woreda with its kebeles, and warns an anonymous filer', function () {
    $this->get('/en/file/online/where')->assertRedirect('/en/file/online/what');
    fwhStart();
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/where');

    $html = (string) $this->get('/en/file/online/where')->assertOk()->getContent();

    expect($html)->toContain('<li data-step="where" aria-current="step">')
        ->toContain('data-filing="where-anonymous"')
        ->toContain('<optgroup label="Synthetic Jugol woreda">')
        ->toContain('<option value="W:'.FWH_WOREDA.'" lang="en">Somewhere in Synthetic Jugol woreda</option>')
        ->toContain('<option value="K:'.FWH_KEBELE.'" lang="en">Synthetic kebele 01</option>')
        ->toContain('<option value="W:'.FWH_OTHER_WOREDA.'" lang="en">')
        ->toContain('<option value="13">Pagume</option>')
        ->not->toMatch('#<script(?! src="'.preg_quote(Assets::url('js/citizen.js'), '#').'")#');
});

it('files with the kebele, its woreda and the Gregorian day of the Ethiopian date chosen', function () {
    fwhStart();
    // 1 Meskerem 2018 is 11 September 2025.
    $this->post('/en/file/online/where', ['place' => 'K:'.FWH_KEBELE, 'day' => '1', 'month' => '1', 'year' => '2018'])
        ->assertRedirect('/en/file/online/review');

    $review = (string) $this->get('/en/file/online/review')->getContent();
    expect($review)->toContain('<dd lang="en">Synthetic kebele 01, Synthetic Jugol woreda</dd>')
        ->toContain('href="'.route('citizen.filing.where').'"');

    // Going back shows the choices made.
    $where = (string) $this->get('/en/file/online/where')->getContent();
    expect($where)->toContain('<option value="K:'.FWH_KEBELE.'" lang="en" selected>')
        ->toContain('<option value="2018" selected>');

    $this->post('/en/file/online/send', ['pin' => '492107', 'pin_confirmation' => '492107', 'consent' => '1', 'send_key' => fwhKey()])->assertRedirect('/en/file/online/receipt');
    $case = fwhCase();
    expect($case->woreda_id)->toBe(FWH_WOREDA)
        ->and($case->kebele_id)->toBe(FWH_KEBELE)
        ->and($case->incident_date)->toBe('2025-09-11');
});

it('files with a whole woreda and no day, or with neither', function (string $place, ?string $woreda) {
    fwhStart();
    $this->post('/en/file/online/where', ['place' => $place])->assertRedirect('/en/file/online/review');

    $review = (string) $this->get('/en/file/online/review')->getContent();
    expect(substr_count($review, '<dd>Not given</dd>'))->toBe($woreda === null ? 2 : 1);

    $this->post('/en/file/online/send', ['pin' => '492107', 'pin_confirmation' => '492107', 'consent' => '1', 'send_key' => fwhKey()])->assertRedirect('/en/file/online/receipt');
    $case = fwhCase();
    expect($case->woreda_id)->toBe($woreda)
        ->and($case->kebele_id)->toBeNull()
        ->and($case->incident_date)->toBeNull();
})->with([
    'a whole woreda' => ['W:'.FWH_OTHER_WOREDA, FWH_OTHER_WOREDA],
    'neither' => ['', null],
]);

it('refuses a place not in the list, half a date, a day the month lacks and a day still to come', function (array $input, string $field, string $message) {
    fwhStart();
    $this->from('/en/file/online/where')->post('/en/file/online/where', $input)->assertRedirect('/en/file/online/where');

    $html = (string) $this->get('/en/file/online/where')->getContent();
    expect($html)->toContain(e($message))
        ->toContain('id="'.$field.'" name="'.$field.'"')
        ->and(session('citizen_filing'))->not->toHaveKey('where_done');
    $this->get('/en/file/online/review')->assertRedirect('/en/file/online/where');
})->with([
    'unknown place' => [['place' => 'K:0b7c4a10-5d6e-4f70-8a91-0000000000ff'], 'place', 'This woreda, kebele or category is not known. Choose it again from the list.'],
    'half a date' => [['day' => '5', 'month' => '3'], 'day', 'Choose the day, the month and the year, and a day the month has, or leave all three empty.'],
    'Pagume 6 in a common year' => [['day' => '6', 'month' => '13', 'year' => '2017'], 'day', 'Choose the day, the month and the year, and a day the month has, or leave all three empty.'],
    'tomorrow' => [fn (): array => fwhTomorrow(), 'day', 'That day has not come yet. Choose today or an earlier day.'],
]);
