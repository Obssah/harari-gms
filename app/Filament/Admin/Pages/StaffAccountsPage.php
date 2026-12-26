<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\DisableStaff;
use App\Actions\Access\EndRole;
use App\Actions\Access\EndStaffSessions;
use App\Actions\Access\StaffAccounts;
use App\Actions\Access\UnlockStaffAccount;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Auth\DemoMode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D11 part b and D12 (staff-console-map.md §5; data model §3.7; Q92,
 * Q109; issue #422): every staff account with its roles in force, over
 * StaffAccounts. End role and Disable take a reason and a fresh
 * authenticator code; Unlock is for another administrator. No case data.
 * D01 part c (issue #432): the official each account is linked to, and
 * Link to an official and Unlink over OrgDirectory::linkOfficial, never on
 * one's own account. Issue #448: when each account last signed in, from
 * the audit log (StaffAccounts::lastSignIns), in Addis Ababa time.
 * Issue #836: Sign out everywhere ends another active person's sessions
 * after a fresh step-up, over EndStaffSessions (ASVS V7.4.5).
 */
final class StaffAccountsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RoleChangeRefused::class, RoleChangeNotFound::class, RoleChangeNotAllowed::class];

    public const LINK_REFUSALS = [DirectoryChangeRefused::class, DirectoryEntryNotFound::class];

    protected string $view = 'filament.admin.pages.staff-accounts';

    protected static ?string $slug = 'staff-accounts';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    /**
     * Read once per request from OrgDirectory::tree: office and unit labels
     * by id, the official linked to each staff account, and the active
     * officials not linked to anyone.
     *
     * @var ?array{places: array<string, string>, linked: array<string, array{id: string, label: string}>, free: array<string, string>}
     */
    private ?array $directory = null;

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Users & roles');
    }

    public function getTitle(): string
    {
        return __('Staff accounts');
    }

    /**
     * Keyed by account id, by name.
     *
     * @return array<string, array{id: string, name: string, email: string, status: string, mfa: bool, locked: bool, roles: list<array{assignment_id: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, valid_from: string}>, role_labels: array<string, string>, official_id: ?string, official: ?string, last_sign_in: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        $signIns = app(StaffAccounts::class)->lastSignIns(StepUpCode::user());
        $accounts = app(StaffAccounts::class)->list(StepUpCode::user());
        // The demo accounts of the staging site (ADR-0048), badged so nobody takes them for people (issue #1233).
        $demo = array_flip(DemoMode::demoAccounts(array_column($accounts, 'id')));
        foreach ($accounts as $account) {
            $labels = [];
            foreach ($account['roles'] as $role) {
                $labels[$role['assignment_id']] = $role['role'].' · '.$this->scope($role['scope_kind'], $role['scope_id'], $role['scope_locale']);
            }
            $official = $this->directory()['linked'][$account['id']] ?? null;
            $rows[$account['id']] = $account + ['role_labels' => $labels, 'official_id' => $official['id'] ?? null, 'official' => $official['label'] ?? null, 'last_sign_in' => $signIns[$account['id']] ?? null, 'demo' => isset($demo[$account['id']]) ? 'DEMO' : null];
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
                TextColumn::make('demo')->label(__('Demo'))->badge()->color('warning')->placeholder(''),
                TextColumn::make('email')->label(__('Email')),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'active' ? __('Active') : __('Disabled'))
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('mfa')->label(__('Authenticator'))
                    ->state(fn (array $record): string => ($record['mfa'] ?? false) ? __('Set up') : __('Not set up')),
                TextColumn::make('locked')->label(__('Sign-in'))->badge()
                    ->state(fn (array $record): string => ($record['locked'] ?? false) ? __('Locked') : __('Open'))
                    ->color(fn (string $state): string => $state === __('Locked') ? 'danger' : 'gray'),
                TextColumn::make('last_sign_in')->label(__('Last sign-in'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone())->placeholder(__('Never')),
                TextColumn::make('role_labels')->label(__('Roles in force'))->listWithLineBreaks()->placeholder('—'),
                TextColumn::make('official')->label(__('Official'))->wrap()->placeholder('—'),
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
                Action::make('endSessions')
                    ->label(__('Sign out everywhere'))
                    ->icon('heroicon-o-arrow-right-start-on-rectangle')
                    ->color('warning')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['status'] ?? null) === 'active')
                    ->modalDescription(__('Every open session of this person ends now, on every device. Their roles and cases stay; they sign in again with their password and code.'))
                    ->schema([StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, EndStaffSessions::STEP_UP_ACTION, null, $data);
                        ConsoleChange::run($action, function () use ($record): bool {
                            app(EndStaffSessions::class)->handle(StepUpCode::user(), self::text($record, 'id'), session()->driver()->getHandler(), StaffAddress::current());

                            return true;
                        }, self::REFUSALS);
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
                Action::make('linkOfficial')
                    ->label(__('Link to an official'))
                    ->icon('heroicon-o-link')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['status'] ?? null) === 'active' && ($record['official_id'] ?? null) === null)
                    ->modalDescription(__('Open cases that name this official, or an official in a position they manage, are then kept from this person at once.'))
                    ->schema([
                        Select::make('official_id')->label(__('Official'))->required()->searchable()
                            ->options(fn (): array => $this->directory()['free'])
                            ->helperText(__('Active officials not yet linked to a staff account.')),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        app(OrgDirectory::class)->linkOfficial(StepUpCode::user(), self::text($data, 'official_id'), self::text($record, 'id'), StaffAddress::current());

                        return true;
                    }, self::LINK_REFUSALS)),
                Action::make('unlinkOfficial')
                    ->label(__('Unlink the official'))
                    ->icon('heroicon-o-link-slash')
                    ->color('warning')
                    ->visible(fn (array $record): bool => ! $this->own($record) && ($record['official_id'] ?? null) !== null)
                    ->requiresConfirmation()
                    ->modalDescription(__('The official stays in the directory with no staff account, and who may see open cases is worked out again at once.'))
                    ->action(fn (array $record, Action $action) => ConsoleChange::run($action, function () use ($record): bool {
                        app(OrgDirectory::class)->linkOfficial(StepUpCode::user(), self::text($record, 'official_id'), null, StaffAddress::current());

                        return true;
                    }, self::LINK_REFUSALS)),
            ]);
    }

    /**
     * The prototype's D11 summary (issue #1233): the people invited and not
     * yet in, the account requests waiting for a second administrator, and
     * how many roles in force cover each kind of scope.
     *
     * @return array{invited: list<array{name: string, email: string, state: string, color: string, until: ?string}>, pending: int, scopes: array<string, int>}
     */
    public function summary(): array
    {
        $invited = [];
        $pending = 0;
        foreach (app(AccountRequestsPage::class)->rows() as $request) {
            if ($request['decision'] === null) {
                $pending++;
            } elseif ($request['decision'] === 'approved' && $request['invitation'] !== 'used') {
                [$state, $color] = JoinersLeaversPage::invitation($request['invitation']);
                $invited[] = ['name' => $request['name'], 'email' => $request['email'], 'state' => $state, 'color' => $color, 'until' => $request['invitation_expires_at']];
            }
        }

        $scopes = ['region' => 0, 'office' => 0, 'unit' => 0, 'independent_queue' => 0, 'locale' => 0];
        foreach ($this->rows() as $account) {
            if ($account['status'] !== 'active') {
                continue;
            }
            foreach ($account['roles'] as $role) {
                $scopes[$role['scope_kind']] = ($scopes[$role['scope_kind']] ?? 0) + 1;
            }
        }

        return ['invited' => $invited, 'pending' => $pending, 'scopes' => $scopes];
    }

    /** @return list<Action> the prototype's D11 buttons, opening the pages where accounts and roles are asked for */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('askForAccount')
                ->label(__('Ask for an account'))
                ->icon('heroicon-o-user-plus')
                ->url(AccountRequestsPage::getUrl()),
            Action::make('requestRole')
                ->label(__('Request a role'))
                ->icon('heroicon-o-key')
                ->color('gray')
                ->url(RoleRequestsPage::getUrl()),
        ];
    }

    /**
     * Filament reads the rows again after an action, in the same request:
     * the directory is read again too, so a new link shows at once.
     */
    public function flushCachedTableRecords(): void
    {
        $this->directory = null;
        $this->cachedTableRecords = null;
    }

    /** @param  array<string, mixed>  $record */
    private function own(array $record): bool
    {
        return ($record['id'] ?? null) === StepUpCode::user()->id;
    }

    /** A role's scope in words; D12 shows ended roles with it (issue #1233). */
    public function scope(string $kind, ?string $id, ?string $locale): string
    {
        return match ($kind) {
            'region' => __('Region'),
            'independent_queue' => __('Independent queue'),
            'locale' => (string) $locale,
            default => $this->directory()['places'][$id ?? ''] ?? (string) $id,
        };
    }

    /** @return array{places: array<string, string>, linked: array<string, array{id: string, label: string}>, free: array<string, string>} */
    private function directory(): array
    {
        if ($this->directory !== null) {
            return $this->directory;
        }
        $places = [];
        $linked = [];
        $free = [];
        foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
            $places[$office['id']] = $office['code'];
            foreach ($office['units'] as $unit) {
                $places[$unit['id']] = $office['code'].' / '.$unit['code'];
                foreach ($unit['positions'] as $position) {
                    foreach ($position['officials'] as $official) {
                        $label = $official['display_name'].' · '.$office['code'].' / '.$unit['code'].' / '.$position['code'];
                        if ($official['staff_user_id'] !== null) {
                            $linked[$official['staff_user_id']] = ['id' => $official['id'], 'label' => $label];
                        } elseif ($official['active'] && $position['active'] && $unit['active'] && $office['active']) {
                            $free[$official['id']] = $label;
                        }
                    }
                }
            }
        }

        return $this->directory = ['places' => $places, 'linked' => $linked, 'free' => $free];
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
