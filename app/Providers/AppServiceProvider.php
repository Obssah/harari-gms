<?php

namespace App\Providers;

use App\Support\Locale\FallbackTranslator;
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

            return $gms;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
