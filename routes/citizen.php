<?php

use App\Http\Controllers\Citizen\RedirectToPreferredLocale;
use App\Http\Middleware\NoIndexOutsideProduction;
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
