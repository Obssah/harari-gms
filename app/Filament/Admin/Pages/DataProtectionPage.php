<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Js;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * C21, data protection (staff-console-map.md C21; issue #1222), for the
 * auditor and the DPO: the four registers on one page, as the prototype
 * has them, a tab each with its count (subject requests, legal holds,
 * deletion certificates, breach register), and the last deletion run.
 * Each tab lists its register's rows as the register's own page shows
 * them, read only; the actions stay on that page, which the tab links
 * to. Nothing here writes; the four pages stay as they are.
 */
final class DataProtectionPage extends Page
{
    use AuditReviewersOnly;

    /** The tabs, in the prototype's order. */
    public const TABS = ['requests', 'holds', 'certificates', 'breaches'];

    protected string $view = 'filament.admin.pages.data-protection';

    protected static ?string $slug = 'data-protection';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-finger-print';

    /** The tab shown; only chooseTab changes it, to one of TABS. */
    #[Locked]
    public string $tab = 'requests';

    public static function getNavigationLabel(): string
    {
        return __('Data protection');
    }

    public function getTitle(): string
    {
        return __('Data protection');
    }

    /** Shows one of the tabs; another name is not read. */
    public function chooseTab(string $tab): void
    {
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    /**
     * The page: the tabs with their counts, the rows and columns of the
     * tab shown, the page with the register's actions, and the last
     * deletion run.
     *
     * @return array{tabs: list<array{key: string, label: string, count: int, color: string, note: string, active: bool, click: string}>, columns: array<string, string>, rows: list<array{cells: array<string, string>, alert: bool}>, empty: string, page: array{label: string, url: string}, deletion: array{at: ?string, cases: int, changed: int, holds: int}}
     */
    public function overview(): array
    {
        // The rows as each register's page shows them, from the page itself, so the words stay the same.
        $registers = [
            'requests' => app(SubjectRequestsPage::class)->rows(),
            'holds' => app(LegalHoldsPage::class)->rows(),
            'certificates' => app(DeletionCertificatesPage::class)->rows(),
            'breaches' => app(BreachRegisterPage::class)->rows(),
        ];

        $tabs = [];
        foreach (self::TABS as $key) {
            $tabs[] = self::tabFor($key, $registers[$key]) + [
                'key' => $key,
                'active' => $key === $this->tab,
                'click' => 'chooseTab('.Js::from($key)->toHtml().')',
            ];
        }

        $columns = self::columns()[$this->tab];
        $rows = [];
        foreach ($registers[$this->tab] as $row) {
            $cells = [];
            foreach (array_keys($columns) as $column) {
                $cells[$column] = is_scalar($row[$column] ?? null) ? (string) $row[$column] : '';
            }
            $rows[] = ['cells' => $cells, 'alert' => self::alert($this->tab, $row)];
        }

        $holds = count(array_filter($registers['holds'], fn (array $hold): bool => $hold['released_at'] === null));

        return [
            'tabs' => $tabs,
            'columns' => $columns,
            'rows' => $rows,
            'empty' => self::empty()[$this->tab],
            'page' => self::page($this->tab),
            'deletion' => self::lastDeletion($registers['certificates'], $holds),
        ];
    }

    /**
     * The columns of each tab: a key of the register page's rows => its heading.
     *
     * @return array<string, array<string, string>>
     */
    public static function columns(): array
    {
        return [
            'requests' => ['received' => __('Received'), 'rights_names' => __('Rights'), 'concerns' => __('Case or staff account'), 'due' => __('Due'), 'state' => __('Status')],
            'holds' => ['covers' => __('Covers'), 'why' => __('Why'), 'placed' => __('Placed by'), 'state' => __('Status')],
            'certificates' => ['case_reference' => __('Case'), 'closed' => __('Closed in'), 'deleted' => __('Reduced to a tombstone'), 'check' => __('Hash check')],
            'breaches' => ['aware' => __('Known since'), 'summary' => __('Summary'), 'kinds' => __('Data'), 'regulator' => __('ECA notice'), 'state' => __('Status')],
        ];
    }

    /**
     * The last deletion run, from the certificates the retention run wrote
     * (newest first): when it last reduced a case to a tombstone, how many
     * cases it did that day in Addis Ababa, how many of their certificates
     * no longer match, and the legal holds in force now. No record is kept
     * of the cases a run left for a hold, so the card does not count them.
     *
     * @param  array<array-key, array<string, mixed>>  $certificates
     * @return array{at: ?string, cases: int, changed: int, holds: int}
     */
    public static function lastDeletion(array $certificates, int $holds): array
    {
        $newest = null;
        foreach ($certificates as $certificate) {
            if (is_string($certificate['deleted_at'] ?? null) && ($newest === null || $certificate['deleted_at'] > $newest)) {
                $newest = $certificate['deleted_at'];
            }
        }
        if ($newest === null) {
            return ['at' => null, 'cases' => 0, 'changed' => 0, 'holds' => $holds];
        }

        $day = fn (string $at): string => CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d');
        $cases = 0;
        $changed = 0;
        foreach ($certificates as $certificate) {
            if (is_string($certificate['deleted_at'] ?? null) && $day($certificate['deleted_at']) === $day($newest)) {
                $cases++;
                $changed += ($certificate['intact'] ?? true) === true ? 0 : 1;
            }
        }

        return [
            'at' => CarbonImmutable::parse($newest)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i'),
            'cases' => $cases,
            'changed' => $changed,
            'holds' => $holds,
        ];
    }

    /**
     * A tab's label, count, badge colour and the line under the tabs.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return array{label: string, count: int, color: string, note: string}
     */
    private static function tabFor(string $key, array $rows): array
    {
        $where = fn (callable $test): int => count(array_filter($rows, $test));

        return match ($key) {
            'requests' => (function () use ($where): array {
                $open = $where(fn (array $r): bool => $r['closed_at'] === null);
                $late = $where(fn (array $r): bool => $r['closed_at'] === null && $r['late'] === true);

                return [
                    'label' => __('Data-subject requests'),
                    'count' => $open,
                    'color' => $late > 0 ? 'danger' : ($open > 0 ? 'warning' : 'gray'),
                    'note' => __(':open open, :late of them late.', ['open' => $open, 'late' => $late]),
                ];
            })(),
            'holds' => (function () use ($where): array {
                $inForce = $where(fn (array $r): bool => $r['released_at'] === null);

                return [
                    'label' => __('Legal holds'),
                    'count' => $inForce,
                    'color' => $inForce > 0 ? 'info' : 'gray',
                    'note' => __(':count in force.', ['count' => $inForce]),
                ];
            })(),
            'certificates' => (function () use ($rows, $where): array {
                $changed = $where(fn (array $r): bool => $r['intact'] !== true);

                return [
                    'label' => __('Deletion certificates'),
                    'count' => count($rows),
                    'color' => $changed > 0 ? 'danger' : 'gray',
                    'note' => __(':count certificates, :changed of them changed since they were written.', ['count' => count($rows), 'changed' => $changed]),
                ];
            })(),
            default => (function () use ($where): array {
                $open = $where(fn (array $r): bool => $r['closed_at'] === null);
                $overdue = $where(fn (array $r): bool => $r['closed_at'] === null && $r['regulator_late'] === true && $r['regulator_notified_at'] === null);

                return [
                    'label' => __('Breach register'),
                    'count' => $open,
                    'color' => $overdue > 0 ? 'danger' : ($open > 0 ? 'warning' : 'gray'),
                    'note' => __(':open open, :overdue of them with the ECA notice overdue.', ['open' => $open, 'overdue' => $overdue]),
                ];
            })(),
        };
    }

    /**
     * Whether a row needs someone now: a late open request, a certificate
     * that no longer matches, a breach not yet reported to the regulator in
     * time.
     *
     * @param  array<string, mixed>  $row
     */
    private static function alert(string $tab, array $row): bool
    {
        return match ($tab) {
            'requests' => $row['closed_at'] === null && $row['late'] === true,
            'certificates' => $row['intact'] !== true,
            'breaches' => $row['closed_at'] === null && $row['regulator_late'] === true && $row['regulator_notified_at'] === null,
            default => false,
        };
    }

    /** @return array<string, string> tab => what it says when its register is empty */
    private static function empty(): array
    {
        return [
            'requests' => __('No data-subject request yet.'),
            'holds' => __('No legal hold yet.'),
            'certificates' => __('No case has been deleted yet.'),
            'breaches' => __('No breach recorded.'),
        ];
    }

    /** @return array{label: string, url: string} the page with the tab's register and its actions */
    private static function page(string $tab): array
    {
        return match ($tab) {
            'requests' => ['label' => __('Open Data-subject requests'), 'url' => SubjectRequestsPage::getUrl()],
            'holds' => ['label' => __('Open Legal holds'), 'url' => LegalHoldsPage::getUrl()],
            'certificates' => ['label' => __('Open Deletion certificates'), 'url' => DeletionCertificatesPage::getUrl()],
            default => ['label' => __('Open Breach register'), 'url' => BreachRegisterPage::getUrl()],
        };
    }
}
