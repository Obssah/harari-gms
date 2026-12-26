<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\StaffFactorResets;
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
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Sign-in resets, D12 (ASVS V6.4.4; ADR-0034; Q229; issue #803), over
 * StaffFactorResets. One administrator asks to reset a staff member who
 * lost their authenticator app and recovery codes, with a reason and a
 * fresh code; a second administrator, never the one who asked and never
 * the person, approves or rejects it with a fresh code. Approving clears
 * the password, the authenticator and the recovery codes, ends the
 * sessions and e-mails the person a one-use link, as for a new account.
 * Issue #807: what became of each reset's link, and Resend once it has
 * expired or was not delivered, with a fresh code
 * (access.reset_invitation_resend).
 */
final class FactorResetsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RoleChangeRefused::class, RoleChangeNotFound::class, RoleChangeNotAllowed::class];

    protected string $view = 'filament.admin.pages.factor-resets';

    protected static ?string $slug = 'sign-in-resets';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    public static function getNavigationLabel(): string
    {
        return __('Sign-in resets');
    }

    public function getTitle(): string
    {
        return __('Sign-in resets');
    }

    /**
     * Keyed by reset id, the pending ones first, each approved one with its
     * newest link's state (issue #807).
     *
     * @return array<string, array{id: string, staff_user_id: string, staff_name: string, staff_email: string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string, decision_reason: ?string, invitation: ?string, invitation_expires_at: ?string}>
     */
    public function rows(): array
    {
        $resets = app(StaffFactorResets::class);
        $states = $resets->invitationStates(StepUpCode::user());
        $rows = [];
        foreach ($resets->list(StepUpCode::user()) as $reset) {
            $rows[$reset['id']] = $reset + [
                'invitation' => $states[$reset['id']]['state'] ?? null,
                'invitation_expires_at' => $states[$reset['id']]['expires_at'] ?? null,
            ];
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestReset')
                ->label(__('Ask for a reset'))
                ->icon('heroicon-o-key')
                ->modalDescription(__('For someone who lost their authenticator app and their recovery codes. Check with them by telephone or in person first. A second administrator approves it; then their password, authenticator and recovery codes are cleared, they are signed out, and they get a link by e-mail, valid once for 24 hours, to choose a new password. Their roles stay.'))
                ->schema([
                    Select::make('staff_user_id')->label(__('Staff member'))->searchable()->required()
                        ->options(fn (): array => app(StaffFactorResets::class)->resettable(StepUpCode::user())),
                    ReasonField::make(),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): void {
                    StepUpCode::grant($action, StaffFactorResets::REQUEST_STEP_UP, null, $data);
                    ConsoleChange::run($action, fn (): bool => app(StaffFactorResets::class)->request(
                        StepUpCode::user(), self::text($data, 'staff_user_id'), ReasonField::from($data), StaffAddress::current(),
                    ) !== '', self::REFUSALS);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No reset has been asked for yet.'))
            ->columns([
                TextColumn::make('decision')->label(__('Decision'))->badge()
                    ->state(fn (array $record): string => $record['decision'] ?? 'pending')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => __('Approved'), 'rejected' => __('Rejected'), default => __('Pending'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success', 'rejected' => 'danger', default => 'warning',
                    }),
                TextColumn::make('staff_name')->label(__('Staff member')),
                TextColumn::make('staff_email')->label(__('Email')),
                TextColumn::make('reason')->label(__('Reason'))->wrap(),
                TextColumn::make('requested_by_name')->label(__('Requested by')),
                TextColumn::make('requested_at')->label(__('Requested at')),
                TextColumn::make('decided_by_name')->label(__('Decided by'))->placeholder('—'),
                TextColumn::make('decision_reason')->label(__('Decision reason'))->wrap()->placeholder('—'),
                TextColumn::make('invitation')->label(__('Link'))->badge()->placeholder('—')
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
                    ->label(__('Resend the link'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (array $record): bool => in_array($record['invitation'] ?? null, ['expired', 'given_up'], true))
                    ->modalDescription(__('A new link, valid once for 24 hours, is e-mailed to the work address of the account. Check with the person first that they can still read that mailbox.'))
                    ->schema([StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, StaffFactorResets::RESEND_STEP_UP, null, $data);
                        ConsoleChange::run($action, fn (): bool => app(StaffFactorResets::class)->resend(
                            StepUpCode::user(), self::text($record, 'id'), StaffAddress::current(),
                        ) !== '', self::REFUSALS);
                    }),
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (array $record): bool => $this->decidable($record))
                    ->modalDescription(__('Their password, authenticator and recovery codes are cleared and they are signed out. They get a link by e-mail to choose a new password, then set up a new authenticator.'))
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
     * Pending, not asked by the signed-in administrator, and not about them.
     *
     * @param  array<string, mixed>  $record
     */
    public function decidable(array $record): bool
    {
        $me = StepUpCode::user()->id;

        return ($record['decision'] ?? null) === null
            && ($record['requested_by'] ?? $me) !== $me
            && ($record['staff_user_id'] ?? $me) !== $me;
    }

    /** @param  array<string, mixed>  $data */
    private function decide(Action $action, string $resetId, bool $approve, ?string $reason, array $data): void
    {
        StepUpCode::grant($action, StaffFactorResets::APPROVE_STEP_UP, null, $data);
        ConsoleChange::run($action, function () use ($resetId, $approve, $reason): bool {
            app(StaffFactorResets::class)->decide(StepUpCode::user(), $resetId, $approve, $reason, StaffAddress::current());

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
