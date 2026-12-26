<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Audit\RetentionPolicies;
use App\Domain\Audit\RetentionChangeRefused;
use App\Domain\Audit\RetentionClassNotFound;
use App\Filament\Admin\Pages\Concerns\DpoOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D10, the retention policies (staff-console-map.md §5, §7; DPIA §5;
 * Q108; issue #440), over RetentionPolicies (#295). The DPO changes how
 * long each retention class keeps a closed case before it becomes a
 * tombstone, with a reason and a fresh authenticator code. A shorter
 * period applies in full only 30 days later, and the page says when.
 * ⚠ The periods themselves need legal confirmation (Q11, LQ-16).
 */
final class RetentionPoliciesPage extends Page implements HasTable
{
    use DpoOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RetentionChangeRefused::class, RetentionClassNotFound::class];

    protected string $view = 'filament.admin.pages.retention-policies';

    protected static ?string $slug = 'retention-policies';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 9;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Retention');
    }

    public function getTitle(): string
    {
        return __('Retention policies');
    }

    /**
     * Keyed by class, the default first.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(RetentionPolicies::class)->list(StepUpCode::user()) as $policy) {
            [$years, $months] = self::period($policy['keep_for']);
            [$inForceYears, $inForceMonths] = self::period($policy['in_force']);
            $rows[$policy['retention_class']] = $policy + [
                'years' => $years,
                'months' => $months,
                'keep_for_text' => self::periodText($years, $months),
                'in_force_text' => self::periodText($inForceYears, $inForceMonths),
                'then_do_text' => $policy['then_do'] === 'anonymise' ? __('Becomes a tombstone') : $policy['then_do'],
                'default_note' => $policy['is_default'] ? __('The default for new cases') : null,
                'full_effect_note' => $policy['full_effect_at'] === null ? null
                    : __('The shorter period applies in full from :date', ['date' => $policy['full_effect_at']]),
                'last_change' => $policy['changed_at'] === null ? null
                    : $policy['changed_at'].' · '.($policy['changed_by_name'] ?? '—').' · '.($policy['change_reason'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * The legal holds in force, above the table (D10 prototype; issue
     * #1237), from the Legal holds page's rows: a DPO opens that page too.
     *
     * @return array{in_force: int, url: string}
     */
    public function holds(): array
    {
        $rows = app(LegalHoldsPage::class)->rows();

        return [
            'in_force' => count(array_filter($rows, fn (array $hold): bool => $hold['released_at'] === null)),
            'url' => LegalHoldsPage::getUrl(),
        ];
    }

    /**
     * Years and months of a PostgreSQL interval as text, such as "5 years"
     * or "1 year 6 mons".
     *
     * @return array{0: int, 1: int}
     */
    public static function period(string $interval): array
    {
        $years = preg_match('/(\d+) years?/', $interval, $y) === 1 ? (int) $y[1] : 0;
        $months = preg_match('/(\d+) mons?/', $interval, $m) === 1 ? (int) $m[1] : 0;

        return [$years, $months];
    }

    public static function periodText(int $years, int $months): string
    {
        $parts = [];
        if ($years > 0) {
            $parts[] = $years === 1 ? __('1 year') : __(':count years', ['count' => $years]);
        }
        if ($months > 0) {
            $parts[] = $months === 1 ? __('1 month') : __(':count months', ['count' => $months]);
        }

        return $parts === [] ? '—' : implode(' ', $parts);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('retention_class')->label(__('Class'))->fontFamily('mono')
                    ->description(fn (array $record): ?string => is_string($record['default_note'] ?? null) ? $record['default_note'] : null),
                TextColumn::make('keep_for_text')->label(__('Keeps a closed case for')),
                TextColumn::make('in_force_text')->label(__('In force now'))
                    ->description(fn (array $record): ?string => is_string($record['full_effect_note'] ?? null) ? $record['full_effect_note'] : null),
                TextColumn::make('then_do_text')->label(__('Then')),
                // The prototype's D10 column (issue #1237): a hold in force stops the deletion of the cases it covers, in every class.
                TextColumn::make('legal_hold')->label(__('Legal hold'))->badge()->color('gray')
                    ->state(fn (): string => __('Waits for any hold')),
                TextColumn::make('last_change')->label(__('Last change'))->wrap()->placeholder(__('As installed')),
            ])
            ->recordActions([
                Action::make('change')
                    ->label(__('Change the period'))
                    ->icon('heroicon-o-pencil-square')
                    ->modalDescription(__('From 1 to 30 years. A longer period applies at once; a shorter one applies in full only 30 days later, so a mistake can be put right. ⚠ The periods need legal confirmation.'))
                    ->fillForm(fn (array $record): array => ['years' => $record['years'], 'months' => $record['months']])
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('years')->label(__('Years'))->required()->integer()->minValue(0)->maxValue(30),
                            TextInput::make('months')->label(__('Months'))->required()->integer()->minValue(0)->maxValue(11),
                        ]),
                        ReasonField::make(),
                        StepUpCode::field(),
                    ])
                    ->action(function (array $data, array $record, Action $action): void {
                        $years = is_numeric($data['years'] ?? null) ? (int) $data['years'] : 0;
                        $months = is_numeric($data['months'] ?? null) ? (int) $data['months'] : 0;
                        if ($years === $record['years'] && $months === $record['months']) {
                            ConsoleChange::run($action, fn (): bool => false, self::REFUSALS);

                            return;
                        }
                        StepUpCode::grant($action, RetentionPolicies::STEP_UP_ACTION, null, $data);
                        ConsoleChange::run($action, function () use ($record, $years, $months, $data): bool {
                            app(RetentionPolicies::class)->change(
                                StepUpCode::user(), is_string($record['retention_class'] ?? null) ? $record['retention_class'] : '', $years, $months, ReasonField::from($data), StaffAddress::current(),
                            );

                            return true;
                        }, self::REFUSALS);
                    }),
            ]);
    }
}
