<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Textarea;

/**
 * The reason every console change is kept with: 10 to 2000 characters,
 * the same limits the database checks.
 */
final class ReasonField
{
    public const FIELD = 'reason';

    public static function make(): Textarea
    {
        return Textarea::make(self::FIELD)
            ->label(__('Reason'))
            ->helperText(__('Kept with the change. 10 to 2000 characters.'))
            ->required()
            ->minLength(10)
            ->maxLength(2000);
    }

    /** @param  array<string, mixed>  $data  the action's form data */
    public static function from(array $data): string
    {
        return is_string($data[self::FIELD] ?? null) ? $data[self::FIELD] : '';
    }
}
