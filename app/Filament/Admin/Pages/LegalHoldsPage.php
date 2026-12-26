<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Audit\AuditLogLabels;
use App\Actions\Audit\LegalHolds;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Audit\LegalHoldAlreadyReleased;
use App\Domain\Audit\LegalHoldNotFound;
use App\Domain\Audit\LegalHoldReason;
use App\Domain\Audit\LegalHoldRefused;
use App\Domain\Audit\LegalHoldScope;
use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;
use LogicException;
use UnitEnum;

/**
 * C21, legal holds (staff-console-map.md §4; data-model.md §9; Q47; Q172;
 * issue #562), over LegalHolds (#82). The auditor and the DPO read every
 * hold. The DPO places one on a case, on every case of one lead office or
 * on all cases; a DPO or an auditor who did not place it lifts it. Both
 * need a fresh authenticator code. While a hold is open, no retention or
 * deletion step touches the cases it covers. Every change is audited in
 * the database.
 */
final class LegalHoldsPage extends Page implements HasTable
{
    use AuditReviewersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [LegalHoldRefused::class, LegalHoldNotFound::class, LegalHoldAlreadyReleased::class];

    protected string $view = 'filament.admin.pages.legal-holds';

    protected static ?string $slug = 'legal-holds';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 5;

    // Not the lock: the menu keeps that for entries the person cannot open (issue #1172).
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    public static function getNavigationLabel(): string
    {
        return __('Legal holds');
    }

    public function getTitle(): string
    {
        return __('Legal holds');
    }

    /** @return array<string, string> reason code => why the hold is kept */
    public static function reasons(): array
    {
        return [
            LegalHoldReason::Litigation->value => __('A court case'),
            LegalHoldReason::Investigation->value => __('An investigation'),
            LegalHoldReason::Regulator->value => __('A regulator asked'),
            LegalHoldReason::Audit->value => __('An audit'),
            LegalHoldReason::Other->value => __('Another reason'),
        ];
    }

    /**
     * Every hold, open ones first and newest first, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(LegalHolds::class)->list($this->user()) as $hold) {
            $rows[$hold['id']] = $hold + [
                'covers' => match ($hold['scope_kind']) {
                    LegalHoldScope::Case->value => $hold['case_reference'] === null
                        ? __('One case you do not see')
                        : __('Case :reference', ['reference' => $hold['case_reference']]),
                    LegalHoldScope::Office->value => __('Every case of :office', [
                        'office' => $hold['office_code'] === null ? __('an office no longer listed') : $hold['office_code'].' · '.$hold['office_name'],
                    ]),
                    default => __('Every case'),
                },
                'why' => (self::reasons()[$hold['reason_code']] ?? $hold['reason_code']).': '.$hold['reason'],
                'placed' => __(':name, :at', ['name' => $hold['placed_by_name'], 'at' => self::time($hold['placed_at'])]),
                'state' => $hold['released_at'] === null ? __('In force') : __('Lifted by :name, :at: :reason', [
                    'name' => (string) $hold['released_by_name'],
                    'at' => self::time($hold['released_at']),
                    'reason' => (string) $hold['release_reason'],
                ]),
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
                TextColumn::make('covers')->label(__('Covers'))->wrap(),
                TextColumn::make('why')->label(__('Why'))->wrap(),
                TextColumn::make('placed')->label(__('Placed by')),
                TextColumn::make('state')->label(__('Status'))->wrap()
                    ->color(fn (array $record): ?string => $record['released_at'] === null ? 'warning' : null),
            ])
            ->recordActions([
                Action::make('lift')
                    ->label(__('Lift'))
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['released_at'] === null && $record['placed_by'] !== $this->user()->id
                        && app(AdminPanelAccess::class)->hasAny($this->user(), ['dpo', 'auditor']))
                    ->modalDescription(__('Once lifted, the retention periods apply again to the cases it covered. The person who placed a hold cannot lift it.'))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(function (array $record, array $data, Action $action): void {
                        $case = is_string($record['case_id']) ? $record['case_id'] : null;
                        StepUpCode::grant($action, LegalHolds::RELEASE_ACTION, $case, $data);
                        ConsoleChange::run($action, function () use ($record, $case, $data): bool {
                            app(LegalHolds::class)->release($this->user(), (string) $record['id'], $case, ReasonField::from($data), StaffAddress::current());

                            return true;
                        }, self::REFUSALS);
                    }),
            ])
            ->emptyStateHeading(__('No legal hold yet.'));
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('place')
                ->label(__('Place a hold'))
                ->icon('heroicon-o-lock-closed')
                ->visible(fn (): bool => $this->isDpo())
                ->modalDescription(__('While the hold is in force, no retention or deletion step touches the cases it covers.'))
                ->schema([
                    Select::make('scope')->label(__('Covers'))->required()->live()->options([
                        LegalHoldScope::Case->value => __('One case'),
                        LegalHoldScope::Office->value => __('Every case of one office'),
                        LegalHoldScope::All->value => __('Every case'),
                    ]),
                    TextInput::make('case_reference')->label(__('Case reference'))->maxLength(40)
                        ->required(fn (Get $get): bool => $get('scope') === LegalHoldScope::Case->value)
                        ->visible(fn (Get $get): bool => $get('scope') === LegalHoldScope::Case->value),
                    Select::make('office_id')->label(__('Office'))->options(fn (): array => $this->offices())->searchable()
                        ->required(fn (Get $get): bool => $get('scope') === LegalHoldScope::Office->value)
                        ->visible(fn (Get $get): bool => $get('scope') === LegalHoldScope::Office->value),
                    Select::make('reason_code')->label(__('Kept for'))->options(self::reasons())->required(),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(fn (array $data, Action $action) => $this->place($action, $data)),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function place(Action $action, array $data): void
    {
        ConsoleChange::run($action, function () use ($action, $data): bool {
            $scope = LegalHoldScope::from(self::text($data, 'scope'));
            $target = match ($scope) {
                LegalHoldScope::Case => app(AuditLogLabels::class)->caseByReference($this->user(), trim(self::text($data, 'case_reference')))
                    ?? throw new InvalidArgumentException(__('No case you can see has that reference.')),
                LegalHoldScope::Office => self::text($data, 'office_id'),
                LegalHoldScope::All => null,
            };

            StepUpCode::grant($action, LegalHolds::PLACE_ACTION, $scope === LegalHoldScope::Case ? $target : null, $data);
            app(LegalHolds::class)->place(
                $this->user(), $scope, $target, LegalHoldReason::from(self::text($data, 'reason_code')), ReasonField::from($data), StaffAddress::current(),
            );

            return true;
        }, self::REFUSALS);
    }

    /** @return array<string, string> active offices by id, as "CODE · name" */
    private function offices(): array
    {
        $options = [];
        foreach (app(OrgDirectory::class)->tree($this->user()) as $office) {
            if ($office['active']) {
                $options[$office['id']] = $office['code'].' · '.$office['name'];
            }
        }

        return $options;
    }

    private function isDpo(): bool
    {
        return app(AdminPanelAccess::class)->hasAny($this->user(), ['dpo']);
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
            throw new LogicException('Legal holds need a signed-in staff member.');
        }

        return $user;
    }
}
