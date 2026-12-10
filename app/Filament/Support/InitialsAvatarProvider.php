<?php

namespace App\Filament\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Initials drawn locally as an SVG data URI. Filament's default provider
 * sends each staff name to a third-party service, which the project rules
 * forbid. data: images are allowed by the staff CSP.
 */
final class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $name = $record instanceof Authenticatable
            ? Filament::getUserName($record)
            : (string) $record->getAttribute('name');

        $initials = Str::of($name)
            ->trim()
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
            ->implode('');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="#0B5E63"/>'
            .'<text x="32" y="40" font-family="system-ui, sans-serif" font-size="24" fill="#FFFFFF" text-anchor="middle">'
            .e($initials)
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
