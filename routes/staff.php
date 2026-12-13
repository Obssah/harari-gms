<?php

use App\Http\Controllers\CspReportController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| Staff site routes (GMS_SITE=staff, ADR-0020, ADR-0022).
| Never registered on the citizen site. The staff panel registers its own
| routes (App\Providers\Filament\StaffPanelProvider) at the root of the
| staff host; plain routes added here get the network guard and no-store
| from bootstrap/app.php.
*/

// Content-Security-Policy violations from the staff site's browsers (ASVS
// V3.4; issue #838). No session or CSRF token: browsers send reports
// without either. Behind the network guard like every staff route.
Route::post('csp-reports/staff', CspReportController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:csp-reports')
    ->name('staff.csp-reports');
