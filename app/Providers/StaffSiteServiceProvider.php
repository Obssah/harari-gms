<?php

namespace App\Providers;

use App\Providers\Filament\StaffPanelProvider;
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
}
