<?php

use App\Adapters\Fayda\EsignetClient;
use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
| Outbound calls follow no redirect (ASVS V15.3.2; issue #779; Q220). The
| app's HTTP client is set, for every call, not to follow a redirect: a
| service that answers 3xx has its answer refused, and nothing is sent on
| to the address it names, which could be an internal one (SSRF). Today
| only the Fayda client calls out over HTTP; a later client gets the same
| setting. Synthetic data only.
*/

const OBR_ESIGNET = 'https://esignet.example.test';
const OBR_INTERNAL = 'http://169.254.169.254/latest/meta-data';

function obrClient(): EsignetClient
{
    $path = tempnam(sys_get_temp_dir(), 'gms-fayda-');
    file_put_contents($path, EsignetClient::newKey());

    return new EsignetClient(['issuer' => OBR_ESIGNET, 'client_id' => 'sample-client', 'private_key_path' => $path, 'acr_values' => 'mosip:idp:acr:generated-code']);
}

/** A redirect from eSignet's configuration address to an internal one. */
function obrFakeRedirect(int $status): void
{
    Http::fake([
        OBR_ESIGNET.'/.well-known/openid-configuration' => Http::response('', $status, ['Location' => OBR_INTERNAL]),
        OBR_INTERNAL => Http::response([
            'issuer' => OBR_ESIGNET,
            'authorization_endpoint' => OBR_ESIGNET.'/authorize',
            'token_endpoint' => OBR_ESIGNET.'/token',
            'userinfo_endpoint' => OBR_ESIGNET.'/userinfo',
            'jwks_uri' => OBR_ESIGNET.'/jwks.json',
        ]),
    ]);
}

it('refuses an answer that redirects, and sends nothing on to where it points', function (int $status) {
    obrFakeRedirect($status);

    expect(fn () => obrClient()->authorizationUrl(FaydaFlow::start(false), 'https://citizen.gms.invalid/fayda/callback', 'en'))
        ->toThrow(FaydaException::class);
    Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), OBR_ESIGNET));
    Http::assertNotSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), OBR_INTERNAL));
})->with([301, 302, 303, 307, 308]);

it('sets every outbound call not to follow redirects', function () {
    expect(Http::acceptJson()->getOptions())->toMatchArray(['allow_redirects' => false])
        ->and(Http::asForm()->withToken('sample')->getOptions())->toMatchArray(['allow_redirects' => false]);
});

it('would follow the redirect without the setting, so the check is not blind', function () {
    Http::globalOptions([]);
    obrFakeRedirect(302);

    obrClient()->authorizationUrl(FaydaFlow::start(false), 'https://citizen.gms.invalid/fayda/callback', 'en');

    Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), OBR_INTERNAL));
});

it('makes every outbound HTTP call in app/ through Laravel\'s client, so the setting covers it', function () {
    $root = dirname(__DIR__, 2);
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $source = (string) file_get_contents($file->getPathname());
        if (preg_match('/\bcurl_init\b|new\s+\\\\?GuzzleHttp\\\\Client\b|\bfopen\s*\(\s*[\'"]https?:|file_get_contents\s*\(\s*[\'"]https?:/', $source) === 1) {
            $found[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    expect($found)->toBe([]);
});
