<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\Hotlines;
use App\Domain\Config\HotlineChangeRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Hotline and emergency numbers (screens A01, A02b, B04; next to D16;
 * issue #406; Q09, Q160). The four kinds, each with its number, whether
 * the client has confirmed it and whether the citizen sites show it.
 * "Change" takes a reason and a fresh authenticator code, and calls
 * App\Actions\Config\Hotlines, which keeps and audits each change.
 */
final class HotlineNumbers extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.hotline-numbers';

    protected static ?string $slug = 'hotlines';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Content & channels';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-phone';

    public static function getNavigationLabel(): string
    {
        return __('Hotlines');
    }

    public function getTitle(): string
    {
        return __('Hotline and emergency numbers');
    }

    /**
     * One row per kind, the GMS hotline included before it has a number.
     *
     * @return array<string, array{kind: string, line: string, number: ?string, emergency: bool, confirmed: bool, shown: bool, changed_by_name: ?string, changed_at: ?string}>
     */
    public function rows(): array
    {
        $saved = [];
        foreach (app(Hotlines::class)->list(StepUpCode::user()) as $row) {
            $saved[$row['kind']] = $row;
        }

        $rows = [];
        foreach (Hotlines::KINDS as $kind) {
            $row = $saved[$kind] ?? null;
            $rows[$kind] = [
                'kind' => $kind,
                'line' => __('api.hotline.'.$kind),
                'number' => $row['number'] ?? null,
                'emergency' => $kind !== 'gms',
                'confirmed' => $row['confirmed'] ?? false,
                'shown' => $row['shown'] ?? false,
                'changed_by_name' => $row['changed_by_name'] ?? null,
                'changed_at' => $row['changed_at'] ?? null,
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
                TextColumn::make('line')->label(__('Line')),
                TextColumn::make('number')->label(__('Number'))->placeholder(__('Not set')),
                IconColumn::make('emergency')->label(__('Emergency'))->boolean(),
                IconColumn::make('confirmed')->label(__('Confirmed by the client'))->boolean(),
                IconColumn::make('shown')->label(__('Shown to citizens'))->boolean(),
                TextColumn::make('changed_by_name')->label(__('Last changed by'))->placeholder('—'),
                TextColumn::make('changed_at')->label(__('Changed at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone())->placeholder('—'),
            ])
            ->recordActions([$this->changeAction()]);
    }

    private function changeAction(): Action
    {
        return Action::make('change')
            ->label(__('Change'))
            ->icon('heroicon-o-pencil-square')
            ->modalHeading(fn (array $record): string => __('Change: :line', ['line' => $record['line']]))
            ->fillForm(fn (array $record): array => [
                'number' => $record['number'],
                'confirmed' => $record['confirmed'],
                'shown' => $record['number'] === null ? true : $record['shown'],
            ])
            ->schema([
                TextInput::make('number')
                    ->label(__('Number'))
                    ->helperText(__('3 to 10 digits. Spaces and dashes are dropped.'))
                    ->required()
                    ->maxLength(20)
                    ->regex('/^[0-9 -]+$/'),
                Toggle::make('confirmed')->label(__('The client has confirmed this number')),
                Toggle::make('shown')->label(__('Show it on the citizen sites')),
                ReasonField::make(),
                StepUpCode::field(),
            ])
            ->action(function (array $data, array $record, Action $action): void {
                StepUpCode::grant($action, Hotlines::STEP_UP, null, $data);

                ConsoleChange::run($action, fn (): bool => app(Hotlines::class)->set(
                    StepUpCode::user(),
                    $record['kind'],
                    is_string($data['number'] ?? null) ? $data['number'] : '',
                    ($data['confirmed'] ?? false) === true,
                    ($data['shown'] ?? false) === true,
                    ReasonField::from($data),
                    StaffAddress::current(),
                ), [HotlineChangeRefused::class]);
            });
    }
}
