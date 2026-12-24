<?php

use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StaffPanelProvider;
use App\Providers\StaffSiteServiceProvider;
use Livewire\LivewireServiceProvider;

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
| pinned here.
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
