<?php

namespace App\Filament\Support;

use App\Support\Assets;
use App\Support\Auth\DemoMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;

/**
 * The Jugol look for the staff and admin consoles (console design refresh,
 * docs/13-ux-design/console-design-refresh.md).
 *
 * - Full colour ramps, so Filament's shade picker lands on the Jugol
 *   colours: primary 600 is teal-700 (#0B5E63), the grays are the warm
 *   sand neutrals of the citizen site, and each 600 shade keeps white
 *   text at 4.5:1 or better (warning falls back to dark text on gold).
 * - Noto Sans and Noto Sans Ethiopic from public/fonts, no web font CDN.
 * - The regional emblem beside the name (ADR-0045), served from this
 *   site as public/img/emblem.svg.
 * - A photograph of a gate of Harar Jugol beside the sign-in card
 *   (ADR-0045; issue #1137), served from this site as the citizen site's
 *   own file under public/img/harar.
 * - public/css/console.css, a plain stylesheet: no build step, served from
 *   'self' under the staff CSP.
 */
final class ConsoleTheme
{
    /** Shades 50 to 950: teal, with teal-700 at 600 and teal-900 at 800. */
    public const PRIMARY = [
        50 => '#EEF8F7', 100 => '#DCF1EF', 200 => '#B5E2DE', 300 => '#84CFCB', 400 => '#4DB8B5',
        500 => '#0F6E73', 600 => '#0B5E63', 700 => '#094E52', 800 => '#073F43', 900 => '#05343A', 950 => '#032326',
    ];

    /** Warm sand neutrals: bg #F6F3EA at 50, ink-2 at 600, the dark surfaces at 900 and 950. */
    public const GRAY = [
        50 => '#F6F3EA', 100 => '#EFEBDF', 200 => '#E0DCCF', 300 => '#C8C4B6', 400 => '#9A978B',
        500 => '#686C6A', 600 => '#4D5E63', 700 => '#3A4A4E', 800 => '#22333A', 900 => '#15252A', 950 => '#0C1719',
    ];

    /** Coffee-berry red, red-700 at 600. */
    public const DANGER = [
        50 => '#FDF0F1', 100 => '#FADDE0', 200 => '#F4B8BE', 300 => '#EB8A94', 400 => '#E46B76',
        500 => '#C2303E', 600 => '#A61B28', 700 => '#8A1520', 800 => '#6E111A', 900 => '#580E15', 950 => '#34070B',
    ];

    /** Emblem green, green-700 at 600. */
    public const SUCCESS = [
        50 => '#EFF8F0', 100 => '#E3F3E5', 200 => '#C3E5C8', 300 => '#93CF9C', 400 => '#5FB26C',
        500 => '#2B7E38', 600 => '#246B30', 700 => '#1D5727', 800 => '#17451F', 900 => '#123719', 950 => '#0A210E',
    ];

    /** Gear gold, gold-500 at 400 and gold-800 at 700. */
    public const WARNING = [
        50 => '#FFF9EA', 100 => '#FDF1D2', 200 => '#FBE2A5', 300 => '#F7CF6E', 400 => '#F2B93B',
        500 => '#D99A12', 600 => '#A86F00', 700 => '#7A4E00', 800 => '#5E3C00', 900 => '#4A2F00', 950 => '#2B1B00',
    ];

    /** Emblem sky, sky-700 at 600. */
    public const INFO = [
        50 => '#EFF7FC', 100 => '#DCEEF9', 200 => '#B9DDF3', 300 => '#7CC6EE', 400 => '#4AA6DA',
        500 => '#1F73A8', 600 => '#155E8A', 700 => '#124E73', 800 => '#0F3F5D', 900 => '#0C334B', 950 => '#07202F',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function colors(): array
    {
        return [
            'primary' => self::PRIMARY,
            'gray' => self::GRAY,
            'danger' => self::DANGER,
            'success' => self::SUCCESS,
            'warning' => self::WARNING,
            'info' => self::INFO,
        ];
    }

    /**
     * The look shared by both panels. $console names the console under the mark: 'staff' or 'admin'.
     */
    public static function apply(Panel $panel, string $console): Panel
    {
        return $panel
            ->colors(self::colors())
            ->font('Noto Sans', provider: LocalFontProvider::class)
            ->brandLogo(fn (): View => view('filament.brand', ['console' => $console]))
            ->brandLogoHeight('2.5rem')
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString('<link rel="stylesheet" href="'.e(Assets::url('css/console.css')).'">'),
            )
            // ADR-0040: staging is open to anyone with the address, so every page says it is a test;
            // GMS_TEST_BANNER=false turns it off (ADR-0041).
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): HtmlString => new HtmlString(app()->environment('staging') && config('gms.test_banner')
                    ? '<p class="test-banner" role="note">'.e(__('site.test_banner')).'</p>'
                    : ''),
            )
            // ADR-0048: a demo session says so on every page, with the demo account's name.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): HtmlString => new HtmlString(($name = DemoMode::sessionName()) !== null
                    ? '<p class="console-demo-banner" role="note">'.e(__('Demo sign-in as :name. Test data only: anyone with the sign-in page may use this account. Sign out to choose another role.', ['name' => $name])).'</p>'
                    : ''),
            )
            // The top bar of the Gate D prototype: search box, date, 2FA, bell with the unread count, name and role
            // (issue #1175). Filament's global search, which this hook comes before, stays off (TM-5.2).
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): View|HtmlString => ConsoleTopbar::render(),
            )
            // Beside the sign-in card on a wide screen: a gate of Harar Jugol, the emblem and the office's name (issue #1137).
            ->renderHook(
                PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn (): View => view('filament.gate'),
            )
            // Under the sign-in form: who may sign in, and that it is recorded (1B-3.6b sign-in audit events).
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): HtmlString => new HtmlString('<p class="console-auth-note">'.e(__('For authorised staff only. Every sign-in is recorded in the audit log.')).'</p>'),
            );
    }
}
