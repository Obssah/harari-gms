<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\DisableStaff;
use App\Actions\Access\EndRole;
use App\Actions\Access\StaffAccounts;
use App\Actions\Access\UnlockStaffAccount;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * D11 part b and D12 (staff-console-map.md §5; data model §3.7; Q92,
 * Q109; issue #422): every staff account with its roles in force, over
 * StaffAccounts. End role and Disable take a reason and a fresh
 * authenticator code; Unlock is for another administrator. No case data.
 */
final class StaffAccountsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use InteractsWithTable;

    public const REFUSALS = [RoleChangeRefused::class, RoleChangeNotFound::class, RoleChangeNotAllowed::class];

    protected string $view = 'filament.admin.pages.staff-accounts';

    protected static ?string $slug = 'staff-accounts';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    /** @var ?array<string, string> office and unit labels by id, read once per request */
    private ?array $places = null;

    public static function getNavigationLabel(): string
    {
        return __('Staff accounts');
    }

    public function getTitle(): string
    {
        return __('Staff accounts');
    }

    /**
     * Keyed by account id, by name.
     *
     * @return array<string, array{id: string, name: string, email: string, status: string, mfa: bool, locked: bool, roles: list<array{assignment_id: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, valid_from: string}>, role_labels: array<string, string>}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(StaffAccounts::class)->list(StepUpCode::user()) as $account) {
            $labels = [];
            foreach ($account['roles'] as $role) {
                $labels[$role['assignment_id']] = $role['role'].' · '.$this->scope($role['scope_kind'], $role['scope_id'], $role['scope_locale']);
            }
            $rows[$account['id']] = $account + ['role_labels' => $labels];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label(__('Name')),
                TextColumn::make('email')->label(__('Email')),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'active' ? __('Active') : __('Disabled'))
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('mfa')->label(__('Authenticator'))
                    ->state(fn (array $record): string => ($record['mfa'] ?? false) ? __('Set up') : __('Not set up')),
                TextColumn::make('locked')->label(__('Sign-in'))->badge()
                    ->state(fn (array $record): string => ($record['locked'] ?? false) ? __('Locked') : __('Open'))
                    ->color(fn (string $state): string => $state === __('Locked') ? 'danger' : 'gray'),
                TextColumn::make('role_labels')->label(__('Roles in force'))->listWithLineBreaks()->placeholder('—'),
            ])
            ->recordActions([
                Action::make('endRole')
                    ->label(__('End role'))
                    ->icon('heroicon-o-minus-circle')
                    ->color('warning')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['status'] ?? null) === 'active' && ($record['role_labels'] ?? []) !== [])
                    ->modalDescription(__('The role ends now, and the case scopes it gave go with it.'))
                    ->schema(fn (array $record): array => [
                        Select::make('assignment_id')->label(__('Role'))->required()->options($record['role_labels'] ?? []),
                        ReasonField::make(),
                        StepUpCode::field(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        StepUpCode::grant($action, EndRole::STEP_UP_ACTION, null, $data);
                        ConsoleChange::run($action, function () use ($data): bool {
                            app(EndRole::class)->handle(StepUpCode::user(), self::text($data, 'assignment_id'), ReasonField::from($data), StaffAddress::current());

                            return true;
                        }, self::REFUSALS);
                    }),
                Action::make('disable')
                    ->label(__('Disable'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['status'] ?? null) === 'active')
                    ->modalDescription(__('For a leaver: every role ends, the case scopes go and the sessions end. Cases the person accepted stay with them until a supervisor hands each on.'))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, DisableStaff::STEP_UP_ACTION, null, $data);
                        $left = 0;
                        ConsoleChange::run($action, function () use ($data, $record, &$left): bool {
                            $left = app(DisableStaff::class)->handle(StepUpCode::user(), self::text($record, 'id'), ReasonField::from($data), StaffAddress::current());

                            return true;
                        }, self::REFUSALS);
                        if ($left > 0) {
                            Notification::make()->warning()
                                ->title(trans_choice(':count open case now has no officer who can act on it.|:count open cases now have no officer who can act on them.', $left, ['count' => $left]))
                                ->body(__('A supervisor hands each one on from Cases without an officer.'))
                                ->send();
                        }
                    }),
                Action::make('unlock')
                    ->label(__('Unlock'))
                    ->icon('heroicon-o-lock-open')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['locked'] ?? false) === true)
                    ->requiresConfirmation()
                    ->modalDescription(__('The person can sign in again, and the count of failed sign-ins goes back to zero.'))
                    ->action(fn (array $record, Action $action) => ConsoleChange::run($action, function () use ($record): bool {
                        app(UnlockStaffAccount::class)->handle(StepUpCode::user(), self::text($record, 'id'));

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @param  array<string, mixed>  $record */
    private function own(array $record): bool
    {
        return ($record['id'] ?? null) === StepUpCode::user()->id;
    }

    private function scope(string $kind, ?string $id, ?string $locale): string
    {
        if ($this->places === null) {
            $this->places = [];
            foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
                $this->places[$office['id']] = $office['code'];
                foreach ($office['units'] as $unit) {
                    $this->places[$unit['id']] = $office['code'].' / '.$unit['code'];
                }
            }
        }

        return match ($kind) {
            'region' => __('Region'),
            'independent_queue' => __('Independent queue'),
            'locale' => (string) $locale,
            default => $this->places[$id ?? ''] ?? (string) $id,
        };
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
