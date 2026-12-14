<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\AccountRequestsPage;
use App\Filament\Admin\Pages\AiGovernancePage;
use App\Filament\Admin\Pages\AiSwitchesPage;
use App\Filament\Admin\Pages\AuditIntegrity;
use App\Filament\Admin\Pages\AuditLogPage;
use App\Filament\Admin\Pages\BreachRegisterPage;
use App\Filament\Admin\Pages\CategoriesPage;
use App\Filament\Admin\Pages\ChannelSettingsPage;
use App\Filament\Admin\Pages\DeletionCertificatesPage;
use App\Filament\Admin\Pages\DeskDisplaysPage;
use App\Filament\Admin\Pages\FactorResetsPage;
use App\Filament\Admin\Pages\FeatureFlagsPage;
use App\Filament\Admin\Pages\GeographyPage;
use App\Filament\Admin\Pages\HolidayCalendarPage;
use App\Filament\Admin\Pages\HotlineNumbers;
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
use App\Filament\Support\InitialsAvatarProvider;
use App\Http\Middleware\AuditDeniedStaffRequests;
use App\Http\Middleware\AuthenticateStaff;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RestrictStaffNetwork;
use App\Http\Middleware\SetStaffContext;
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
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('Harari GMS · Admin')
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
            ->pages([Dashboard::class, HotlineNumbers::class, ChannelSettingsPage::class, FeatureFlagsPage::class, AiSwitchesPage::class, AuditIntegrity::class, SystemHealth::class, HolidayCalendarPage::class, ShutdownsPage::class, SlaPoliciesPage::class, RoleRequestsPage::class, StaffAccountsPage::class, AccountRequestsPage::class, FactorResetsPage::class, ReferralDirectoryPage::class, GeographyPage::class, OrgDirectoryPage::class, WalkInLocationsPage::class, DeskDisplaysPage::class, CategoriesPage::class, QuestionnairesPage::class, TemplatesPage::class, RetentionPoliciesPage::class, AiGovernancePage::class, TranslationsPage::class, RootCausesPage::class, AuditLogPage::class, BreachRegisterPage::class, SubjectRequestsPage::class, LegalHoldsPage::class, DeletionCertificatesPage::class, OfficialsForFilersPage::class])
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
