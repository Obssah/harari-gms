<?php

namespace App\Filament\Support;

use Closure;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The whole menu, always (console plan, package 4; issue #1172). A page a
 * person cannot open keeps its place in the sidebar with a lock, and the
 * entry leads to the home page's "Everything in this console", which names
 * the roles that open the page. It never leads to the page itself, and who
 * may open a page does not change: the page's own canAccess() decides both
 * its entry (Page::registerNavigationItems) and its lock.
 */
final class ConsoleMenu
{
    public const LOCK = 'heroicon-o-lock-closed';

    /** Where a locked entry leads: the list on the home page (home-map.blade.php). */
    public const ANCHOR = '#console-home-map-title';

    /**
     * A locked twin for each of $pages that has a place in a menu group: the
     * same group, place and name, shown only while the page stays shut.
     * Pages with no group (the home page, Notifications) open for everyone.
     *
     * @param  list<class-string<Page>>  $pages  the panel's pages
     * @param  Closure(): string  $home  the home page's address
     * @return list<NavigationItem>
     */
    public static function locked(array $pages, Closure $home): array
    {
        $items = [];
        foreach ($pages as $page) {
            if (! $page::shouldRegisterNavigation() || $page::getNavigationGroup() === null) {
                continue;
            }
            $items[] = self::entry(
                'locked-'.Str::kebab(class_basename($page)),
                fn (): string => self::text($page::getNavigationLabel()),
                $page::getNavigationGroup(),
                $page::getNavigationSort(),
                fn (): bool => $page::canAccess(),
                $home,
            );
        }

        return $items;
    }

    /**
     * One locked entry, shown only while $canOpen is false.
     *
     * @param  Closure(): string  $label
     * @param  Closure(): bool  $canOpen
     * @param  Closure(): string  $home
     */
    public static function entry(string $key, Closure $label, string|UnitEnum|null $group, ?int $sort, Closure $canOpen, Closure $home): NavigationItem
    {
        // The lock icon is decorative to a screen reader, so the name says it too.
        return NavigationItem::make(fn (): Htmlable => new HtmlString(
            e($label()).'<span class="sr-only"> ('.e(__('not open to you')).')</span>',
        ))
            ->key($key)
            ->group($group)
            ->sort($sort)
            ->icon(self::LOCK)
            ->url(fn (): string => $home().self::ANCHOR)
            ->isActiveWhen(fn (): bool => false)
            ->visible(fn (): bool => ! $canOpen());
    }

    private static function text(string|Htmlable $label): string
    {
        return is_string($label) ? $label : strip_tags($label->toHtml());
    }
}
