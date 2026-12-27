<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\AccountRequestsPage;
use App\Filament\Admin\Pages\AdminHome;
use App\Filament\Admin\Pages\AiGovernancePage;
use App\Filament\Admin\Pages\AiSwitchesPage;
use App\Filament\Admin\Pages\AuditIntegrity;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Admin\Pages\BreachRegisterPage;
use App\Filament\Admin\Pages\CategoriesPage;
use App\Filament\Admin\Pages\ChannelSettingsPage;
use App\Filament\Admin\Pages\DataProtectionPage;
use App\Filament\Admin\Pages\DeletionCertificatesPage;
use App\Filament\Admin\Pages\DeskDisplaysPage;
use App\Filament\Admin\Pages\EscalationLaddersPage;
use App\Filament\Admin\Pages\FactorResetsPage;
use App\Filament\Admin\Pages\FeatureFlagsPage;
use App\Filament\Admin\Pages\GeographyPage;
use App\Filament\Admin\Pages\HolidayCalendarPage;
use App\Filament\Admin\Pages\HotlineNumbers;
use App\Filament\Admin\Pages\JoinersLeaversPage;
use App\Filament\Admin\Pages\LegalHoldsPage;
use App\Filament\Admin\Pages\OfficialsForFilersPage;
use App\Filament\Admin\Pages\OrgDirectoryPage;
use App\Filament\Admin\Pages\QuestionnairesPage;
use App\Filament\Admin\Pages\ReferralDirectoryPage;
use App\Filament\Admin\Pages\RetentionPoliciesPage;
use App\Filament\Admin\Pages\RoleRequestsPage;
use App\Filament\Admin\Pages\RootCausesPage;
use App\Filament\Admin\Pages\ShutdownsPage;
use App\Filament\Admin\Pages\SlaPoliciesPage;
use App\Filament\Admin\Pages\StaffAccountsPage;
use App\Filament\Admin\Pages\SubjectRequestsPage;
use App\Filament\Admin\Pages\SystemHealth;
use App\Filament\Admin\Pages\TemplatesPage;
use App\Filament\Admin\Pages\TranslationsPage;
use App\Filament\Admin\Pages\WalkInLocationsPage;
use App\Filament\Auth\Login;
use App\Filament\Pages\StaffHome;
use App\Filament\Pages\UserGuidePage;
use App\Filament\Support\ConsoleMenu;
use App\Filament\Support\ConsoleTheme;
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\AuditDeniedStaffRequests;
use App\Http\Middleware\AuthenticateStaff;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RestrictStaffNetwork;
use App\Http\Middleware\SetStaffContext;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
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
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The admin panel (ADR-0022; staff-console-map.md §1, §5), at /admin on
 * the staff host: configuration, the D screens. Issue #406.
 *
 * It has the staff panel's guards, unchanged: the staff network check
 * (fail-closed), no caching, required TOTP, the staff session limits,
 * app.staff_id for every request, and deny-by-default authorization. The
 * session is the staff session: signing in on either panel signs in on
 * both, and StaffUser::canAccessPanel admits only administrators here.
 */
final class AdminPanelProvider extends PanelProvider
{
    /** The admin console's pages. */
    public const PAGES = [AdminHome::class, UserGuidePage::class, HotlineNumbers::class, ChannelSettingsPage::class, FeatureFlagsPage::class, AiSwitchesPage::class, AuditIntegrity::class, SystemHealth::class, HolidayCalendarPage::class, ShutdownsPage::class, SlaPoliciesPage::class, EscalationLaddersPage::class, RoleRequestsPage::class, StaffAccountsPage::class, JoinersLeaversPage::class, AccountRequestsPage::class, FactorResetsPage::class, ReferralDirectoryPage::class, GeographyPage::class, OrgDirectoryPage::class, WalkInLocationsPage::class, DeskDisplaysPage::class, CategoriesPage::class, QuestionnairesPage::class, TemplatesPage::class, RetentionPoliciesPage::class, AiGovernancePage::class, TranslationsPage::class, RootCausesPage::class, AuditLogPage::class, DataProtectionPage::class, BreachRegisterPage::class, SubjectRequestsPage::class, LegalHoldsPage::class, DeletionCertificatesPage::class, OfficialsForFilersPage::class];

    public function panel(Panel $panel): Panel
    {
        // The Jugol look shared by both consoles: palette, Noto fonts, the site's mark, console.css.
        return ConsoleTheme::apply($panel, 'admin')
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('Harari GMS · Admin')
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
            // The switch back to the staff console (Gate D prototype; issue #1155).
            ->userMenuItems([
                Action::make('staff-console')
                    ->label(fn (): string => __('Staff console'))
                    ->icon('heroicon-o-briefcase')
                    ->url(fn (): string => StaffHome::getUrl(panel: 'staff')),
            ])
            // The menu's groups in the order of the Gate D prototype's admin menu (issue #1155).
            ->navigationGroups(['Organisation', 'Case configuration', 'Content & channels', 'Platform', 'Assurance', 'Switch'])
            // The whole menu, always: a page the person cannot open keeps its
            // place with a lock that leads to the admin home's list of who opens
            // what, never to the page (issue #1172).
            ->navigationItems(ConsoleMenu::locked(self::PAGES, fn (): string => AdminHome::getUrl(panel: 'admin')))
            // The prototype's admin menu ends with the switch back to the
            // staff console (issue #1159).
            ->navigationItems([
                NavigationItem::make('staff-console')
                    ->label(fn (): string => __('Staff console'))
                    ->icon('heroicon-o-briefcase')
                    ->group('Switch')
                    ->url(fn (): string => StaffHome::getUrl(panel: 'staff')),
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
