<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\StaffAccountRequests;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * New staff accounts, D11/D12 (ASVS V6.4.1; ADR-0033; Q224; issue #793),
 * over StaffAccountRequests. One administrator asks for an account with a
 * name, a work e-mail address, a reason and a fresh authenticator code; a
 * second administrator, never the one who asked, approves or rejects it
 * with a fresh code. Approving makes the account with no password and a
 * one-use invitation; nobody on this page ever sees the link. Issue #799
 * (Q227): what became of each invitation, and Resend once it has expired
 * or was not delivered, with a fresh code (access.invitation_resend).
 */
final class AccountRequestsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RoleChangeRefused::class, RoleChangeNotFound::class, RoleChangeNotAllowed::class];

    protected string $view = 'filament.admin.pages.account-requests';

    protected static ?string $slug = 'account-requests';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 5;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    public static function getNavigationLabel(): string
    {
        return __('Account requests');
    }

    public function getTitle(): string
    {
        return __('Account requests');
    }

    /**
     * Keyed by request id, the pending ones first, each approved one with
     * its newest invitation's state (Q227).
     *
     * @return array<string, array{id: string, name: string, email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string, invitation: ?string, invitation_expires_at: ?string}>
     */
    public function rows(): array
    {
        $requests = app(StaffAccountRequests::class);
        $states = $requests->invitationStates(StepUpCode::user());
        $rows = [];
        foreach ($requests->list(StepUpCode::user()) as $request) {
            $rows[$request['id']] = $request + [
                'invitation' => $states[$request['id']]['state'] ?? null,
                'invitation_expires_at' => $states[$request['id']]['expires_at'] ?? null,
            ];
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestAccount')
                ->label(__('Ask for an account'))
                ->icon('heroicon-o-user-plus')
                ->modalDescription(__('A second administrator approves it. The person then gets a link by e-mail to choose their own password, valid once for 24 hours. Roles are asked for on Role requests once the account is made.'))
                ->schema([
                    TextInput::make('name')->label(__('Full name'))->required()->maxLength(200),
                    TextInput::make('email')->label(__('Work e-mail address'))->required()->email()->maxLength(254),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, StaffAccountRequests::REQUEST_STEP_UP, null, $data);
                    ConsoleChange::run($action, fn (): bool => app(StaffAccountRequests::class)->request(
                        StepUpCode::user(), self::text($data, 'name'), self::text($data, 'email'),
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
            ->emptyStateHeading(__('No account has been asked for yet.'))
            ->columns([
                TextColumn::make('decision')->label(__('Decision'))->badge()
                    ->state(fn (array $record): string => $record['decision'] ?? 'pending')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => __('Approved'), 'rejected' => __('Rejected'), default => __('Pending'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success', 'rejected' => 'danger', default => 'warning',
                    }),
                TextColumn::make('name')->label(__('Name')),
                TextColumn::make('email')->label(__('Email')),
                TextColumn::make('reason')->label(__('Reason'))->wrap(),
                TextColumn::make('requested_by_name')->label(__('Requested by')),
                TextColumn::make('requested_at')->label(__('Requested at')),
                TextColumn::make('decided_by_name')->label(__('Decided by'))->placeholder('—'),
                TextColumn::make('decision_reason')->label(__('Decision reason'))->wrap()->placeholder('—'),
                TextColumn::make('invitation')->label(__('Invitation'))->badge()->placeholder('—')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'waiting' => __('Waiting to be sent'), 'sent' => __('Sent'), 'used' => __('Used'),
                        'expired' => __('Expired'), default => __('Not delivered'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'used' => 'success', 'sent', 'waiting' => 'gray', default => 'danger',
                    }),
                TextColumn::make('invitation_expires_at')->label(__('Link valid until'))->placeholder('—'),
            ])
            ->recordActions([
                Action::make('resend')
                    ->label(__('Resend the invitation'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (array $record): bool => in_array($record['invitation'] ?? null, ['expired', 'given_up'], true))
                    ->modalDescription(__('A new link, valid once for 24 hours, is e-mailed to the approved address. The address cannot be changed here: for another address, ask for a new account.'))
                    ->schema([StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, StaffAccountRequests::RESEND_STEP_UP, null, $data);
                        ConsoleChange::run($action, fn (): bool => app(StaffAccountRequests::class)->resend(
                            StepUpCode::user(), self::text($record, 'id'), StaffAddress::current(),
                        ) !== '', self::REFUSALS);
                    }),
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (array $record): bool => $this->decidable($record))
                    ->modalDescription(__('The account is made with no password and no role. The person gets a link by e-mail to choose their own password.'))
                    ->schema([StepUpCode::field()])
                    ->action(fn (array $data, array $record, Action $action) => $this->decide($action, self::text($record, 'id'), true, null, $data)),
                Action::make('reject')
                    ->label(__('Reject'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $this->decidable($record))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(fn (array $data, array $record, Action $action) => $this->decide($action, self::text($record, 'id'), false, ReasonField::from($data), $data)),
            ]);
    }

    /**
     * Pending, and not asked by the signed-in administrator.
     *
     * @param  array<string, mixed>  $record
     */
    public function decidable(array $record): bool
    {
        $me = StepUpCode::user()->id;

        return ($record['decision'] ?? null) === null && ($record['requested_by'] ?? $me) !== $me;
    }

    /** @param  array<string, mixed>  $data */
    private function decide(Action $action, string $requestId, bool $approve, ?string $reason, array $data): void
    {
        StepUpCode::grant($action, StaffAccountRequests::APPROVE_STEP_UP, null, $data);
        ConsoleChange::run($action, function () use ($requestId, $approve, $reason): bool {
            app(StaffAccountRequests::class)->decide(StepUpCode::user(), $requestId, $approve, $reason, StaffAddress::current());

            return true;
        }, self::REFUSALS);
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
