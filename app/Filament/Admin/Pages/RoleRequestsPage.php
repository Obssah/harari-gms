<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\DecideRoleRequest;
use App\Actions\Access\ListRoleRequests;
use App\Actions\Access\RequestRole;
use App\Actions\Access\StaffAccounts;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D11, part a: role requests (staff-console-map.md §5; data model §3.7;
 * Q92; issue #420), over RequestRole, DecideRoleRequest and
 * ListRoleRequests (#250). One administrator asks for a role for someone;
 * a second administrator, never the one who asked and never the person it
 * is for, approves or rejects it. Each step takes a fresh authenticator
 * code.
 */
final class RoleRequestsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RoleChangeRefused::class, RoleChangeNotFound::class, RoleChangeNotAllowed::class];

    public const LOCALES = ['har' => 'Harari (har)', 'om' => 'Afaan Oromoo (om)', 'am' => 'Amharic (am)', 'en' => 'English (en)'];

    protected string $view = 'filament.admin.pages.role-requests';

    protected static ?string $slug = 'role-requests';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-plus';

    /** @var ?array<string, string> office and unit names by id, read once per request */
    private ?array $places = null;

    public static function getNavigationLabel(): string
    {
        return __('Role requests');
    }

    public function getTitle(): string
    {
        return __('Role requests');
    }

    /**
     * Keyed by request id, the pending ones first.
     *
     * @return array<string, array{id: string, staff_user_id: string, staff_name: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, scope: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by: ?string, decided_at: ?string, decision_reason: ?string, assignment_id: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ListRoleRequests::class)->handle(StepUpCode::user()) as $request) {
            $rows[$request['id']] = $request + ['scope' => $this->scope($request['scope_kind'], $request['scope_id'], $request['scope_locale'])];
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestRole')
                ->label(__('Request a role'))
                ->icon('heroicon-o-user-plus')
                ->modalDescription(__('A second administrator approves it before it is in force. Never request a role for yourself.'))
                ->schema([
                    Select::make('staff_id')->label(__('Staff member'))->required()->searchable()
                        ->options(fn (): array => $this->people()),
                    Select::make('role')->label(__('Role'))->required()->live()
                        ->options(fn (): array => array_combine(array_keys($this->catalogue()), array_keys($this->catalogue()))),
                    Select::make('scope_kind')->label(__('Scope'))->required()->live()
                        ->options(fn (Get $get): array => $this->scopeKinds($get('role'))),
                    Select::make('scope_id')->label(__('Office or unit'))->required()->searchable()
                        ->visible(fn (Get $get): bool => in_array($get('scope_kind'), ['office', 'unit'], true))
                        ->options(fn (Get $get): array => $this->placesOf($get('scope_kind'))),
                    Select::make('scope_locale')->label(__('Language'))->required()
                        ->visible(fn (Get $get): bool => $get('scope_kind') === 'locale')
                        ->options(self::LOCALES),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, RequestRole::STEP_UP_ACTION, null, $data);
                    ConsoleChange::run($action, fn (): bool => app(RequestRole::class)->handle(
                        StepUpCode::user(), self::text($data, 'staff_id') ?? '', self::text($data, 'role') ?? '',
                        self::text($data, 'scope_kind') ?? '', self::text($data, 'scope_id'), self::text($data, 'scope_locale'),
                        ReasonField::from($data), StaffAddress::current(),
                    ) !== '', self::REFUSALS);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No role has been requested yet.'))
            ->columns([
                TextColumn::make('decision')->label(__('Decision'))->badge()
                    ->state(fn (array $record): string => $record['decision'] ?? 'pending')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => __('Approved'), 'rejected' => __('Rejected'), default => __('Pending'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success', 'rejected' => 'danger', default => 'warning',
                    }),
                TextColumn::make('staff_name')->label(__('For')),
                TextColumn::make('role')->label(__('Role'))->fontFamily('mono'),
                TextColumn::make('scope')->label(__('Scope')),
                TextColumn::make('reason')->label(__('Reason'))->wrap(),
                TextColumn::make('requested_by_name')->label(__('Requested by')),
                TextColumn::make('requested_at')->label(__('Requested at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone()),
                TextColumn::make('decision_reason')->label(__('Decision reason'))->wrap()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (array $record): bool => $this->decidable($record))
                    ->modalDescription(__('The role is in force at once, and the person\'s case scopes follow it.'))
                    ->schema([
                        Textarea::make('note')->label(__('Note (optional)'))->maxLength(2000),
                        StepUpCode::field(),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => $this->decide($action, $record['id'], true, self::text($data, 'note'), $data)),
                Action::make('reject')
                    ->label(__('Reject'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $this->decidable($record))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(fn (array $data, array $record, Action $action) => $this->decide($action, $record['id'], false, ReasonField::from($data), $data)),
            ]);
    }

    /**
     * Pending, and neither asked by nor for the signed-in administrator.
     *
     * @param  array<string, mixed>  $record
     */
    public function decidable(array $record): bool
    {
        $me = StepUpCode::user()->id;

        return ($record['decision'] ?? null) === null && ($record['requested_by'] ?? $me) !== $me && ($record['staff_user_id'] ?? $me) !== $me;
    }

    /** @param  array<string, mixed>  $data */
    private function decide(Action $action, string $requestId, bool $approve, ?string $reason, array $data): void
    {
        StepUpCode::grant($action, DecideRoleRequest::STEP_UP_ACTION, null, $data);
        ConsoleChange::run($action, function () use ($requestId, $approve, $reason): bool {
            app(DecideRoleRequest::class)->handle(StepUpCode::user(), $requestId, $approve, $reason, StaffAddress::current());

            return true;
        }, self::REFUSALS);
    }

    /** @return array<string, string> active accounts, other than the signed-in administrator */
    private function people(): array
    {
        $me = StepUpCode::user()->id;
        $people = [];
        foreach (app(StaffAccounts::class)->list(StepUpCode::user()) as $account) {
            if ($account['status'] === 'active' && $account['id'] !== $me) {
                $people[$account['id']] = $account['name'].' · '.$account['email'];
            }
        }

        return $people;
    }

    /** @return array<string, list<string>> */
    private function catalogue(): array
    {
        return app(StaffAccounts::class)->catalogue(StepUpCode::user());
    }

    /** @return array<string, string> */
    private function scopeKinds(mixed $role): array
    {
        $labels = [
            'region' => __('The whole region'), 'office' => __('An office'), 'unit' => __('A unit'),
            'locale' => __('A language'), 'independent_queue' => __('The independent queue'),
        ];
        $kinds = is_string($role) ? ($this->catalogue()[$role] ?? []) : [];

        return array_intersect_key($labels, array_flip($kinds));
    }

    /** @return array<string, string> active offices or units, by id */
    private function placesOf(mixed $kind): array
    {
        $places = [];
        foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
            if ($kind === 'office' && $office['active']) {
                $places[$office['id']] = $office['code'].' · '.$office['name'];
            }
            foreach ($office['units'] as $unit) {
                if ($kind === 'unit' && $unit['active']) {
                    $places[$unit['id']] = $office['code'].' / '.$unit['code'].' · '.$unit['name'];
                }
            }
        }

        return $places;
    }

    private function scope(string $kind, ?string $id, ?string $locale): string
    {
        if ($this->places === null) {
            $this->places = $this->placesOf('office') + $this->placesOf('unit');
        }

        return match ($kind) {
            'region' => __('The whole region'),
            'independent_queue' => __('The independent queue'),
            'locale' => self::LOCALES[$locale ?? ''] ?? (string) $locale,
            default => $this->places[$id ?? ''] ?? (string) $id,
        };
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
