<?php

use App\Filament\Auth\Login;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StaffPanelProvider;
use App\Providers\StaffSiteServiceProvider;
use Filament\Facades\Filament;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Livewire\Component;
use Livewire\ComponentHookRegistry;
use Livewire\LivewireServiceProvider;

use function Livewire\on;

/*
| The staff site registers Filament and Livewire itself, not through package
| discovery (architecture.md §4.1, rule 7). The order matters. Livewire wires
| the component hooks it knows of once, when it boots. Filament adds its own
| while it boots: among them the hook that sends an action's dialog back to
| the browser. With Livewire first, every click on an action was accepted
| and no dialog came back, so nobody could set up their authenticator app
| (issue #1120).
|
| A test that opens a dialog does not see this: the hooks are kept between
| tests in one process, so only the first application booted in it is
| without them. A PHP worker on a server always is. So the order itself is
| pinned here, and the second test starts as a worker does: with no hooks.
*/

it('registers every Filament package before Livewire, so Filament\'s Livewire hooks are wired', function () {
    $order = StaffSiteServiceProvider::PROVIDERS;
    $livewire = array_search(LivewireServiceProvider::class, $order, true);
    $filament = array_keys(array_filter($order, fn (string $provider): bool => str_starts_with($provider, 'Filament\\')));

    expect($livewire)->toBeInt()
        ->and(count($filament))->toBe(10)
        ->and(max($filament))->toBeLessThan((int) $livewire)
        ->and(array_slice($order, -2))->toBe([StaffPanelProvider::class, AdminPanelProvider::class]);
});

it('wires Filament\'s dialog hook in a worker that starts with no hooks', function () {
    // The test process keeps Livewire's hook list between tests; a PHP worker starts with none.
    (new ReflectionProperty(ComponentHookRegistry::class, 'componentHooks'))->setValue(null, []);
    $this->bootAsSite('staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $seen = null;
    on('mount', function (Component $component) use (&$seen): void {
        $seen ??= $component;
    });
    app('livewire')->mount(Login::class);

    expect($seen)->toBeInstanceOf(Login::class)
        ->and(ComponentHookRegistry::getHook($seen, PartialsComponentHook::class))->toBeInstanceOf(PartialsComponentHook::class);
});
