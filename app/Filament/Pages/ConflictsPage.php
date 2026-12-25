<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflictAboutOfficial;
use App\Actions\Cases\ListConflictDeclarations;
use App\Actions\Directory\OrgDirectory;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;
use UnitEnum;

/**
 * Conflicts of interest (screen C11; issue #540), over
 * DeclareConflictAboutOfficial, ListConflictDeclarations and
 * ClearConflict (#218, #228; Q77, Q82). A member of staff declares a
 * conflict about an official in the directory, before or after any case
 * names them; a declaration on one case is made on its page. The list
 * shows the person's own declarations and, for a supervisor, those they
 * may read; a supervisor clears someone else's, with a step-up.
 */
final class ConflictsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who clears a declaration (cases.clear_conflict). */
    public const CLEARERS = ['supervisor'];

    public const REFUSALS = [CaseNotFound::class, TransitionRefused::class, TransitionNotAllowed::class];

    protected string $view = 'filament.pages.conflicts';

    protected static ?string $slug = 'conflicts';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-hand-raised';

    protected static ?int $navigationSort = 5;

    /** @var ?array<string, array<string, mixed>> read once per request */
    private ?array $rows = null;

    /** Everyone who handles cases, as on the queues (C11: every staff user of the case pages). */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, QueuesPage::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Conflicts of interest');
    }

    public function getTitle(): string
    {
        return __('Conflicts of interest');
    }

    /**
     * The declarations the person may read, newest first, keyed by id,
     * ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $me = $this->user()->id;
        $rows = [];
        foreach (app(ListConflictDeclarations::class)->handle($this->user()) as $declaration) {
            $rows[$declaration['id']] = $declaration + [
                'about' => $declaration['official_id'] === null ? __('A case') : ($declaration['official_name'] ?? __('An official')),
                'declared' => __(':name, :at', [
                    'name' => $declaration['staff_id'] === $me ? __('You') : $declaration['staff_name'],
                    'at' => MyWorkPage::time($declaration['declared_at']),
                ]),
                'status' => $declaration['cleared_at'] === null
                    ? __('Open')
                    : __('Cleared :at: :reason', ['at' => MyWorkPage::time($declaration['cleared_at']), 'reason' => $declaration['clear_reason'] ?? '']),
                'mine' => $declaration['staff_id'] === $me,
            ];
        }

        return $this->rows = $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('declare_official')
                ->label(__('Declare a conflict about an official'))
                ->icon('heroicon-o-hand-raised')
                ->modalDescription(__('You lose sight at once of every case that names the official, and of any case that names them later, until a supervisor clears your declaration. A supervisor reads your reason.'))
                ->schema([
                    Select::make('office')->label(__('Office'))->options(fn (): array => $this->offices())->required()->live(),
                    Select::make('official')->label(__('Official'))->required()
                        ->options(fn (Get $get): array => $this->officialsOf((string) $get('office'))),
                    Textarea::make('reason')->label(__('Why you have a conflict of interest'))->required()->maxLength(1000)->rows(3),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(DeclareConflictAboutOfficial::class)->handle(
                    $this->user(), self::text($data, 'official'), self::text($data, 'reason'), StaffAddress::current(),
                ) !== '')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No conflict declarations'))
            ->columns([
                TextColumn::make('about')->label(__('About')),
                TextColumn::make('reason')->label(__('Reason'))->wrap(),
                TextColumn::make('declared')->label(__('Declared by')),
                TextColumn::make('status')->label(__('Status'))->wrap(),
            ])
            ->recordActions([
                Action::make('clear')
                    ->label(__('Clear'))
                    ->icon('heroicon-o-shield-check')
                    ->visible(fn (array $record): bool => ($record['cleared_at'] ?? null) === null && ($record['mine'] ?? true) === false && $this->clears())
                    ->modalDescription(__('The person who declared sees the cases concerned again. The declaration, and why it was cleared, are kept.'))
                    ->schema([
                        Textarea::make('reason')->label(__('Why it is cleared'))->required()->maxLength(1000)->rows(3),
                        StepUpCode::field(),
                    ])
                    ->action(function (array $data, array $record, Action $action): void {
                        $case = $record['case_id'] ?? null;
                        StepUpCode::grant($action, ClearConflict::STEP_UP_ACTION, is_string($case) ? $case : null, $data);
                        $this->change($action, function () use ($data, $record): bool {
                            app(ClearConflict::class)->handle($this->user(), self::text($record, 'id'), self::text($data, 'reason'), StaffAddress::current());

                            return true;
                        });
                    }),
            ]);
    }

    /** Runs a change and reads the declarations again. */
    private function change(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, $change, self::REFUSALS);
        $this->rows = null;
    }

    /** Whether the person is a supervisor in force. */
    private function clears(): bool
    {
        return app(CaseRoleAccess::class)->actsAs($this->user(), self::CLEARERS);
    }

    /**
     * The active offices, id => name.
     *
     * @return array<string, string>
     */
    private function offices(): array
    {
        $active = array_filter(app(OrgDirectory::class)->tree($this->user()), fn (array $office): bool => $office['active']);

        return array_column($active, 'name', 'id');
    }

    /**
     * The active officials of an active office, id => "name, title".
     *
     * @return array<string, string>
     */
    private function officialsOf(string $officeId): array
    {
        $officials = [];
        foreach (app(OrgDirectory::class)->tree($this->user()) as $office) {
            if ($office['id'] !== $officeId || ! $office['active']) {
                continue;
            }
            foreach ($office['units'] as $unit) {
                foreach ($unit['positions'] as $position) {
                    foreach ($position['officials'] as $official) {
                        if ($unit['active'] && $position['active'] && $official['active']) {
                            $officials[$official['id']] = __(':name, :title', ['name' => $official['display_name'], 'title' => $position['title']]);
                        }
                    }
                }
            }
        }

        return $officials;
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
            throw new LogicException('The conflicts page needs a signed-in staff user.');
        }

        return $user;
    }
}
