<?php

use App\Adapters\Fayda\FakeFaydaClient;
use App\Http\Controllers\Citizen\CitizenFaydaSignIn;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;
use App\Ports\FaydaClient;
use App\Support\Locale\Locales;
use Illuminate\Support\Facades\DB;

/*
| Sign in with Fayda on the citizen site (screen A05; issue #888; Q152,
| Q153, Q259), with the fake eSignet and as the citizen database role.
| Synthetic people only: the fake's code "fake:<sub>" signs that sub in.
*/

const WFS_WEB_RETURN = 'https://gms.example.et/fayda/return';

const WFS_APP_RETURN = 'et.gov.harari.gms://sign-in/fayda';

/** Turns citizen.fayda_sign_in on, as an administrator does in D13: the flag is off at launch (Q93). */
function wfsFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'citizen.fayda_sign_in'",
        [test()->staff('Administrator Wfs')],
    );
}

beforeEach(function () {
    wfsFlagOn();
    config([
        'gms.proof_of_work.mode' => 'off',
        'gms.fayda.redirect_uri' => WFS_APP_RETURN,
        'gms.fayda.web_redirect_uri' => WFS_WEB_RETURN,
    ]);
    app()->instance(FaydaClient::class, new FakeFaydaClient);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Starts on the web; the code and state the fake eSignet sends back. */
function wfsStart(bool $withName = false, string $locale = 'en'): array
{
    test()->post("/{$locale}/sign-in/fayda", $withName ? ['use_verified_name' => '1'] : [])
        ->assertRedirect(route('citizen.sign-in.fayda', ['locale' => $locale]));
    parse_str((string) parse_url(session(CitizenFaydaSignIn::FLOW)['url'], PHP_URL_QUERY), $query);

    return ['code' => (string) $query['code'], 'state' => (string) $query['state']];
}

function wfsAccount(): object
{
    DB::statement('RESET ROLE');
    $row = DB::selectOne('SELECT kind, preferred_locale, display_name_enc FROM identity.citizen_accounts ORDER BY created_at DESC LIMIT 1');
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $row;
}

it('offers Fayda on the sign-in page only when it is set up for the web', function () {
    expect((string) $this->get('/en/sign-in')->assertOk()->getContent())->toContain('data-account="fayda-form"')
        ->toContain('action="'.route('citizen.sign-in.fayda.start', ['locale' => 'en']).'"');

    config(['gms.fayda.web_redirect_uri' => null]);
    expect((string) $this->get('/en/sign-in')->getContent())->not->toContain('data-account="fayda"');
});

it('signs in with Fayda: the way out, eSignet back to the site, then My grievances', function () {
    $back = wfsStart(withName: true, locale: 'am');

    // The flow stays in the session; the page links to eSignet with the web address to come back to.
    $page = (string) $this->get('/am/sign-in/fayda')->assertOk()->getContent();
    $url = session(CitizenFaydaSignIn::FLOW)['url'];
    expect($url)->toStartWith(WFS_WEB_RETURN.'?')
        ->and($page)->toContain('href="'.e($url).'"')
        ->and($page)->toContain('rel="noreferrer"')
        ->and($page)->not->toContain(session(CitizenFaydaSignIn::FLOW)['flow']);

    $this->get('/fayda/return?'.http_build_query($back))->assertRedirect(route('citizen.account', ['locale' => 'am']));

    expect(session()->has(CitizenFaydaSignIn::FLOW))->toBeFalse()
        ->and(session(SignedInAccount::SESSION)['token'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(wfsAccount()->kind)->toBe('fayda')
        ->and(wfsAccount()->preferred_locale)->toBe('am')
        ->and(wfsAccount()->display_name_enc)->not->toBeNull();
    $this->get('/am/account')->assertOk()->assertSee('data-account="none"', false);
});

it('keeps no name when the citizen did not ask for it', function () {
    $back = wfsStart();
    $this->get('/fayda/return?'.http_build_query($back))->assertRedirect(route('citizen.account', ['locale' => 'en']));

    expect(wfsAccount()->display_name_enc)->toBeNull();
});

it('signs no one in for a return without this browser\'s flow, a wrong state or a refused code', function (Closure $query, string $error) {
    $back = wfsStart();
    $built = $query($back);
    // Without a flow there is no language to go back to: the site's default.
    $locale = 'en';
    if ($built === null) {
        $this->flushSession();
        $built = $back;
        $locale = Locales::default();
    }

    $this->get('/fayda/return?'.http_build_query($built))->assertRedirect(route('citizen.sign-in', ['locale' => $locale]));

    expect(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(session()->has(CitizenFaydaSignIn::FLOW))->toBeFalse();
    app()->setLocale($locale);
    expect((string) $this->get("/{$locale}/sign-in")->getContent())->toContain(e(__($error)));
})->with([
    'no flow in this browser' => [fn (array $back): ?array => null, 'api.sign_in.fayda_failed'],
    'a wrong state' => [fn (array $back): array => ['code' => $back['code'], 'state' => 'not-the-state'], 'api.sign_in.fayda_failed'],
    'a code eSignet refuses' => [fn (array $back): array => ['code' => 'not-a-fake-code', 'state' => $back['state']], 'api.sign_in.fayda_failed'],
    'no code' => [fn (array $back): array => ['state' => $back['state']], 'api.sign_in.fayda_failed'],
    'stopped on the Fayda site' => [fn (array $back): array => ['error' => 'access_denied', 'state' => $back['state']], 'account.fayda.cancelled'],
]);

it('says Fayda is not available, and makes no flow, when it is not set up', function () {
    config(['gms.fayda.web_redirect_uri' => null]);

    $this->post('/en/sign-in/fayda')->assertRedirect(route('citizen.sign-in', ['locale' => 'en']));

    expect(session()->has(CitizenFaydaSignIn::FLOW))->toBeFalse()
        ->and((string) $this->get('/en/sign-in')->getContent())->toContain(e(__('api.sign_in.fayda_unavailable')));
    $this->get('/en/sign-in/fayda')->assertRedirect(route('citizen.sign-in', ['locale' => 'en']));
});

it('lets the way out lapse after ten minutes', function () {
    $back = wfsStart();
    $this->travel(11)->minutes();

    $this->get('/en/sign-in/fayda')->assertRedirect(route('citizen.sign-in', ['locale' => 'en']));
    $this->get('/fayda/return?'.http_build_query($back))->assertRedirect(route('citizen.sign-in', ['locale' => Locales::default()]));
    expect(session()->has(SignedInAccount::SESSION))->toBeFalse();
});

it('exchanges the code with the address the flow was made for', function () {
    $recorder = new class implements FaydaClient
    {
        /** @var list<string> */
        public array $exchanged = [];

        public function isConfigured(): bool
        {
            return true;
        }

        public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string
        {
            return (new FakeFaydaClient)->authorizationUrl($flow, $redirectUri, $locale);
        }

        public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity
        {
            $this->exchanged[] = $redirectUri;

            return (new FakeFaydaClient)->exchange($code, $flow, $redirectUri);
        }
    };
    app()->instance(FaydaClient::class, $recorder);

    $back = wfsStart();
    $this->get('/fayda/return?'.http_build_query($back))->assertRedirect(route('citizen.account', ['locale' => 'en']));

    $app = $this->postJson('/api/v1/sign-in/fayda?lang=en', ['use_verified_name' => false])->assertOk();
    parse_str((string) parse_url((string) $app->json('authorization_url'), PHP_URL_QUERY), $query);
    $this->postJson('/api/v1/sign-in/fayda/verify?lang=en', ['flow' => $app->json('flow'), 'code' => $query['code'], 'state' => $query['state']])->assertOk();

    expect($app->json('authorization_url'))->toStartWith(WFS_APP_RETURN.'?')
        ->and($recorder->exchanged)->toBe([WFS_WEB_RETURN, WFS_APP_RETURN]);
});
