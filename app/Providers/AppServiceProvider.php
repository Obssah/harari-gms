<?php

namespace App\Providers;

use App\Support\Health\HealthChecks;
use App\Support\Locale\FallbackTranslator;
use App\Support\Locale\GmsMessageSelector;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The GMS fallback chain (har → am → en, om → en, am → en) and empty
        // strings counted as missing (i18n.md §2).
        $this->app->extend('translator', function (Translator $translator): FallbackTranslator {
            $gms = new FallbackTranslator($translator->getLoader(), $translator->getLocale());
            $gms->setFallback($translator->getFallback());
            // Plural rules for har, which Laravel lacks (i18n.md §3.4, A26).
            $gms->setSelector(new GmsMessageSelector);

            return $gms;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        HealthChecks::register();
    }
}
