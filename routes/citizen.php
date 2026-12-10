<?php

use App\Http\Controllers\Api\V1\AppStringsController;
use App\Http\Controllers\Api\V1\FileCaseController;
use App\Http\Controllers\Api\V1\GeographyController;
use App\Http\Controllers\Api\V1\OpenReceiptController;
use App\Http\Controllers\Api\V1\ReferralController;
use App\Http\Controllers\Citizen\RedirectToPreferredLocale;
use App\Http\Middleware\NoIndexOutsideProduction;
use App\Http\Middleware\SetApiLanguage;
use App\Http\Middleware\SetLocale;
use App\Support\Locale\Locales;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| Citizen site routes (GMS_SITE=citizen, ADR-0020, ADR-0021).
| Never registered on the staff site.
|
| Every page sits under its language: /har, /om, /am, /en (i18n.md §1).
| "/" sends the visitor to their language, with no session.
*/

Route::get('/', RedirectToPreferredLocale::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware(NoIndexOutsideProduction::class)
    ->name('citizen.root');

Route::prefix('{locale}')
    ->where(['locale' => implode('|', Locales::all())])
    ->middleware([SetLocale::class, NoIndexOutsideProduction::class])
    ->group(function (): void {
        Route::view('/', 'citizen.home')->name('citizen.home');
    });

/*
| The citizen API, /api/v1 (ADR-0021; docs/02-design/api/openapi.yaml).
| Stateless: no session, no cookies, no CSRF token. Each route here is an
| operation marked x-status "live" in the spec, and
| tests/Unit/OpenApiContractTest.php checks the two match.
*/

Route::prefix('api/v1')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->group(function (): void {
        // The language is in the path, so ?lang= and Accept-Language play no part.
        Route::get('i18n/{locale}', AppStringsController::class)->name('api.v1.app-strings');

        Route::middleware(SetApiLanguage::class)->group(function (): void {
            Route::get('geography', GeographyController::class)->name('api.v1.geography');
            Route::get('referrals', ReferralController::class)->name('api.v1.referrals');

            // Filing and receipts (issue #110): never cached, rate-limited.
            Route::post('cases', FileCaseController::class)->middleware('throttle:citizen-filing')->name('api.v1.cases.file');
            Route::post('receipts/open', OpenReceiptController::class)->middleware('throttle:citizen-receipt')->name('api.v1.receipts.open');
        });
    });
