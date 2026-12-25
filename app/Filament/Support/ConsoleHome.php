<?php

namespace App\Filament\Support;

use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;

/**
 * What the two console home pages share (issue #1155): the greeting by the
 * time of day in Addis Ababa, today in both calendars, the roles in words,
 * and the shortcuts a person may open, grouped as the menu is.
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
     * The pages of $groups the person may open, as links, in menu order;
     * a group with none is left out.
     *
     * @param  array<string, list<class-string<Page>>>  $groups  the menu group's name => its pages
     * @return list<array{group: string, links: list<array{label: string, url: string}>}>
     */
    public static function shortcuts(array $groups): array
    {
        $out = [];
        foreach ($groups as $group => $pages) {
            $links = [];
            foreach ($pages as $page) {
                if ($page::canAccess()) {
                    $label = $page::getNavigationLabel();
                    $links[] = ['label' => is_string($label) ? $label : strip_tags($label->toHtml()), 'url' => $page::getUrl()];
                }
            }
            if ($links !== []) {
                $out[] = ['group' => $group, 'links' => $links];
            }
        }

        return $out;
    }
}
