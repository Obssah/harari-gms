<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Ai\AiGovernance;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * D15, AI governance (staff-console-map.md §5, §7; ADR-0012 rule 7; DPIA
 * R12; Q111; issue #442), over AiGovernance::rates (#301). An
 * administrator or the DPO sees, per capability and language, the
 * suggestions made in a period and what became of them: accepted,
 * rejected, ignored or still open, and the acceptance rate (accepted over
 * decided). No case appears here. The period is whole days in Addis
 * Ababa, the last 90 by default, at most a year.
 */
final class AiGovernancePage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    public const TIMEZONE = 'Africa/Addis_Ababa';

    public const DEFAULT_DAYS = 90;

    /** The first day of the period, Y-m-d in Addis Ababa. */
    #[Locked]
    public string $from = '';

    /** The last day of the period, Y-m-d in Addis Ababa, included. */
    #[Locked]
    public string $to = '';

    protected string $view = 'filament.admin.pages.ai-governance';

    protected static ?string $slug = 'ai-governance';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->hasAny($user, ['administrator', 'dpo']);
    }

    public static function getNavigationLabel(): string
    {
        return __('AI governance');
    }

    public function getTitle(): string
    {
        return __('AI governance');
    }

    public function mount(): void
    {
        $today = CarbonImmutable::now(self::TIMEZONE);
        $this->to = $today->format('Y-m-d');
        $this->from = $today->subDays(self::DEFAULT_DAYS - 1)->format('Y-m-d');
    }

    /**
     * Keyed "capability:locale", in the database's order.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        [$start, $end] = self::bounds($this->from, $this->to);
        $rows = [];
        foreach (app(AiGovernance::class)->rates(StepUpCode::user(), $start, $end) as $rate) {
            $rows[$rate['capability'].':'.$rate['locale']] = $rate + [
                'rate_text' => $rate['acceptance_rate'] === null ? null : number_format($rate['acceptance_rate'] * 100, 1).'%',
            ];
        }

        return $rows;
    }

    /**
     * The start of $from and the end of $to in Addis Ababa.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws InvalidArgumentException when a day is not a date
     */
    public static function bounds(string $from, string $to): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, self::TIMEZONE);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE);
        if (! $start instanceof CarbonImmutable || ! $end instanceof CarbonImmutable || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to) {
            throw new InvalidArgumentException('A period is two dates.');
        }

        return [$start, $end->addDay()];
    }

    public function getSubheading(): string
    {
        return __('Suggestions made from :from to :to, both days included.', ['from' => $this->from, 'to' => $this->to]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('period')
                ->label(__('Choose the period'))
                ->icon('heroicon-o-calendar-days')
                ->modalDescription(__('Whole days in Addis Ababa, at most a year.'))
                ->fillForm(fn (): array => ['from' => $this->from, 'to' => $this->to])
                ->schema([
                    DatePicker::make('from')->label(__('From'))->required()->native(false)->format('Y-m-d'),
                    DatePicker::make('to')->label(__('To'))->required()->native(false)->format('Y-m-d')->afterOrEqual('from'),
                ])
                ->action(function (array $data, Action $action): void {
                    $from = is_string($data['from'] ?? null) ? $data['from'] : '';
                    $to = is_string($data['to'] ?? null) ? $data['to'] : '';
                    try {
                        [$start, $end] = self::bounds($from, $to);
                        app(AiGovernance::class)->rates(StepUpCode::user(), $start, $end);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title(__('Not changed'))->body($e->getMessage())->send();
                        $action->halt();

                        return;
                    }
                    $this->from = $from;
                    $this->to = $to;
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('capability')->label(__('Capability'))->fontFamily('mono'),
                TextColumn::make('locale')->label(__('Language'))->badge(),
                TextColumn::make('suggestions')->label(__('Suggestions')),
                TextColumn::make('accepted')->label(__('Accepted')),
                TextColumn::make('rejected')->label(__('Rejected')),
                TextColumn::make('ignored')->label(__('Ignored')),
                TextColumn::make('open')->label(__('Open')),
                TextColumn::make('rate_text')->label(__('Acceptance rate'))->placeholder('—'),
            ]);
    }
}
