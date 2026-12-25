<?php

namespace App\Filament\Support;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;

/**
 * What the two console home pages share (issue #1155): the greeting by the
 * time of day in Addis Ababa, today in both calendars, the roles in words,
 * and the map of the console, grouped as the menu is (issue #1159).
 */
final class ConsoleHome
{
    /** The case roles of the staff panel, in the order of domain-model.md §7. */
    public const CASE_ROLES = [
        'triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head',
        'appellate_officer', 'president_office_viewer', 'intake_clerk', 'translator', 'dpo',
    ];

    /** "Good morning, Meron": the first word of the name, by the hour in Addis Ababa. */
    public static function greeting(string $name, ?CarbonImmutable $now = null): string
    {
        $hour = (int) ($now ?? CarbonImmutable::now())->setTimezone(EthiopianCalendar::timezone())->format('G');
        $first = trim((string) strtok(trim($name), ' '));
        $part = match (true) {
            $hour < 12 => __('Good morning'),
            $hour < 18 => __('Good afternoon'),
            default => __('Good evening'),
        };

        return $first === '' ? $part : __(':greeting, :name', ['greeting' => $part, 'name' => $first]);
    }

    /** Today, in both calendars, as the staff site shows dates (i18n.md §6.1). */
    public static function today(?CarbonImmutable $now = null): string
    {
        return app(EthiopianCalendar::class)->format(($now ?? CarbonImmutable::now())->setTimezone(EthiopianCalendar::timezone()));
    }

    /** A role key in words. */
    public static function role(string $role): string
    {
        return match ($role) {
            'triage_officer' => __('Triage officer'),
            'case_officer' => __('Case officer'),
            'independent_queue_handler' => __('Independent queue handler'),
            'supervisor' => __('Supervisor'),
            'office_head' => __('Office head'),
            'grievance_office_head' => __('Grievance office head'),
            'appellate_officer' => __('Appellate officer'),
            'president_office_viewer' => __('President\'s Office viewer'),
            'intake_clerk' => __('Intake clerk'),
            'translator' => __('Translator'),
            'language_reviewer' => __('Language reviewer'),
            'dpo' => __('Data protection officer'),
            'auditor' => __('Auditor'),
            'administrator' => __('Administrator'),
            'content_owner' => __('Content owner'),
            'shutdown_deputy' => __('Shutdown deputy'),
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }

    /**
     * The roles in words, each once, in the order given.
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public static function roles(array $roles): array
    {
        return array_values(array_unique(array_map(self::role(...), $roles)));
    }

    /**
     * Every page of $groups, in menu order: a link for each page the person
     * may open, and for the others the roles that open them, so the
     * console's whole map shows (issue #1159). Pages of the admin panel
     * link there, whichever console shows the map.
     *
     * @param  array<string, array<class-string<Page>, list<string>>>  $groups  the menu group's name => its pages and the roles that open each
     * @return list<array{group: string, open: int, pages: list<array{label: string, url: ?string, roles: string}>}>
     */
    public static function map(array $groups): array
    {
        $out = [];
        foreach ($groups as $group => $pages) {
            $rows = [];
            $open = 0;
            foreach ($pages as $page => $roles) {
                $label = $page::getNavigationLabel();
                $may = $page::canAccess();
                $open += $may ? 1 : 0;
                $rows[] = [
                    'label' => is_string($label) ? $label : strip_tags($label->toHtml()),
                    'url' => $may ? $page::getUrl(panel: str_starts_with($page, 'App\\Filament\\Admin\\') ? 'admin' : 'staff') : null,
                    'roles' => implode(', ', self::roles($roles)),
                ];
            }
            $out[] = ['group' => $group, 'open' => $open, 'pages' => $rows];
        }

        return $out;
    }
}
