<?php

/*
 * The MFA lines are ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Providers/Filament/AdminPanelProvider.php.
 * Changes (port-list.md part 6): MFA is required for every staff user,
 * always (ADR-0023), with no per-role middleware; brand name "Harari GMS".
 * The rest of the panel is written for the GMS.
 */

namespace App\Providers\Filament;

use App\Filament\Auth\AcceptInvitation;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\ConflictsPage;
use App\Filament\Pages\CorrectiveActionsPage;
use App\Filament\Pages\DeskFilingPage;
use App\Filament\Pages\ExecutiveDashboardPage;
use App\Filament\Pages\HelpRequestsPage;
use App\Filament\Pages\MySessions;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\OfficeScorecardsPage;
use App\Filament\Pages\QueuesPage;
use App\Filament\Pages\ScheduledReportsPage;
use App\Filament\Pages\SearchPage;
use App\Filament\Pages\TranslationRequestsPage;
use App\Filament\Pages\UnsealPage;
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\AuditDeniedStaffRequests;
use App\Http\Middleware\AuthenticateStaff;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RestrictStaffNetwork;
use App\Http\Middleware\SetStaffContext;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The staff panel (ADR-0022), served at the root of the staff host.
 *
 * - Sign-in: password, then a TOTP code, required for everyone (ADR-0023).
 *   No password reset by e-mail, no registration, no "remember me".
 * - Every route, Livewire requests included, passes the staff network
 *   guard and is never cached.
 * - Every authenticated request runs in a transaction with app.staff_id
 *   set (architecture.md §4.2).
 * - Deny by default: a resource without a policy fails closed.
 * - No third-party requests: local avatars, no web fonts from a CDN.
 */
final class StaffPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('staff')
            ->path('')
            ->login(Login::class)
            // A new account's invitation link, before any sign-in (ADR-0033; Q226).
            ->routes(fn () => Route::get('invitation/{token}', AcceptInvitation::class)->name('invitation'))
            ->profile(EditProfile::class, isSimple: false)
            ->brandName('Harari GMS')
            ->colors([
                // teal-700 of the Jugol palette (docs/13-ux-design/design-tokens.json).
                'primary' => Color::hex('#0B5E63'),
            ])
            ->font('system-ui', provider: LocalFontProvider::class)
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // Threat model §6.3 (TM-5.2): no global search, database notifications or broadcasts; staff search on C04.
            ->globalSearch(false)
            ->databaseNotifications(false)
            ->broadcasting(false)
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()->brandName('Harari GMS')],
                isRequired: true,
            )
            ->strictAuthorization()
            ->pages([Dashboard::class, MySessions::class, MyWorkPage::class, QueuesPage::class, SearchPage::class, CasePage::class, CorrectiveActionsPage::class, HelpRequestsPage::class, ConflictsPage::class, TranslationRequestsPage::class, UnsealPage::class, ExecutiveDashboardPage::class, OfficeScorecardsPage::class, ScheduledReportsPage::class, DeskFilingPage::class, NotificationsPage::class])
            ->userMenuItems([
                Action::make('my-sessions')
                    ->label(fn (): string => __('My sessions'))
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn (): string => MySessions::getUrl()),
            ])
            ->widgets([AccountWidget::class])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([RestrictStaffNetwork::class, NoStore::class], isPersistent: true)
            ->authMiddleware([AuditDeniedStaffRequests::class, AuthenticateStaff::class, SetStaffContext::class], isPersistent: true);
    }
}
