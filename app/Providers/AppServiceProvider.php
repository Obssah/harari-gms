<?php

namespace App\Providers;

use App\Actions\Audit\RecordRateLimitReached;
use App\Actions\Citizen\CitizenFlags;
use App\Events\RateLimitReached;
use App\Support\Database\HeldStaffContext;
use App\Support\Health\HealthChecks;
use App\Support\Locale\FallbackTranslator;
use App\Support\Locale\GmsMessageSelector;
use App\Support\Logging\ScrubbingLogProcessor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Illuminate\View\View as ViewInstance;
use PDOException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per request: a Livewire update's staff context (issue #1151).
        $this->app->scoped(HeldStaffContext::class);

        // The GMS fallback chain (har → am → en, om → en, am → en) and empty
        // strings counted as missing (i18n.md §2).
        $this->app->extend('translator', function (Translator $translator): FallbackTranslator {
            $gms = new FallbackTranslator($translator->getLoader(), $translator->getLocale());
            $gms->setFallback($translator->getFallback());
            // Plural rules for har, which Laravel lacks (i18n.md §3.4, A26).
            $gms->setSelector(new GmsMessageSelector);

            return $gms;
        });

        // Every log channel scrubs what it writes (ADR-0015; threat model
        // TM-1.1): Laravel adds this processor to each channel it builds.
        $this->app->extend(ContextLogProcessor::class, fn (ContextLogProcessor $inner): ScrubbingLogProcessor => new ScrubbingLogProcessor($inner));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        HealthChecks::register();

        // The links to the statistics page, only while the D13 flag
        // public.statistics is on (Q93; issue #965). A page drawn while the
        // database cannot answer, such as an error page, shows no link.
        View::composer(['components.citizen.layout', 'citizen.stories', 'citizen.open-data'], function (ViewInstance $view): void {
            try {
                $shown = app(CitizenFlags::class)->on(CitizenFlags::STATISTICS);
            } catch (QueryException|PDOException) {
                $shown = false;
            }
            $view->with('statisticsShown', $shown);
        });

        // The citizen API's backstop limits (issue #110; ADR-0014). The
        // edge limits each client; the citizen site never sees the client's
        // address (architecture.md §4.1 rule 8), so these count all requests
        // to a route together and only stop a flood the edge let through.
        foreach (['citizen-filing' => 'filing_per_minute', 'citizen-receipt' => 'receipt_per_minute', 'citizen-case' => 'case_per_minute', 'citizen-letter-check' => 'letter_check_per_minute', 'citizen-sign-in' => 'sign_in_per_minute', 'citizen-challenge' => 'challenge_per_minute', 'citizen-desk-display' => 'desk_display_per_minute'] as $name => $setting) {
            RateLimiter::for($name, fn (): Limit => Limit::perMinute((int) config("gms.rate_limits.{$setting}"))
                ->by($name)
                ->response(function (Request $request, array $headers) use ($name) {
                    // A refusal is an audit event (ASVS V16.3.3; Q233).
                    event(new RateLimitReached($name, $request->route()?->getName()));

                    // A citizen web page gets a page, not JSON (issue #848; Q239); the desk display's
                    // enrol and receipt calls are read by its script and keep JSON.
                    $route = (string) $request->route()?->getName();
                    if (str_starts_with($route, 'citizen.') && ! str_starts_with($route, 'citizen.desk-display.')) {
                        return response()->view('citizen.busy', [], 429, $headers);
                    }

                    return response()->json(['message' => __('api.error.too_many')], 429, $headers);
                }));
        }

        // CSP violation reports, one count per site like the citizen API's
        // backstop limits (issue #838). A flood is dropped with 429 and is
        // not an audit event: the reports come from no known caller (Q235).
        RateLimiter::for('csp-reports', fn (): Limit => Limit::perMinute((int) config('gms.rate_limits.csp_reports_per_minute'))
            ->by('csp-reports')
            ->response(fn (Request $request, array $headers) => response()->noContent(429, $headers)));

        // The SMS aggregator's webhook (ADR-0036 part a): one count for all its
        // calls. A flood is dropped with 429, which the aggregator retries.
        RateLimiter::for('sms-inbound', fn (): Limit => Limit::perMinute((int) config('gms.rate_limits.sms_inbound_per_minute'))
            ->by('sms-inbound')
            ->response(fn (Request $request, array $headers) => response()->noContent(429, $headers)));

        // The first refusal of each limiter in a minute goes in the audit
        // chain (ASVS V16.3.3; Q233).
        Event::listen(RateLimitReached::class, RecordRateLimitReached::class);

        // Outbound calls follow no redirect (ASVS V15.3.2; issue #779; Q220).
        // A service that answers with a redirect has its answer refused; the
        // app never sends a request, or a token, on to wherever it points.
        Http::globalOptions(['allow_redirects' => false]);
    }
}
