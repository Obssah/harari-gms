<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Intake\CallBacks;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Locale\Locales;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
 * Call-backs asked for by text (screen C14; ADR-0036 point 4; part c2;
 * issue #1020; Q293), over CallBacks. An intake clerk of a regional
 * office reads the open requests, oldest first, with the language to call
 * in and never the number; shows the number to call, each showing on the
 * audit trail; files at the desk page on the citizen's behalf; then
 * closes the request as filed or not filed, which wipes the number. A
 * request not closed in 14 days is wiped.
 */
final class CallBacksPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who opens the page; the database narrows it to clerks of a regional office (intake.call_back_clerk). */
    public const ROLES = ['intake_clerk'];

    public const REFUSALS = [CaseNotFound::class, TransitionRefused::class, TransitionNotAllowed::class];

    protected string $view = 'filament.pages.call-backs';

    protected static ?string $slug = 'call-backs';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-phone-arrow-up-right';

    protected static ?int $navigationSort = 7;

    /** The number last shown, for the clerk to call; it is not kept past the page. */
    #[Locked]
    public ?string $shownNumber = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Call-backs');
    }

    public function getTitle(): string
    {
        return __('Call-backs');
    }

    /** Whether the person takes the call-backs: an intake clerk of a regional office. */
    public function takes(): bool
    {
        return app(CallBacks::class)->takes($this->user());
    }

    /**
     * The open requests, oldest first, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(CallBacks::class)->list($this->user()) as $request) {
            $rows[$request['id']] = $request + [
                'language' => Locales::nativeName($request['locale']),
                'asked' => MyWorkPage::time($request['requested_at']),
                'shown' => $request['shown_at'] === null ? __('Not yet') : MyWorkPage::time($request['shown_at']),
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No call-back waits'))
            ->columns([
                TextColumn::make('language')->label(__('Call in')),
                TextColumn::make('asked')->label(__('Asked')),
                TextColumn::make('shown')->label(__('Number last shown')),
            ])
            ->recordActions([
                Action::make('show')
                    ->label(__('Show the number'))
                    ->icon('heroicon-o-phone')
                    ->requiresConfirmation()
                    ->modalDescription(__('The number is shown to you to call, and the showing is recorded on the audit trail.'))
                    ->action(fn (array $record): bool => $this->show(self::text($record, 'id'))),
                Action::make('filed')
                    ->label(__('Filed'))
                    ->icon('heroicon-o-check-circle')
                    ->requiresConfirmation()
                    ->modalDescription(__('You filed the grievance at the desk page. The number is wiped.'))
                    ->action(fn (array $record, Action $action) => $this->close($action, self::text($record, 'id'), CallBacks::FILED)),
                Action::make('not_filed')
                    ->label(__('Not filed'))
                    ->icon('heroicon-o-x-circle')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(__('Nothing was filed: no answer after several tries, a wrong number, or the citizen did not wish to file. The number is wiped.'))
                    ->action(fn (array $record, Action $action) => $this->close($action, self::text($record, 'id'), CallBacks::NOT_FILED)),
            ]);
    }

    /** Shows the number of a request on the page, or says why not. */
    private function show(string $id): bool
    {
        try {
            $this->shownNumber = app(CallBacks::class)->show($this->user(), $id, StaffAddress::current());
        } catch (CaseNotFound|TransitionRefused|TransitionNotAllowed $e) {
            $this->shownNumber = null;
            Notification::make()->danger()->title(__('Not shown'))->body($e->getMessage())->send();

            return false;
        }

        return true;
    }

    private function close(Action $action, string $id, string $outcome): void
    {
        $this->shownNumber = null;
        ConsoleChange::run($action, fn (): bool => app(CallBacks::class)->close($this->user(), $id, $outcome, StaffAddress::current()), self::REFUSALS);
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
            throw new LogicException('The call-backs page needs a signed-in staff user.');
        }

        return $user;
    }
}
