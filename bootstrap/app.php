<?php

use App\Http\Middleware\CleanTextInput;
use App\Http\Middleware\GuardStaffSite;
use App\Http\Middleware\HoldStaffContextForLivewire;
use App\Http\Middleware\IdempotentCaseWrites;
use App\Http\Middleware\NormalizeLineBreaks;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RestrictStaffNetwork;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SendFormOnce;
use App\Http\Support\CitizenErrorPage;
use App\Support\Locale\Locales;
use App\Support\Site;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (Application $app): void {
            // One codebase, two sites (ADR-0020). Each deployment registers
            // only its own routes. A web request without a valid GMS_SITE
            // fails closed; console commands outside a deployment may run
            // without one. Tests boot like a web request.
            $site = $app->runningInConsole() && ! $app->runningUnitTests()
                ? Site::currentOrNull()
                : Site::current();

            // Staff pages: the network guard (architecture.md §6) and never
            // cached (port-list.md part 4).
            if ($site?->routeFile() !== null) {
                Route::middleware($site === Site::Staff ? ['web', RestrictStaffNetwork::class, NoStore::class] : ['web'])
                    ->group($site->routeFile());
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so that /up, errors and every site get the headers too.
        $middleware->append(SecurityHeaders::class);

        // The staff site's network guard before routing, so that the
        // routes packages add (Livewire uploads, Filament downloads, served
        // files, /up) are behind it too (issue #582; Q179).
        $middleware->append(GuardStaffSite::class);

        // Forwarded headers are believed only from the proxies listed in
        // config/trustedproxy.php, and only for the client address and the
        // scheme. Nothing else (host, port, prefix) is taken from them.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        // Only the host of this process's own APP_URL is served: links and
        // redirects are built from the Host header, and the citizen nginx
        // answers any host on 443 (issue #757; Q211). Laravel skips the
        // check in local and under tests.
        $middleware->trustHosts(subdomains: false);

        // The language cookie holds only a language code, read before the
        // session starts on "/" (i18n.md §1). Nothing secret to encrypt.
        $middleware->encryptCookies(except: [Locales::COOKIE]);

        // A PIN is taken exactly as typed: spaces at its ends are part of it.
        $middleware->trimStrings(except: ['pin']);

        // A line break counts as one character, as in the browser (issue #916).
        $middleware->append(NormalizeLineBreaks::class);

        // Every text input in one canonical form before any action reads it:
        // not UTF-8 is a 400; control, bidirectional and invisible characters
        // are removed; NFC (issue #1048; Q298).
        $middleware->append(CleanTextInput::class);

        // A form sent again, because its answer was lost, takes effect once
        // (screens A18-A24, A27b, A30; issue #934; Q272).
        $middleware->appendToGroup('web', SendFormOnce::class);

        // The API's case writes sent again with the same Idempotency-Key take
        // effect once (B07; issue #936; Q273).
        $middleware->appendToGroup('web', IdempotentCaseWrites::class);

        // A Livewire update on the staff site runs whole inside the staff
        // member's RLS context: Livewire runs SetStaffContext before it calls
        // the component (issue #1151).
        $middleware->appendToGroup('web', HoldStaffContextForLivewire::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // The citizen API's own answers are never kept (NoStore::json); an
        // answer built from an exception (a 422 naming the fields sent, a
        // 429, a 404) is not kept either (issue #830, ASVS V14.3).
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            if ($request->is('api/*')) {
                $response->headers->set('Cache-Control', 'no-store, private');
                $response->headers->set('Pragma', 'no-cache');
            }

            // A citizen page gets the site's own error page, in the
            // citizen's language (screen A31; issue #894; Q262).
            $response = CitizenErrorPage::replace($response, $e, $request);

            return $response;
        });
    })->create();
