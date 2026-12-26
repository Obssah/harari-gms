<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Directory\OrgDirectory;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D01, the officials filers may name (screen A09; ADR-0035; Q264): every
 * official in the directory, where they sit, and whether the citizen site
 * offers them by name for their office. None is listed at first. Listing
 * one publishes their name and position title, so it takes a fresh
 * authenticator code; taking one off the list takes none. Only an active
 * official is listed. Nothing about staff accounts is shown here.
 */
final class OfficialsForFilersPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [DirectoryChangeRefused::class, DirectoryEntryNotFound::class];

    protected string $view = 'filament.admin.pages.officials-for-filers';

    protected static ?string $slug = 'officials-for-filers';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 8;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    public static function getNavigationLabel(): string
    {
        return __('Officials filers may name');
    }

    public function getTitle(): string
    {
        return __('Officials filers may name');
    }

    /**
     * Keyed by official id, listed first, then by office and name.
     *
     * @return array<string, array{id: string, display_name: string, place: string, active: bool, shown: bool}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(OrgDirectory::class)->tree(StepUpCode::user()) as $office) {
            foreach ($office['units'] as $unit) {
                foreach ($unit['positions'] as $position) {
                    foreach ($position['officials'] as $official) {
                        $rows[$official['id']] = [
                            'id' => $official['id'],
                            'display_name' => $official['display_name'],
                            'place' => $office['code'].' / '.$unit['code'].' / '.$position['code'].' · '.$position['title'],
                            'active' => $official['active'],
                            'shown' => $official['shown_to_citizens'],
                        ];
                    }
                }
            }
        }
        uasort($rows, fn (array $a, array $b): int => [! $a['shown'], $a['place'], $a['display_name']] <=> [! $b['shown'], $b['place'], $b['display_name']]);

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('display_name')->label(__('Official')),
                TextColumn::make('place')->label(__('Office, unit and position')),
                IconColumn::make('active')->label(__('Active'))->boolean(),
                IconColumn::make('shown')->label(__('Offered to filers'))->boolean(),
            ])
            ->recordActions([
                Action::make('show')
                    ->label(__('Offer to filers'))
                    ->icon('heroicon-o-eye')
                    ->visible(fn (array $record): bool => ! $record['shown'] && $record['active'])
                    ->modalHeading(fn (array $record): string => __('Offer :name to filers', ['name' => $record['display_name']]))
                    ->modalDescription(__('The citizen site will show this name and position title to anyone filing about this office. Do this only where the President\'s Office has agreed that the name may be public.'))
                    ->schema([StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, OrgDirectory::SHOW_STEP_UP, null, $data);
                        $this->set($action, $record['id'], true);
                    }),
                Action::make('hide')
                    ->label(__('Stop offering'))
                    ->icon('heroicon-o-eye-slash')
                    ->color('warning')
                    ->visible(fn (array $record): bool => $record['shown'])
                    ->requiresConfirmation()
                    ->modalDescription(__('Filers can no longer choose this official by name. Cases that already name them keep them.'))
                    ->action(fn (array $record, Action $action) => $this->set($action, $record['id'], false)),
            ]);
    }

    private function set(Action $action, string $officialId, bool $shown): void
    {
        ConsoleChange::run($action, fn (): bool => app(OrgDirectory::class)->showToCitizens(
            StepUpCode::user(), $officialId, $shown, StaffAddress::current(),
        ), self::REFUSALS);
    }
}
