<?php

namespace App\Providers;

use App\Filament\Auth\SignOutResponse;
use App\Filament\Auth\StaffAppAuthentication;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StaffPanelProvider;
use App\Rules\NotBreachedPassword;
use App\Support\Site;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\QueryBuilder\QueryBuilderServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Kirschbaum\PowerJoins\PowerJoinsServiceProvider;
use Livewire\LivewireServiceProvider;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;

/**
 * Filament and Livewire run on the staff site only (architecture.md §4.1,
 * rule 7; ADR-0020, ADR-0022). Their packages are kept out of Laravel's
 * package discovery (composer.json, extra.laravel.dont-discover) and
 * registered here, so the citizen site has no Livewire endpoint and no
 * Filament route at all.
 */
final class StaffSiteServiceProvider extends ServiceProvider
{
    /**
     * Livewire comes after every Filament package, as package discovery
     * would have it (by package name: filament/* before livewire/livewire).
     * The order decides whether dialogs work: Livewire wires the component
     * hooks it knows of once, when it boots, and Filament adds its own (the
     * one that sends an action's dialog back to the browser) while it
     * boots. With Livewire first, a click on an action was accepted and no
     * dialog came back (issue #1120; StaffProvidersOrderTest).
     *
     * @var list<class-string<ServiceProvider>>
     */
    public const PROVIDERS = [
        BladeIconsServiceProvider::class,
        BladeHeroiconsServiceProvider::class,
        BladeCaptureDirectiveServiceProvider::class,
        PowerJoinsServiceProvider::class,
        SupportServiceProvider::class,
        ActionsServiceProvider::class,
        FormsServiceProvider::class,
        InfolistsServiceProvider::class,
        NotificationsServiceProvider::class,
        SchemasServiceProvider::class,
        TablesServiceProvider::class,
        QueryBuilderServiceProvider::class,
        WidgetsServiceProvider::class,
        FilamentServiceProvider::class,
        LivewireServiceProvider::class,
        StaffPanelProvider::class,
        AdminPanelProvider::class,
    ];

    /**
     * The staff session cookie (threat model TM-4.4; ASVS V3.3.1). The
     * __Host- prefix makes a browser keep it only when it is Secure, has
     * Path=/ and no Domain, so another host under the same domain cannot
     * set or overwrite it. Browsers treat http://localhost as secure, so
     * local development still signs in. The name ends in -session for the
     * deploy smoke script.
     *
     * @var array<string, mixed>
     */
    public const SESSION_COOKIE = [
        'session.cookie' => '__Host-gms-staff-session',
        'session.secure' => true,
        'session.path' => '/',
        'session.domain' => null,
        'session.http_only' => true,
    ];

    public function register(): void
    {
        if (Site::currentOrNull() !== Site::Staff) {
            return;
        }

        foreach (self::PROVIDERS as $provider) {
            $this->app->register($provider);
        }

        config(self::SESSION_COOKIE);

        // After FilamentServiceProvider, which binds its own (issue #749).
        $this->app->bind(LogoutResponse::class, SignOutResponse::class);

        // Both panels make AppAuthentication through the container: the
        // staff one asks for a code before new recovery codes (issue #759).
        $this->app->bind(AppAuthentication::class, StaffAppAuthentication::class);
    }

    /**
     * Staff password rules (ADR-0023; asvs-mapping.md V6.2): at least 8
     * characters, up to 128, no composition rules, not on the local
     * breached-password list. Every form that sets a staff password uses
     * Password::default().
     */
    public function boot(): void
    {
        if (Site::currentOrNull() !== Site::Staff) {
            return;
        }

        Password::defaults(fn (): Password => self::staffPassword());
    }

    /**
     * The staff password rule itself, also for the one-time first-admin
     * command (issue #791), which runs with the migrator's settings and no
     * site.
     */
    public static function staffPassword(): Password
    {
        return Password::min(8)->max(128)->rules([new NotBreachedPassword]);
    }
}
