<?php

/*
| No Filament path reads cases around the GMS's own pages (threat model
| §6.3, TM-5.2; issue #683). With global search, database notifications
| and broadcasts off in both panels (tests/Staff/PanelFeaturesOffTest.php),
| these keep the other ways in shut: no relation manager, no global search
| provider and no resource-side search of the GMS's own. Resources
| themselves are barred in FilamentWritesTest.
*/

arch('no relation manager exists')
    ->expect('App')
    ->not->toExtend('Filament\Resources\RelationManagers\RelationManager');

arch('no global search provider exists')
    ->expect('App')
    ->not->toImplement('Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider');

arch('nothing in App touches global search or database notifications')
    ->expect('App')
    ->not->toUse(['Filament\Livewire\GlobalSearch', 'Filament\GlobalSearch\GlobalSearchResult', 'Filament\Livewire\DatabaseNotifications']);
