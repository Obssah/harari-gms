<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Identity\ListUnsealRequests;
use App\Actions\Identity\Unseal;
use App\Domain\Identity\UnsealedIdentity;
use App\Domain\Identity\UnsealNotAllowed;
use App\Domain\Identity\UnsealNotFound;
use App\Domain\Identity\UnsealRefused;
use App\Domain\Identity\UnsealRole;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use LogicException;
use UnitEnum;

/**
 * Unseal requests (screen C12, part a; issue #544; domain-model.md §4.2;
 * threat-model.md §6.4), over ListUnsealRequests and Unseal (#74). The
 * requests on the cases the person sees; a supervisor and the DPO, neither
 * the requester, each approve or reject with a step-up; the requester then
 * sees the identity once, within 24 hours of the second approval.
 *
 * The identity lives only in a private property for the one response that
 * shows it: Livewire never sends a private property back, so it is in no
 * snapshot, session, notification or log. Every staff response is
 * no-store (StaffPanelProvider, NoStore).
 *
 * The DPO's monthly report (staff-console-map.md §8 item 11, part b;
 * issue #590; Q180): the DPO picks a month, and the page lists every
 * request asked that month, in Addis Ababa time, with a count of what
 * became of them. It reads nothing more than the list.
 */
final class UnsealPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who opens the page: everyone who handles cases, and the DPO. */
    public const ROLES = [...QueuesPage::ROLES, 'dpo'];

    public const REFUSALS = [UnsealNotFound::class, UnsealNotAllowed::class, UnsealRefused::class];

    protected string $view = 'filament.pages.unseal';

    protected static ?string $slug = 'unseal';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lock-open';

    protected static ?int $navigationSort = 7;

    /** How many months back the DPO's monthly report reaches, this month included. */
    public const REPORT_MONTHS = 24;

    /** The month of the DPO's report, YYYY-MM in Addis Ababa, or null for every request. */
    #[Locked]
    public ?string $month = null;

    /** What one read revealed, for this response only. */
    private ?UnsealedIdentity $revealed = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Unseal requests');
    }

    public function getTitle(): string
    {
        return __('Unseal requests');
    }

    /**
     * The reasons an unseal may give (Q170), code => label.
     *
     * @return array<string, string>
     */
    public static function reasons(): array
    {
        return [
            'court_order' => __('A court or another lawful order requires it'),
            'threat_to_life' => __('Someone\'s life or safety is at risk'),
            'investigation_needs_identity' => __('The investigation cannot go on without knowing who filed'),
            'other' => __('Another reason, written in full'),
        ];
    }

    /** The identity this response shows, if the person just asked to see it. */
    public function revealed(): ?UnsealedIdentity
    {
        return $this->revealed;
    }

    /**
     * The requests on the cases the person sees, newest first, keyed by id,
     * ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $me = $this->user()->id;
        $month = $this->reportMonth();
        $rows = [];
        foreach (app(ListUnsealRequests::class)->handle($this->user()) as $request) {
            if ($month !== null && self::monthOf($request['created_at']) !== $month) {
                continue;
            }
            $rows[$request['id']] = $request + [
                'asked' => __(':name, :at', [
                    'name' => $request['requested_by'] === $me ? __('You') : $request['requester_name'],
                    'at' => MyWorkPage::time($request['created_at']),
                ]),
                'reason_label' => self::reasons()[$request['reason_code']] ?? $request['reason_code'],
                'status_text' => self::status($request),
                'decisions_text' => implode('; ', array_map(fn (array $d): string => __(':role: :decision by :name, :at', [
                    'role' => $d['role'] === 'dpo' ? __('DPO') : __('Supervisor'),
                    'decision' => $d['decision'] === 'approved' ? __('approved') : __('rejected'),
                    'name' => $d['approver_id'] === $me ? __('you') : $d['approver_name'],
                    'at' => MyWorkPage::time($d['decided_at']),
                ]), $request['decisions'])),
                'mine' => $request['requested_by'] === $me,
                'decided_by_me' => in_array($me, array_column($request['decisions'], 'approver_id'), true),
                'roles_decided' => array_column($request['decisions'], 'role'),
            ];
        }

        return $rows;
    }

    /**
     * The months the DPO may report on, newest first: YYYY-MM => its name.
     *
     * @return array<string, string>
     */
    public static function months(?CarbonImmutable $now = null): array
    {
        $first = ($now ?? CarbonImmutable::now())->setTimezone(EthiopianCalendar::timezone())->startOfMonth();
        $months = [];
        for ($back = 0; $back < self::REPORT_MONTHS; $back++) {
            $month = $first->subMonthsNoOverflow($back);
            $months[$month->format('Y-m')] = $month->format('F Y');
        }

        return $months;
    }

    /** The month of the report shown, if the person is the DPO and chose one of months(). */
    public function reportMonth(): ?string
    {
        return $this->month !== null && array_key_exists($this->month, self::months()) && $this->isDpo() ? $this->month : null;
    }

    /**
     * What became of the requests asked in the report's month, by outcome, in
     * a fixed order; empty when no month is chosen.
     *
     * @return array<string, int>
     */
    public function monthCounts(): array
    {
        if ($this->reportMonth() === null) {
            return [];
        }
        $counts = [__('Asked') => 0, __('Shown to the person who asked') => 0, __('Approved, not yet shown') => 0,
            __('Expired unused') => 0, __('Rejected') => 0, __('Still waiting') => 0];
        foreach ($this->rows() as $row) {
            $counts[__('Asked')]++;
            $outcome = match (true) {
                $row['status'] === 'used' => __('Shown to the person who asked'),
                $row['status'] === 'approved' && $row['open'] === true => __('Approved, not yet shown'),
                $row['status'] === 'approved', $row['status'] === 'expired' => __('Expired unused'),
                $row['status'] === 'rejected' => __('Rejected'),
                default => __('Still waiting'),
            };
            $counts[$outcome]++;
        }

        return $counts;
    }

    /** @param  array{status: string, open: bool, open_until: ?string, used_at: ?string, decisions: list<array{role: string}>}  $request */
    public static function status(array $request): string
    {
        $decided = array_column($request['decisions'], 'role');

        return match (true) {
            $request['status'] === 'pending' && $decided === [] => __('Waiting for a supervisor and the DPO'),
            $request['status'] === 'pending' && in_array('supervisor', $decided, true) => __('Waiting for the DPO'),
            $request['status'] === 'pending' => __('Waiting for a supervisor'),
            $request['status'] === 'approved' && $request['open'] => __('Approved: the person who asked may see the identity once, until :at', ['at' => MyWorkPage::time((string) $request['open_until'])]),
            $request['status'] === 'approved', $request['status'] === 'expired' => __('Expired unused'),
            $request['status'] === 'used' => __('Shown to the person who asked, :at', ['at' => MyWorkPage::time((string) $request['used_at'])]),
            default => __('Rejected'),
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No unseal requests on the cases you see'))
            ->columns([
                TextColumn::make('reference')->label(__('Case')),
                TextColumn::make('asked')->label(__('Asked by')),
                TextColumn::make('reason_label')->label(__('Reason'))->wrap()
                    ->description(fn (array $record): string => is_string($record['reason'] ?? null) ? $record['reason'] : ''),
                TextColumn::make('legal_basis')->label(__('Legal basis'))->wrap(),
                TextColumn::make('status_text')->label(__('Status'))->wrap(),
                TextColumn::make('decisions_text')->label(__('Decisions'))->wrap(),
            ])
            ->recordActions([
                $this->decide(UnsealRole::Supervisor, __('Decide as supervisor')),
                $this->decide(UnsealRole::Dpo, __('Decide as DPO')),
                Action::make('reveal')
                    ->label(__('Show the identity'))
                    ->icon('heroicon-o-eye')
                    ->color('danger')
                    ->visible(fn (array $record): bool => ($record['mine'] ?? false) === true && ($record['open'] ?? false) === true)
                    ->requiresConfirmation()
                    ->modalDescription(__('The identity shows on this page once, to you alone, and is kept nowhere. You cannot see it again. The view is recorded in the audit log.'))
                    ->action(function (array $record, Action $action): void {
                        try {
                            $this->revealed = app(Unseal::class)->read($this->user(), self::text($record, 'id'), StaffAddress::current());
                        } catch (UnsealNotFound|UnsealNotAllowed|UnsealRefused $e) {
                            Notification::make()->danger()->title(__('Not shown'))->body($e->getMessage())->send();
                            $action->halt();
                        }
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('month_report')
                ->label(__('Monthly report'))
                ->icon('heroicon-o-calendar')
                ->visible(fn (): bool => $this->isDpo())
                ->modalDescription(__('Lists every unseal request asked in the month you choose, on the cases you see, with what became of it.'))
                ->schema([
                    Select::make('month')->label(__('Month'))->required()->options(self::months()),
                ])
                ->action(function (array $data): void {
                    $this->month = self::text($data, 'month');
                }),
            Action::make('all_requests')
                ->label(__('Every request'))
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->visible(fn (): bool => $this->reportMonth() !== null)
                ->action(function (): void {
                    $this->month = null;
                }),
        ];
    }

    /** YYYY-MM of a stored time, in Addis Ababa. */
    private static function monthOf(string $at): string
    {
        return CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m');
    }

    private function isDpo(): bool
    {
        return app(CaseRoleAccess::class)->actsAs($this->user(), ['dpo']);
    }

    /** Approve or reject as $role, with a step-up for the case. */
    private function decide(UnsealRole $role, string $label): Action
    {
        return Action::make('decide_'.$role->value)
            ->label($label)
            ->icon('heroicon-o-scale')
            ->visible(fn (array $record): bool => ($record['status'] ?? null) === 'pending'
                && ($record['mine'] ?? true) === false
                && ($record['decided_by_me'] ?? true) === false
                && ! in_array($role->value, is_array($record['roles_decided'] ?? null) ? $record['roles_decided'] : [], true)
                && app(CaseRoleAccess::class)->actsAs($this->user(), [$role->value]))
            ->modalDescription(__('A supervisor and the DPO, neither the person who asked, both approve before the identity can be shown, once, to the person who asked. Read the reason and the legal basis first. One rejection ends the request.'))
            ->schema([
                Radio::make('decision')->label(__('Decision'))->required()
                    ->options(['approve' => __('Approve'), 'reject' => __('Reject')]),
                StepUpCode::field(),
            ])
            ->action(function (array $data, array $record, Action $action) use ($role): void {
                StepUpCode::grant($action, UnsealRole::STEP_UP_ACTION, self::text($record, 'case_id'), $data);
                ConsoleChange::run($action, function () use ($data, $record, $role): bool {
                    app(Unseal::class)->decide($this->user(), self::text($record, 'id'), $role, ($data['decision'] ?? null) === 'approve', StaffAddress::current());

                    return true;
                }, self::REFUSALS);
            });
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
            throw new LogicException('The unseal page needs a signed-in staff user.');
        }

        return $user;
    }
}
