<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Citizen\FaydaSignIn;
use App\Adapters\Fayda\FakeFaydaClient;
use App\Ports\FaydaClient;
use Illuminate\Support\Facades\DB;

/*
| The citizen flags of D13 do what they name (issue #965; Q93): while
| public.statistics is off there is no statistics page, no API answer and
| no link to them; while citizen.fayda_sign_in is off Fayda is not offered
| and not started. Both flags are off at launch. Synthetic data only.
*/

function cflTurnOn(string $key): void
{
    DB::update(
        'UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = ?',
        [test()->staff('Administrator Cfl'), $key],
    );
}

beforeEach(function () {
    config([
        'gms.proof_of_work.mode' => 'off',
        'gms.fayda.redirect_uri' => 'et.gov.harari.gms://sign-in/fayda',
        'gms.fayda.web_redirect_uri' => 'https://gms.example.et/fayda/return',
    ]);
    app()->instance(FaydaClient::class, new FakeFaydaClient);
});

it('starts with both flags off, and reads them as the citizen role', function () {
    test()->asRole('gms_citizen', null, function () {
        $flags = app(CitizenFlags::class);

        expect($flags->on(CitizenFlags::STATISTICS))->toBeFalse()
            ->and($flags->on(CitizenFlags::FAYDA_SIGN_IN))->toBeFalse()
            ->and($flags->on('no.such.flag'))->toBeFalse();
    });
});

it('has no statistics page, API answer or link while public.statistics is off', function () {
    test()->asRole('gms_citizen', null, function () {
        $this->get('/en/statistics')->assertNotFound();
        $this->getJson('/api/v1/statistics')->assertNotFound()
            ->assertExactJson(['message' => __('api.statistics.off', [], 'en')]);

        foreach (['/en/emergency', '/en/stories', '/en/open-data'] as $page) {
            expect((string) $this->get($page)->assertOk()->getContent())->not->toContain(url('/en/statistics'));
        }
    });
});

it('shows the statistics, the API answer and the links once public.statistics is on', function () {
    cflTurnOn(CitizenFlags::STATISTICS);

    test()->asRole('gms_citizen', null, function () {
        $this->get('/en/statistics')->assertOk();
        $this->getJson('/api/v1/statistics')->assertOk();

        foreach (['/en/emergency', '/en/stories', '/en/open-data'] as $page) {
            expect((string) $this->get($page)->assertOk()->getContent())->toContain(url('/en/statistics'));
        }
    });
});

it('neither offers nor starts Fayda sign-in while citizen.fayda_sign_in is off, even when set up', function () {
    test()->asRole('gms_citizen', null, function () {
        expect(app(FaydaSignIn::class)->offered())->toBeFalse()
            ->and((string) $this->get('/en/sign-in')->assertOk()->getContent())->not->toContain('data-account="fayda-form"');

        $this->postJson('/api/v1/sign-in/fayda', ['use_verified_name' => false])
            ->assertStatus(503)->assertJsonPath('message', __('api.sign_in.fayda_unavailable', [], 'en'));
        $this->post('/en/sign-in/fayda')->assertRedirect(route('citizen.sign-in', ['locale' => 'en']));
    });
});

it('offers Fayda sign-in once citizen.fayda_sign_in is on', function () {
    cflTurnOn(CitizenFlags::FAYDA_SIGN_IN);

    test()->asRole('gms_citizen', null, function () {
        expect(app(FaydaSignIn::class)->offered())->toBeTrue()
            ->and((string) $this->get('/en/sign-in')->assertOk()->getContent())->toContain('data-account="fayda-form"');
        $this->postJson('/api/v1/sign-in/fayda', ['use_verified_name' => false])->assertOk();
    });
});
