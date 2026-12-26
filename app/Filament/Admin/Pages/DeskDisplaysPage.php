<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\WalkInPoints;
use App\Actions\Intake\ManageDeskDisplays;
use App\Domain\Intake\DeskDisplayNotFound;
use App\Domain\Intake\DeskDisplayRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * The citizen displays of the walk-in desks (C14; ADR-0030, proposed;
 * issue #623; Q184), part b. An administrator registers a display for a
 * walk-in location, with a fresh authenticator code, and is shown its
 * one-time enrolment code once, to type on the display within 10 minutes.
 * The administrator retires a display that is lost, replaced or no longer
 * used, also with a fresh code. A display is never deleted. The page never
 * shows a key or a token, and the code only to the administrator who
 * registered the display, until they hide it or leave the page.
 */
final class DeskDisplaysPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DeskDisplayNotFound::class, DeskDisplayRefused::class];

    /** The enrolment code just made, shown once on this page. */
    #[Locked]
    public ?string $enrolmentCode = null;

    /** The name of the display the code is for. */
    #[Locked]
    public ?string $enrolmentFor = null;

    protected string $view = 'filament.admin.pages.desk-displays';

    protected static ?string $slug = 'desk-displays';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-device-tablet';

    /** @var ?array<string, array{label: string, active: bool}> the walk-in locations by id, read once per request */
    private ?array $points = null;

    public static function getNavigationLabel(): string
    {
        return __('Citizen displays');
    }

    public function getTitle(): string
    {
        return __('Citizen displays');
    }

    /**
     * Keyed by id, those not retired first, newest first.
     *
     * @return array<string, array{id: string, walk_in_point_id: string, name: string, state: string, registered_at: string, enrolled_at: ?string, last_seen_on: ?string, retired_at: ?string, location: string, state_label: string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ManageDeskDisplays::class)->list(StepUpCode::user()) as $display) {
            $rows[$display['id']] = $display + [
                'location' => $this->points(true)[$display['walk_in_point_id']] ?? __('Unknown location'),
                'state_label' => self::states()[$display['state']] ?? $display['state'],
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    public static function states(): array
    {
        return [
            'enrolled' => __('Enrolled'),
            'waiting_for_enrolment' => __('Waiting for enrolment'),
            'code_expired' => __('Code expired'),
            'retired' => __('Retired'),
        ];
    }

    public function hideCode(): void
    {
        $this->enrolmentCode = null;
        $this->enrolmentFor = null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('register')
                ->label(__('Register a display'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('You will be shown a one-time code. Type it on the display, on the citizen site\'s display page, within 10 minutes.'))
                ->schema([
                    Select::make('walk_in_point_id')->label(__('Walk-in location'))->required()->searchable()
                        ->options(fn (): array => $this->points(false)),
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(80)
                        ->helperText(__('What the clerk picks, such as "Desk 2, left". Not a person\'s name.')),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, ManageDeskDisplays::STEP_UP_REGISTER, null, $data);
                    $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
                    ConsoleChange::run($action, function () use ($data, $name): bool {
                        $made = app(ManageDeskDisplays::class)->register(
                            StepUpCode::user(), is_string($data['walk_in_point_id'] ?? null) ? $data['walk_in_point_id'] : '', $name, StaffAddress::current(),
                        );
                        $this->enrolmentCode = $made['code'];
                        $this->enrolmentFor = $name;

                        return true;
                    }, self::REFUSALS);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No citizen display yet.'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->wrap(),
                TextColumn::make('location')->label(__('Walk-in location'))->wrap(),
                TextColumn::make('state_label')->label(__('State'))->badge()
                    ->color(fn (array $record): string => match ($record['state'] ?? null) {
                        'enrolled' => 'success',
                        'waiting_for_enrolment' => 'warning',
                        'code_expired' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('registered_at')->label(__('Registered')),
                TextColumn::make('last_seen_on')->label(__('Last seen'))->placeholder('—'),
                TextColumn::make('retired_at')->label(__('Retired'))->placeholder('—'),
            ])
            ->recordActions([
                Action::make('retire')
                    ->label(__('Retire'))
                    ->icon('heroicon-o-archive-box-x-mark')
                    ->color('danger')
                    ->visible(fn (array $record): bool => ($record['state'] ?? null) !== 'retired')
                    ->modalHeading(fn (array $record): string => __('Retire :name', ['name' => $record['name'] ?? '']))
                    ->modalDescription(__('The display stops working at once, and a receipt waiting on it is wiped. To use it again, register it again.'))
                    ->schema([StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, ManageDeskDisplays::STEP_UP_RETIRE, null, $data);
                        ConsoleChange::run($action, function () use ($record): bool {
                            app(ManageDeskDisplays::class)->retire(StepUpCode::user(), is_string($record['id'] ?? null) ? $record['id'] : '', StaffAddress::current());

                            return true;
                        }, self::REFUSALS);
                    }),
            ]);
    }

    /**
     * The walk-in locations by id, as "office code · office name / kebele";
     * only the active ones unless $withInactive.
     *
     * @return array<string, string>
     */
    private function points(bool $withInactive): array
    {
        if ($this->points === null) {
            $this->points = [];
            foreach (app(WalkInPoints::class)->list(StepUpCode::user()) as $point) {
                $this->points[$point['id']] = [
                    'label' => $point['office_code'].' · '.$point['office_name'].($point['kebele_name'] !== null ? ' / '.$point['kebele_name'] : ''),
                    'active' => $point['active'],
                ];
            }
        }

        $labels = [];
        foreach ($this->points as $id => $point) {
            if ($withInactive || $point['active']) {
                $labels[$id] = $point['label'];
            }
        }

        return $labels;
    }
}
