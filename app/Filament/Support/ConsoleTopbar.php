<?php

namespace App\Filament\Support;

use App\Actions\Access\ListOwnRoles;
use App\Actions\Messaging\CountUnreadStaffNotices;
use App\Filament\Pages\DeskFilingPage;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;

/**
 * The console's top bar, as the Gate D prototype draws it (consoleWrap in
 * design/prototype/js/ui.js; console plan, package 4; issue #1175), in
 * both consoles, through the render hook before Filament's global search,
 * which stays off (TM-5.2):
 *
 * - a search box for those Search (C04) opens for. The words go to the
 *   Search page inside the browser (sessionStorage), never in an address,
 *   so no server or edge log keeps them (threat model §9); the field has
 *   no name, so without script nothing is sent either;
 * - today's date in the Ethiopian calendar;
 * - "2FA on": every staff sign-in asks for an authenticator code (ADR-0023).
 *   Not the prototype's "MFA · passkey": passkeys are not built;
 * - a bell with the unread count (Q178), leading to Notifications;
 * - the person's name, and their first role in force with its office or
 *   language, and how many more.
 */
final class ConsoleTopbar
{
    /** The sessionStorage key the search box hands the words over in. */
    public const SEARCH_KEY = 'gms.console-search';

    public static function render(): View|HtmlString
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            return new HtmlString('');
        }

        return view('filament.partials.console-topbar', self::data($user));
    }

    /**
     * @return array{search: ?string, key: string, max: int, today: string, mfa: bool, unread: int, badge: ?string, notifications: string, name: string, role: ?string, more: int, roles: list<string>}
     */
    public static function data(StaffUser $user): array
    {
        $roles = array_values(array_unique(array_map(self::describe(...), app(ListOwnRoles::class)->handle($user))));
        $unread = app(CountUnreadStaffNotices::class)->handle($user);

        return [
            'search' => SearchPage::canAccess() ? SearchPage::getUrl(panel: 'staff') : null,
            'key' => self::SEARCH_KEY,
            'max' => SearchPage::MAX_LENGTH,
            'today' => ConsoleHome::today(),
            'mfa' => $user->mfa_confirmed_at !== null,
            'unread' => $unread,
            'badge' => self::badge($unread),
            'notifications' => NotificationsPage::getUrl(panel: 'staff'),
            'name' => $user->name,
            'role' => $roles[0] ?? null,
            'more' => max(0, count($roles) - 1),
            'roles' => $roles,
        ];
    }

    /** A count as a badge shows it: none for 0, "99+" past 99. */
    public static function badge(int $count): ?string
    {
        return match (true) {
            $count <= 0 => null,
            $count > 99 => '99+',
            default => (string) $count,
        };
    }

    /**
     * A role in words, with what it is for: "Case officer, Regional Water
     * Bureau", "Translator, Amharic", "Triage officer, region-wide".
     *
     * @param  array{role: string, scope: string, office: ?string, locale: ?string}  $role
     */
    public static function describe(array $role): string
    {
        $where = match ($role['scope']) {
            'office' => $role['office'],
            'locale' => $role['locale'] === null ? null : (DeskFilingPage::locales()[$role['locale']] ?? $role['locale']),
            'region' => self::text('region-wide'),
            'independent_queue' => self::text('independent queue'),
            default => null,
        };

        return $where === null ? ConsoleHome::role($role['role']) : ConsoleHome::role($role['role']).', '.$where;
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
