<?php

/*
 * The MFA lines are ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Providers/Filament/AdminPanelProvider.php.
 * Changes (port-list.md part 6): MFA is required for every staff user,
 * always (ADR-0023), with no per-role middleware; brand name "Harari GMS".
 * The rest of the panel is written for the GMS.
 */

namespace App\Providers\Filament;

use App\Actions\Access\AdminPanelAccess;
use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Admin\Pages\SubjectRequestsPage;
use App\Filament\Auth\AcceptInvitation;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Pages\CallBacksPage;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\CaseWorkspacePage;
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
use App\Filament\Pages\StaffHome;
use App\Filament\Pages\TranslationRequestsPage;
use App\Filament\Pages\UnsealPage;
use App\Filament\Pages\UserGuidePage;
use App\Filament\Support\ConsoleMenu;
use App\Filament\Support\ConsoleTheme;
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\AuditDeniedStaffRequests;
use App\Http\Middleware\AuthenticateStaff;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RestrictStaffNetwork;
use App\Http\Middleware\SetStaffContext;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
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
    /** The staff console's pages. */
    public const PAGES = [StaffHome::class, MySessions::class, UserGuidePage::class, MyWorkPage::class, QueuesPage::class, SearchPage::class, CaseWorkspacePage::class, CasePage::class, CorrectiveActionsPage::class, HelpRequestsPage::class, ConflictsPage::class, TranslationRequestsPage::class, UnsealPage::class, ExecutiveDashboardPage::class, OfficeScorecardsPage::class, ScheduledReportsPage::class, DeskFilingPage::class, NotificationsPage::class, CallBacksPage::class];

    public function panel(Panel $panel): Panel
    {
        // The Jugol look shared by both consoles: palette, Noto fonts, the site's mark, console.css.
        return ConsoleTheme::apply($panel, 'staff')
            ->default()
            ->id('staff')
            ->path('')
            ->login(Login::class)
            // A new account's invitation link, before any sign-in (ADR-0033; Q226).
            ->routes(fn () => Route::get('invitation/{token}', AcceptInvitation::class)->name('invitation'))
            ->profile(EditProfile::class, isSimple: false)
            ->brandName('Harari GMS')
            // The emblem as the tab icon (issue #1161; ADR-0045).
            ->favicon(fn (): string => asset('favicon.ico'))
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
            ->pages(self::PAGES)
            ->userMenuItems([
                // A demo account's password and authenticator cannot be changed (ADR-0048).
                'profile' => fn (Action $action): Action => $action->visible(fn (): bool => ! DemoMode::session()),
                Action::make('my-sessions')
                    ->label(fn (): string => __('My sessions'))
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn (): string => MySessions::getUrl()),
                // The switch between the consoles (Gate D prototype), for those the admin panel admits (issue #1155).
                Action::make('admin-console')
                    ->label(fn (): string => __('Admin console'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->url(fn (): string => AdminHome::getUrl(panel: 'admin'))
                    ->visible(function (): bool {
                        $user = Filament::auth()->user();

                        return $user instanceof StaffUser && app(AdminPanelAccess::class)->allows($user);
                    }),
            ])
            // The menu's groups in the order of the Gate D prototype (issue #1155).
            ->navigationGroups(['Work', 'Oversight', 'Assurance', 'Switch'])
            // The prototype's staff menu also names the audit log and data
            // protection under Assurance, and ends with the switch to the
            // admin console (issue #1159). Those pages live in the admin
            // panel; each item shows only to those its page opens for.
            // The whole menu, always: a page the person cannot open keeps its
            // place with a lock that leads to the home page's list of who opens
            // what, never to the page (issue #1172).
            ->navigationItems(ConsoleMenu::locked(self::PAGES, fn (): string => StaffHome::getUrl(panel: 'staff')))
            ->navigationItems([
                NavigationItem::make('audit-log')
                    ->label(fn (): string => __('Audit log'))
                    ->icon('heroicon-o-clipboard-document-list')
                    ->group('Assurance')
                    ->sort(10)
                    ->url(fn (): string => AuditLogPage::getUrl(panel: 'admin'))
                    ->visible(fn (): bool => AuditLogPage::canAccess()),
                NavigationItem::make('data-protection')
                    ->label(fn (): string => __('Data protection'))
                    ->icon('heroicon-o-shield-check')
                    ->group('Assurance')
                    ->sort(11)
                    ->url(fn (): string => SubjectRequestsPage::getUrl(panel: 'admin'))
                    ->visible(fn (): bool => SubjectRequestsPage::canAccess()),
                ConsoleMenu::entry('locked-audit-log', fn (): string => __('Audit log'), 'Assurance', 10, fn (): bool => AuditLogPage::canAccess(), fn (): string => StaffHome::getUrl(panel: 'staff')),
                ConsoleMenu::entry('locked-data-protection', fn (): string => __('Data protection'), 'Assurance', 11, fn (): bool => SubjectRequestsPage::canAccess(), fn (): string => StaffHome::getUrl(panel: 'staff')),
                NavigationItem::make('admin-console')
                    ->label(fn (): string => __('Admin console'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->group('Switch')
                    ->url(fn (): string => AdminHome::getUrl(panel: 'admin'))
                    ->visible(function (): bool {
                        $user = Filament::auth()->user();

                        return $user instanceof StaffUser && app(AdminPanelAccess::class)->allows($user);
                    }),
            ])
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
