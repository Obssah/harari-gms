<?php

use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use Filament\Tables\Contracts\HasTable;

/*
| Every admin page with a table reads its rows again after an action
| (issue #432), so a change shows at once.
*/

it('reads the rows again after an action on every admin page with a table', function () {
    $pages = [];
    foreach (glob(app_path('Filament/Admin/Pages/*.php')) ?: [] as $file) {
        $class = 'App\\Filament\\Admin\\Pages\\'.basename($file, '.php');
        if (is_subclass_of($class, HasTable::class)) {
            $pages[$class] = in_array(FreshTableRows::class, class_uses($class), true);
        }
    }

    expect(count($pages))->toBeGreaterThanOrEqual(13)
        ->and(array_keys(array_filter($pages, fn (bool $fresh): bool => ! $fresh)))->toBe([]);
});
