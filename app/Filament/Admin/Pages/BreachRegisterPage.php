<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Audit\BreachRegister;
use App\Domain\Audit\BreachNotFound;
use App\Domain\Audit\BreachRefused;
use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;
use UnitEnum;

/**
 * C21, the breach register (staff-console-map.md §4; DPIA §9; LEG-08 to
 * LEG-10; Q113; issue #558), over BreachRegister (#305). The auditor and
 * the DPO read every entry; the DPO records a breach, the notice to the
 * Ethiopian Communications Authority (due within 72 hours of becoming
 * aware of it), the notice to the data subjects or the exemption relied
 * on instead (⚠ LQ-07), and closes it. Every change is audited in the
 * database.
 */
final class BreachRegisterPage extends Page implements HasTable
{
    use AuditReviewersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [BreachRefused::class, BreachNotFound::class];

    protected string $view = 'filament.admin.pages.breach-register';

    protected static ?string $slug = 'breaches';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-exclamation';

    public static function getNavigationLabel(): string
    {
        return __('Breach register');
    }

    public function getTitle(): string
    {
        return __('Breach register');
    }

    /** @return array<string, string> kind of data => what it is */
    public static function dataClasses(): array
    {
        return [
            'case_data' => __('Case content'),
            'identity_contact' => __('Filer identity and contact details'),
            'vault' => __('Sealed identities (vault)'),
            'vault_contact' => __('Sealed contact details (vault)'),
            'evidence' => __('Evidence files'),
            'backups' => __('Backups'),
        ];
    }

    /**
     * Every entry, open ones first, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(BreachRegister::class)->list($this->user()) as $breach) {
            $rows[$breach['id']] = $breach + [
                'aware' => self::time($breach['aware_at']),
                'kinds' => implode(', ', array_map(fn (string $class): string => self::dataClasses()[$class] ?? $class, $breach['data_classes'])),
                'readable' => $breach['unintelligible'] ? __('No, unreadable to whoever got it') : __('Yes'),
                'recorded' => __(':at by :name', ['at' => self::time($breach['recorded_at']), 'name' => $breach['recorded_by_name']]),
                'regulator' => self::regulator($breach),
                'subjects' => match (true) {
                    $breach['subjects_notified_at'] !== null => __('Told :at', ['at' => self::time($breach['subjects_notified_at'])]),
                    $breach['subjects_exemption'] !== null => __('Not told: :exemption', ['exemption' => $breach['subjects_exemption']]),
                    default => __('Not yet'),
                },
                'state' => $breach['closed_at'] === null ? __('Open') : __('Closed :at', ['at' => self::time($breach['closed_at'])]),
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('aware')->label(__('Known since')),
                TextColumn::make('summary')->label(__('What happened'))->wrap(),
                TextColumn::make('kinds')->label(__('Data'))->wrap(),
                TextColumn::make('records_affected')->label(__('Records affected'))->placeholder(__('Not known')),
                TextColumn::make('readable')->label(__('Readable')),
                TextColumn::make('regulator')->label(__('ECA notice'))->wrap()
                    ->color(fn (array $record): ?string => ($record['regulator_late'] ?? false) === true ? 'danger' : null),
                TextColumn::make('subjects')->label(__('Data subjects'))->wrap(),
                TextColumn::make('state')->label(__('Status')),
                TextColumn::make('recorded')->label(__('Recorded')),
            ])
            ->recordActions([
                Action::make('regulator_notified')
                    ->label(__('ECA told'))
                    ->visible(fn (array $record): bool => $this->isDpo() && $record['closed_at'] === null && $record['regulator_notified_at'] === null)
                    ->modalDescription(__('When the Ethiopian Communications Authority was told, and the reference it gave.'))
                    ->schema([
                        self::timeField('at', __('Told at (Addis Ababa time)')),
                        TextInput::make('reference')->label(__('ECA reference'))->required()->maxLength(200),
                    ])
                    ->action(fn (array $record, array $data, Action $action) => $this->change($action, fn () => app(BreachRegister::class)->regulatorNotified(
                        $this->user(), (string) $record['id'], self::at($data, 'at'), self::text($data, 'reference'), StaffAddress::current(),
                    ))),
                Action::make('subjects_notified')
                    ->label(__('Data subjects told'))
                    ->visible(fn (array $record): bool => $this->subjectsOpen($record))
                    ->schema([self::timeField('at', __('Told at (Addis Ababa time)'))])
                    ->action(fn (array $record, array $data, Action $action) => $this->change($action, fn () => app(BreachRegister::class)->subjectsNotified(
                        $this->user(), (string) $record['id'], self::at($data, 'at'), StaffAddress::current(),
                    ))),
                Action::make('subjects_exempt')
                    ->label(__('Not telling the data subjects'))
                    ->visible(fn (array $record): bool => $this->subjectsOpen($record))
                    ->modalDescription(__('The exemption relied on instead of telling them, such as data unreadable to whoever got it. ⚠ The exemptions need legal confirmation.'))
                    ->schema([Textarea::make('exemption')->label(__('Exemption relied on'))->required()->minLength(10)->maxLength(2000)])
                    ->action(fn (array $record, array $data, Action $action) => $this->change($action, fn () => app(BreachRegister::class)->subjectsExempt(
                        $this->user(), (string) $record['id'], self::text($data, 'exemption'), StaffAddress::current(),
                    ))),
                Action::make('close')
                    ->label(__('Close'))
                    ->color('gray')
                    ->visible(fn (array $record): bool => $this->isDpo() && $record['closed_at'] === null)
                    ->requiresConfirmation()
                    ->modalDescription(__('A closed entry cannot be changed. The ECA and the data subjects must be dealt with first.'))
                    ->action(fn (array $record, Action $action) => $this->change($action, fn () => app(BreachRegister::class)->close(
                        $this->user(), (string) $record['id'], StaffAddress::current(),
                    ))),
            ])
            ->emptyStateHeading(__('No breach recorded.'));
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('record')
                ->label(__('Record a breach'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->isDpo())
                ->modalDescription(__('The ECA must be told within 72 hours of when the breach became known.'))
                ->schema([
                    self::timeField('aware_at', __('Known since (Addis Ababa time)')),
                    Textarea::make('summary')->label(__('What happened'))->required()->minLength(10)->maxLength(2000),
                    CheckboxList::make('data_classes')->label(__('Data'))->options(self::dataClasses())->required(),
                    TextInput::make('records_affected')->label(__('Records affected, if known'))->integer()->minValue(0),
                    Toggle::make('unintelligible')->label(__('The data was unreadable to whoever got it, such as encrypted'))
                        ->helperText(__('Never so for case content.')),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn () => app(BreachRegister::class)->record(
                    $this->user(),
                    self::at($data, 'aware_at'),
                    self::text($data, 'summary'),
                    array_values(array_filter(is_array($data['data_classes'] ?? null) ? $data['data_classes'] : [], 'is_string')),
                    is_numeric($data['records_affected'] ?? null) ? (int) $data['records_affected'] : null,
                    ($data['unintelligible'] ?? false) === true,
                    StaffAddress::current(),
                ))),
        ];
    }

    /** @param  array<string, mixed>  $breach */
    private static function regulator(array $breach): string
    {
        if (is_string($breach['regulator_notified_at'] ?? null)) {
            $told = ['at' => self::time($breach['regulator_notified_at']), 'reference' => (string) $breach['regulator_reference']];

            return $breach['regulator_late'] === true
                ? __('Told :at, late; reference :reference', $told)
                : __('Told :at; reference :reference', $told);
        }

        $due = ['due' => self::time((string) $breach['regulator_due_at'])];

        return $breach['regulator_late'] === true ? __('Overdue since :due', $due) : __('Due by :due', $due);
    }

    /**
     * Whether the DPO may still tell the data subjects or record an
     * exemption. A closed entry has always dealt with them already.
     *
     * @param  array<string, mixed>  $record
     */
    private function subjectsOpen(array $record): bool
    {
        return $this->isDpo() && $record['subjects_notified_at'] === null && $record['subjects_exemption'] === null;
    }

    private function isDpo(): bool
    {
        return app(AdminPanelAccess::class)->hasAny($this->user(), ['dpo']);
    }

    private function change(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, function () use ($change): bool {
            $change();

            return true;
        }, self::REFUSALS);
    }

    private static function timeField(string $name, string $label): DateTimePicker
    {
        return DateTimePicker::make($name)->label($label)->seconds(false)->native(false)
            ->timezone(EthiopianCalendar::timezone())->required();
    }

    /**
     * The picked time. The picker shows Addis Ababa time and hands back the
     * application's time zone.
     *
     * @param  array<string, mixed>  $data
     */
    private static function at(array $data, string $key): CarbonImmutable
    {
        return CarbonImmutable::parse(self::text($data, $key), (string) config('app.timezone'));
    }

    private static function time(string $at): string
    {
        return CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('The breach register needs a signed-in staff member.');
        }

        return $user;
    }
}
