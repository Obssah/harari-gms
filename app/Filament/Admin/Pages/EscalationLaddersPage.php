<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Sla\SlaPolicies;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * D06, escalation ladders (staff-console-map.md D06; sla-escalation.md
 * §5; Q105; issue #1229), for an administrator, read only, over
 * SlaPolicies. Who is alerted at each level and the order of the
 * triggers are fixed in code (Q105): they carry the conflict-of-interest
 * and senior-official rules. The numbers each level climbs at are part
 * of each SLA policy version, so this page shows them for every policy
 * in force and links to SLA policies, where a new version is published.
 */
final class EscalationLaddersPage extends Page
{
    use AdministratorsOnly;

    protected string $view = 'filament.admin.pages.escalation-ladders';

    protected static ?string $slug = 'escalation-ladders';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-trending-up';

    /** @var ?list<array{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}> read once per request */
    private ?array $policies = null;

    public static function getNavigationLabel(): string
    {
        return __('Escalation ladders');
    }

    public function getTitle(): string
    {
        return __('Escalation ladders');
    }

    /**
     * The ladder of the region default's standard policy, as the
     * prototype's flow: each level, who it alerts, and what raises a case
     * to it, with that version's numbers. Null when no default is in force.
     *
     * @return ?array{version: int, levels: list<array{level: string, who: string, when: list<string>}>}
     */
    public function ladder(): ?array
    {
        foreach ($this->policies() as $policy) {
            if ($policy['category_key'] === null && $policy['priority'] === 'standard') {
                return ['version' => $policy['version'], 'levels' => self::levels($policy['numbers'])];
            }
        }

        return null;
    }

    /**
     * Every policy in force with the numbers of its ladder, the region
     * default first.
     *
     * @return list<array{covers: string, priority: string, version: int, numbers: array<string, int>}>
     */
    public function rows(): array
    {
        return array_map(fn (array $policy): array => [
            'covers' => $policy['category_key'] ?? __('Region default'),
            'priority' => $policy['priority'] === 'urgent' ? __('Urgent') : __('Standard'),
            'version' => $policy['version'],
            'numbers' => $policy['numbers'],
        ], $this->policies());
    }

    /** @return array<string, string> the ladder's numbers, in the table's order, and their headings */
    public static function columns(): array
    {
        return [
            'half_time_pct' => __('L0 at (%)'),
            'at_risk_pct' => __('L1 at (%)'),
            'hold_overdue_working_days' => __('L1: hold review overdue (working days)'),
            'no_action_working_days' => __('L2: no action at L1 (working days)'),
            'late_days' => __('L3: breached by more than (days)'),
            'transfer_cap' => __('L3: transfers'),
        ];
    }

    /**
     * The four levels of sla-escalation.md §5.1 with a version's numbers.
     *
     * @param  array<string, int>  $n
     * @return list<array{level: string, who: string, when: list<string>}>
     */
    public static function levels(array $n): array
    {
        $number = fn (string $key): string => isset($n[$key]) ? (string) $n[$key] : '—';

        return [
            ['level' => 'L0', 'who' => __('The assigned officer'), 'when' => [
                __(':pct% of the resolution time used: a reminder only', ['pct' => $number('half_time_pct')]),
            ]],
            ['level' => 'L1', 'who' => __('The officer\'s supervisor'), 'when' => [
                __(':pct% of the resolution time used (at risk)', ['pct' => $number('at_risk_pct')]),
                __('The first-response deadline missed'),
                __('An on-hold review date passed by :days working days', ['days' => $number('hold_overdue_working_days')]),
                __('An information request unanswered after the second reminder'),
            ]],
            ['level' => 'L2', 'who' => __('The lead office\'s office head'), 'when' => [
                __('The resolution deadline missed, with an interim reply'),
                __('At L1 for :days working days with no action logged', ['days' => $number('no_action_working_days')]),
            ]],
            ['level' => 'L3', 'who' => __('The Grievance Office head, President\'s Office'), 'when' => [
                __('The resolution deadline missed, without an interim reply'),
                __('Missed by more than :days days', ['days' => $number('late_days')]),
                __('The transfer cap of :count reached', ['count' => $number('transfer_cap')]),
                __('Any missed deadline on an urgent case'),
            ]],
        ];
    }

    /**
     * @return list<array{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}>
     */
    private function policies(): array
    {
        return $this->policies ??= app(SlaPolicies::class)->list(StepUpCode::user());
    }
}
