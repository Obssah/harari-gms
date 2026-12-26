<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\RootCauseList;
use App\Domain\Config\RootCauseChangeRefused;
use App\Domain\Config\RootCauseCodeTaken;
use App\Domain\Config\RootCauseNotFound;
use App\Filament\Admin\Pages\Concerns\ContentOwnersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Pages\CasePage;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The root-cause list (staff-console-map.md C16; F40; issue #522; Q114),
 * over RootCauseList (#307): the codes case-handling staff give a case,
 * and that corrective actions are opened for. A content owner adds them,
 * changes their kind and label, and retires or brings them back. A code
 * never changes and an entry is never deleted, so old tags keep their
 * meaning.
 */
final class RootCausesPage extends Page implements HasTable
{
    use ContentOwnersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [RootCauseChangeRefused::class, RootCauseCodeTaken::class, RootCauseNotFound::class];

    protected string $view = 'filament.admin.pages.root-causes';

    protected static ?string $slug = 'root-causes';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Case configuration';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 7;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    public static function getNavigationLabel(): string
    {
        return __('Root causes');
    }

    public function getTitle(): string
    {
        return __('Root causes');
    }

    /**
     * Keyed by code: active ones first, then by kind, then by label.
     *
     * @return array<string, array{code: string, kind: string, label: string, active: bool}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(RootCauseList::class)->list(StepUpCode::user()) as $cause) {
            $rows[$cause['code']] = $cause;
        }

        return $rows;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(__('Add a root cause'))
                ->icon('heroicon-o-plus')
                ->modalDescription(__('The code never changes once it is saved, and a root cause is never deleted: retire it instead.'))
                ->schema([
                    TextInput::make('code')->label(__('Code'))->required()->maxLength(64)->regex('/^[a-z][a-z0-9_]*$/')
                        ->helperText(__('Lowercase letters, digits and underscores, starting with a letter, for example late_service.')),
                    ...self::fields(),
                ])
                ->action(fn (array $data, Action $action) => ConsoleChange::run($action, function () use ($data): bool {
                    app(RootCauseList::class)->add(StepUpCode::user(), self::text($data, 'code'), self::text($data, 'kind'), self::text($data, 'label'));

                    return true;
                }, self::REFUSALS)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No root cause yet.'))
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono'),
                TextColumn::make('kind')->label(__('Kind'))->formatStateUsing(fn (string $state): string => CasePage::rootCauseKinds()[$state] ?? $state),
                TextColumn::make('label')->label(__('Label'))->wrap(),
                TextColumn::make('active')->label(__('Offered'))->badge()
                    ->state(fn (array $record): string => ($record['active'] ?? false) === true ? __('Active') : __('Retired'))
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->modalDescription(__('A changed label shows on every case tagged with the root cause. A retired root cause is no longer offered, and cases keep it.'))
                    ->fillForm(fn (array $record): array => ['kind' => $record['kind'] ?? null, 'label' => $record['label'] ?? null, 'active' => $record['active'] ?? false])
                    ->schema([...self::fields(), Toggle::make('active')->label(__('Offer it to staff'))])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        $changes = [];
                        foreach (['kind', 'label'] as $field) {
                            if (self::text($data, $field) !== ($record[$field] ?? null)) {
                                $changes[$field] = self::text($data, $field);
                            }
                        }
                        $active = ($data['active'] ?? false) === true;
                        if ($active !== ($record['active'] ?? false)) {
                            $changes['active'] = $active;
                        }
                        if ($changes === []) {
                            return false;
                        }
                        app(RootCauseList::class)->change(StepUpCode::user(), self::text($record, 'code'), $changes);

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** @return list<Select|TextInput> the fields an add and an edit share */
    private static function fields(): array
    {
        return [
            Select::make('kind')->label(__('Kind'))->required()->options(CasePage::rootCauseKinds()),
            TextInput::make('label')->label(__('Label'))->required()->minLength(3)->maxLength(200),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }
}
