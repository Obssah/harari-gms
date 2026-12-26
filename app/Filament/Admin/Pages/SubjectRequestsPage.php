<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Audit\AuditLogLabels;
use App\Actions\Audit\SubjectRequests;
use App\Domain\Audit\SubjectRequestNotFound;
use App\Domain\Audit\SubjectRequestRefused;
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
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
 * C21, the register of data-subject requests (staff-console-map.md §4;
 * FM-068; DPIA §7; LEG-13; Q120; issue #560), over SubjectRequests
 * (#319). The auditor and the DPO read every request; the DPO records one
 * received in person, by letter, email or phone (a filer's own request
 * from the citizen site arrives by itself, #325), extends it once, and
 * closes it with an outcome. A request is due 30 days after it was
 * received (⚠ LQ-01). Every change is audited in the database.
 */
final class SubjectRequestsPage extends Page implements HasTable
{
    use AuditReviewersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [SubjectRequestRefused::class, SubjectRequestNotFound::class];

    protected string $view = 'filament.admin.pages.subject-requests';

    protected static ?string $slug = 'subject-requests';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    public static function getNavigationLabel(): string
    {
        return __('Data-subject requests');
    }

    public function getTitle(): string
    {
        return __('Data-subject requests');
    }

    /** @return array<string, string> channel => how the request came */
    public static function channels(): array
    {
        return ['site' => __('Citizen site'), 'in_person' => __('In person'), 'letter' => __('Letter'), 'email' => __('Email'), 'phone' => __('Phone')];
    }

    /** @return array<string, string> kind => who asked */
    public static function requesters(): array
    {
        return [
            'case_filer' => __('The filer of a case'),
            'staff_member' => __('A staff member'),
            'reported_official' => __('A reported official'),
            'other' => __('Someone else'),
        ];
    }

    /** @return array<string, string> right => what was asked for */
    public static function rights(): array
    {
        return [
            'information' => __('To be informed'),
            'access' => __('Access'),
            'rectification' => __('Correction'),
            'erasure' => __('Erasure'),
            'restriction' => __('Restriction'),
            'objection' => __('Objection'),
            'portability' => __('Portability'),
        ];
    }

    /** @return array<string, string> outcome => how the request ended */
    public static function outcomes(): array
    {
        return ['fulfilled' => __('Fulfilled'), 'partly_fulfilled' => __('Partly fulfilled'), 'refused' => __('Refused'), 'withdrawn' => __('Withdrawn')];
    }

    /**
     * Every request, open ones first and soonest due, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(SubjectRequests::class)->list($this->user()) as $request) {
            $rows[$request['id']] = $request + [
                'received' => self::time($request['received_at']),
                'channel_name' => self::channels()[$request['channel']] ?? $request['channel'],
                'requester' => self::requesters()[$request['requester_kind']] ?? $request['requester_kind'],
                'concerns' => $request['case_reference'] ?? $request['staff_name'],
                'rights_names' => implode(', ', array_map(fn (string $right): string => self::rights()[$right] ?? $right, $request['rights'])),
                'due' => $request['extended_to'] === null ? $request['due_on']
                    : __(':to, extended from :from: :reason', ['to' => $request['extended_to'], 'from' => $request['due_on'], 'reason' => (string) $request['extension_reason']]),
                'state' => match (true) {
                    $request['closed_at'] !== null => __(':outcome :at: :note', [
                        'outcome' => self::outcomes()[(string) $request['outcome']] ?? (string) $request['outcome'],
                        'at' => self::time($request['closed_at']),
                        'note' => (string) $request['outcome_note'],
                    ]),
                    $request['late'] => __('Open, late'),
                    default => __('Open'),
                },
                'recorded' => $request['recorded_by_name'] ?? __('The filer, on the citizen site'),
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
                TextColumn::make('received')->label(__('Received')),
                TextColumn::make('channel_name')->label(__('By')),
                TextColumn::make('requester')->label(__('Who asked')),
                TextColumn::make('concerns')->label(__('Case or staff account'))->placeholder('—'),
                TextColumn::make('rights_names')->label(__('Rights'))->wrap(),
                TextColumn::make('summary')->label(__('Summary'))->wrap(),
                TextColumn::make('due')->label(__('Due'))->wrap(),
                TextColumn::make('state')->label(__('Status'))->wrap()
                    ->color(fn (array $record): ?string => ($record['late'] ?? false) === true ? 'danger' : null),
                TextColumn::make('recorded')->label(__('Recorded by')),
            ])
            ->recordActions([
                Action::make('extend')
                    ->label(__('Extend'))
                    ->visible(fn (array $record): bool => $this->isDpo() && $record['closed_at'] === null && $record['extended_to'] === null)
                    ->modalDescription(__('Once only, to a date at most 30 days after it was due, with the reason.'))
                    ->schema([
                        DatePicker::make('to')->label(__('New due date'))->native(false)->format('Y-m-d')->required(),
                        Textarea::make('reason')->label(__('Reason'))->required()->minLength(10)->maxLength(2000),
                    ])
                    ->action(fn (array $record, array $data, Action $action) => $this->change($action, fn () => app(SubjectRequests::class)->extend(
                        $this->user(), (string) $record['id'], CarbonImmutable::parse(self::text($data, 'to')), self::text($data, 'reason'), StaffAddress::current(),
                    ))),
                Action::make('close')
                    ->label(__('Close'))
                    ->visible(fn (array $record): bool => $this->isDpo() && $record['closed_at'] === null)
                    ->modalDescription(__('A closed request cannot be changed. A request to erase a case under a legal hold cannot be closed as fulfilled.'))
                    ->schema([
                        Select::make('outcome')->label(__('Outcome'))->options(self::outcomes())->required(),
                        Textarea::make('note')->label(__('What was done'))->required()->minLength(10)->maxLength(2000),
                    ])
                    ->action(fn (array $record, array $data, Action $action) => $this->change($action, fn () => app(SubjectRequests::class)->close(
                        $this->user(), (string) $record['id'], self::text($data, 'outcome'), self::text($data, 'note'), StaffAddress::current(),
                    ))),
            ])
            ->emptyStateHeading(__('No data-subject request yet.'));
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('record')
                ->label(__('Record a request'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->isDpo())
                ->modalDescription(__('A request is due 30 days after it was received. A filer proves the case is theirs with the receipt and PIN.'))
                ->schema([
                    DateTimePicker::make('received_at')->label(__('Received at (Addis Ababa time)'))->seconds(false)->native(false)
                        ->timezone(EthiopianCalendar::timezone())->required(),
                    Select::make('channel')->label(__('By'))->options(array_diff_key(self::channels(), ['site' => true]))->required(),
                    Select::make('requester_kind')->label(__('Who asked'))->options(self::requesters())->required()->live(),
                    TextInput::make('case_reference')->label(__('Case reference'))->maxLength(40)
                        ->required(fn (Get $get): bool => $get('requester_kind') === 'case_filer')
                        ->visible(fn (Get $get): bool => $get('requester_kind') !== 'staff_member'),
                    TextInput::make('staff_email')->label(__('Their staff email'))->email()->maxLength(254)
                        ->required(fn (Get $get): bool => $get('requester_kind') === 'staff_member')
                        ->visible(fn (Get $get): bool => $get('requester_kind') === 'staff_member'),
                    CheckboxList::make('rights')->label(__('Rights asked for'))->options(self::rights())->required(),
                    Textarea::make('summary')->label(__('Summary'))->required()->minLength(10)->maxLength(2000),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn () => $this->record($data))),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function record(array $data): void
    {
        $kind = self::text($data, 'requester_kind');
        $case = null;
        $staff = null;
        if ($kind === 'staff_member') {
            $staff = app(AuditLogLabels::class)->staffByEmail($this->user(), self::text($data, 'staff_email'));
            if ($staff === null) {
                throw new InvalidArgumentException(__('No staff account has that email.'));
            }
        } elseif (self::text($data, 'case_reference') !== '') {
            $case = app(SubjectRequests::class)->caseByReference($this->user(), self::text($data, 'case_reference'));
            if ($case === null) {
                throw new InvalidArgumentException(__('No case has that reference.'));
            }
        }

        app(SubjectRequests::class)->record(
            $this->user(),
            CarbonImmutable::parse(self::text($data, 'received_at'), (string) config('app.timezone')),
            self::text($data, 'channel'),
            $kind,
            $case,
            $staff,
            array_values(array_filter(is_array($data['rights'] ?? null) ? $data['rights'] : [], 'is_string')),
            self::text($data, 'summary'),
            StaffAddress::current(),
        );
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
            throw new LogicException('The register of data-subject requests needs a signed-in staff member.');
        }

        return $user;
    }
}
