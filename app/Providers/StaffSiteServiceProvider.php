<?php

namespace App\Providers;

use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StaffPanelProvider;
use App\Rules\NotBreachedPassword;
use App\Support\Site;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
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
     * In the order the packages' own discovery would register them.
     *
     * @var list<class-string<ServiceProvider>>
     */
    public const PROVIDERS = [
        BladeIconsServiceProvider::class,
        BladeHeroiconsServiceProvider::class,
        BladeCaptureDirectiveServiceProvider::class,
        PowerJoinsServiceProvider::class,
        LivewireServiceProvider::class,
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
        StaffPanelProvider::class,
        AdminPanelProvider::class,
    ];

    public function register(): void
    {
        if (Site::currentOrNull() !== Site::Staff) {
            return;
        }

        foreach (self::PROVIDERS as $provider) {
            $this->app->register($provider);
        }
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

        Password::defaults(fn (): Password => Password::min(8)->max(128)->rules([new NotBreachedPassword]));
    }
}
