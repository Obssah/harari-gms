<?php

use App\Actions\Translation\ManageReferenceTranslations;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| GET /api/v1/geography and /api/v1/referrals (issue #108), answered as the
| citizen database role. Synthetic places only; the translated names are
| samples, not approved translations.
*/

beforeEach(function () {
    $this->granter = $this->staff('Granter Api');
    $this->approver = $this->staff('Approver Api');

    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-API1', 'Woreda api', 'rural') RETURNING id");
    $this->kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-API1', 'Kebele api') RETURNING id", [$this->woreda]);
    $this->empty = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-API2', 'Woreda without kebeles', 'urban') RETURNING id");
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-API1', 'police', 'Sample police', 'Call 991', 'Every day')");

    // A translator and a reviewer for Oromo, to approve one woreda name.
    $people = [];
    foreach (['translator' => 'Translator Api', 'language_reviewer' => 'Reviewer Api'] as $role => $name) {
        $id = $this->staff($name);
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', 'om', ?, ?)",
            [$id, $role, $this->granter, $this->approver],
        );
        $people[$role] = StaffUser::findOrFail($id);
    }
    $manage = app(ManageReferenceTranslations::class);
    $manage->edit($people['translator'], 'directory.woredas', $this->woreda, 'name', 'om', 'Aanaa fakkeenyaa', null);
    $manage->approve($people['language_reviewer'], 'directory.woredas', $this->woreda, 'name', 'om', null);
});

/** A GET request answered as gms_citizen. */
function citizenGet(string $uri, array $headers = []): TestResponse
{
    return test()->asRole('gms_citizen', null, fn () => test()->getJson($uri, $headers));
}

it('lists woredas with their kebeles, each name with its language', function () {
    $response = citizenGet('/api/v1/geography?lang=om')
        ->assertOk()
        ->assertHeader('Content-Language', 'om');

    $woredas = collect($response->json('woredas'))->keyBy('code');

    expect($woredas['W-API1'])->toBe([
        'id' => $this->woreda,
        'code' => 'W-API1',
        'name' => 'Aanaa fakkeenyaa',
        'name_lang' => 'om',
        'kind' => 'rural',
        'kebeles' => [['id' => $this->kebele, 'code' => 'K-API1', 'name' => 'Kebele api', 'name_lang' => 'en']],
    ])->and($woredas['W-API2']['kebeles'])->toBe([]);
});

it('falls back to English where no translation is approved', function () {
    $woreda = collect(citizenGet('/api/v1/geography', ['Accept-Language' => 'am'])->assertHeader('Content-Language', 'am')->json('woredas'))
        ->firstWhere('code', 'W-API1');

    expect($woreda['name'])->toBe('Woreda api')->and($woreda['name_lang'])->toBe('en');
});

it('lists referral destinations', function () {
    $destination = collect(citizenGet('/api/v1/referrals?lang=en')->assertOk()->json('destinations'))->firstWhere('code', 'R-API1');

    expect($destination)->toBe([
        'code' => 'R-API1',
        'kind' => 'police',
        'name' => 'Sample police',
        'name_lang' => 'en',
        'contact' => 'Call 991',
        'hours' => 'Every day',
        'hours_lang' => 'en',
    ]);
});

it('lets caches keep reference data for five minutes, one copy per language', function (string $uri) {
    $response = citizenGet($uri)->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('Vary'))->toContain('Accept-Language')
        ->and($response->headers->getCookies())->toBe([]);
})->with(['/api/v1/geography', '/api/v1/referrals']);

it('refuses an unknown language with 422', function (string $uri) {
    citizenGet("{$uri}?lang=so")->assertStatus(422)->assertJsonStructure(['message']);
})->with(['/api/v1/geography', '/api/v1/referrals']);
