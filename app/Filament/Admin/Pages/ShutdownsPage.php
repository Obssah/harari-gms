<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Sla\DeclareShutdown;
use App\Actions\Sla\EndShutdown;
use App\Actions\Sla\ListShutdowns;
use App\Domain\Sla\ShutdownAlreadyDeclared;
use App\Domain\Sla\ShutdownNotFound;
use App\Domain\Sla\ShutdownRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Admin\Pages\Concerns\ShutdownOfficersOnly;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D05 shutdowns (staff-console-map.md §5; sla-escalation.md §7; Q25;
 * issue #416), over ListShutdowns, DeclareShutdown and EndShutdown (#248).
 * While a shutdown is open every running clock pauses. Declaring and
 * ending each take a reason and a fresh authenticator code, and either
 * may be backdated up to 72 hours, because a shutdown may stop anyone
 * from declaring it at once.
 */
final class ShutdownsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;
    use ShutdownOfficersOnly;

    public const REFUSALS = [ShutdownRefused::class, ShutdownAlreadyDeclared::class, ShutdownNotFound::class];

    protected string $view = 'filament.admin.pages.shutdowns';

    protected static ?string $slug = 'shutdowns';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 7;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-signal-slash';

    public static function getNavigationLabel(): string
    {
        return __('Shutdowns');
    }

    public function getTitle(): string
    {
        return __('Shutdowns');
    }

    /**
     * Keyed by shutdown id, the open one first.
     *
     * @return array<string, array{id: string, kind: string, started_at: string, backdated: bool, reason: string, public_note_key: string, declared_by: string, declared_by_name: string, declared_at: string, open: bool, ended_at: ?string, ended_by: ?string, ended_by_name: ?string, end_recorded_at: ?string, end_reason: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ListShutdowns::class)->handle(StepUpCode::user()) as $shutdown) {
            $rows[$shutdown['id']] = $shutdown;
        }

        return $rows;
    }

    public function hasOpenShutdown(): bool
    {
        foreach ($this->rows() as $row) {
            if ($row['open']) {
                return true;
            }
        }

        return false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('declare')
                ->label(__('Declare shutdown'))
                ->icon('heroicon-o-signal-slash')
                ->color('danger')
                ->visible(fn (): bool => ! $this->hasOpenShutdown())
                ->modalDescription(__('Every running clock pauses from the start you give. Leave the start empty for now; it may be up to 72 hours back.'))
                ->schema([
                    Select::make('kind')->label(__('Kind'))->required()->options(self::kinds()),
                    self::timeField('started_at', __('Started at (Addis Ababa time)')),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, DeclareShutdown::STEP_UP_ACTION, null, $data);
                    ConsoleChange::run($action, fn (): bool => app(DeclareShutdown::class)->handle(
                        StepUpCode::user(), self::text($data, 'kind') ?? '', self::time($data, 'started_at'),
                        ReasonField::from($data), null, StaffAddress::current(),
                    ) !== '', self::REFUSALS);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $zone = EthiopianCalendar::timezone();

        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No shutdown has been declared.'))
            ->columns([
                TextColumn::make('kind')->label(__('Kind'))->badge()
                    ->formatStateUsing(fn (string $state): string => self::kinds()[$state] ?? $state),
                IconColumn::make('open')->label(__('Open'))->boolean(),
                TextColumn::make('started_at')->label(__('Started'))->dateTime('Y-m-d H:i', $zone),
                IconColumn::make('backdated')->label(__('Backdated'))->boolean(),
                TextColumn::make('declared_by_name')->label(__('Declared by')),
                TextColumn::make('reason')->label(__('Reason'))->wrap(),
                TextColumn::make('ended_at')->label(__('Ended'))->dateTime('Y-m-d H:i', $zone)->placeholder('—'),
                TextColumn::make('ended_by_name')->label(__('Ended by'))->placeholder('—'),
                TextColumn::make('end_reason')->label(__('End reason'))->wrap()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('end')
                    ->label(__('End'))
                    ->icon('heroicon-o-signal')
                    ->visible(fn (array $record): bool => $record['open'])
                    ->modalDescription(__('The paused clocks run again from the end you give. Leave it empty for now; it may be up to 72 hours back, and not before the start.'))
                    ->schema([
                        self::timeField('ended_at', __('Ended at (Addis Ababa time)')),
                        ReasonField::make(),
                        StepUpCode::field(),
                    ])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, EndShutdown::STEP_UP_ACTION, null, $data);
                        ConsoleChange::run($action, function () use ($data, $record): bool {
                            app(EndShutdown::class)->handle(
                                StepUpCode::user(), $record['id'], self::time($data, 'ended_at'),
                                ReasonField::from($data), StaffAddress::current(),
                            );

                            return true;
                        }, self::REFUSALS);
                    }),
            ]);
    }

    /** @return array<string, string> */
    private static function kinds(): array
    {
        return ['internet' => __('Internet'), 'sms' => __('SMS'), 'both' => __('Internet and SMS')];
    }

    private static function timeField(string $name, string $label): DateTimePicker
    {
        return DateTimePicker::make($name)->label($label)->seconds(false)->native(false)
            ->timezone(EthiopianCalendar::timezone())
            ->helperText(__('Empty means now.'));
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The picked time as ISO 8601, or null for now. The picker shows Addis
     * Ababa time and hands back the application's time zone.
     *
     * @param  array<string, mixed>  $data
     */
    private static function time(array $data, string $key): ?string
    {
        $value = self::text($data, $key);

        return $value === null ? null : CarbonImmutable::parse($value, (string) config('app.timezone'))->toIso8601String();
    }
}
