<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Config\Hotlines;
use App\Domain\Config\HotlineChangeRefused;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;

/**
 * Hotline and emergency numbers (screens A01, A02b, B04; next to D16;
 * issue #406; Q09, Q160). The four kinds, each with its number, whether
 * the client has confirmed it and whether the citizen sites show it.
 * "Change" takes a reason and a fresh authenticator code, and calls
 * App\Actions\Config\Hotlines, which keeps and audits each change.
 */
final class HotlineNumbers extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.hotline-numbers';

    protected static ?string $slug = 'hotlines';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-phone';

    public static function getNavigationLabel(): string
    {
        return __('Hotlines');
    }

    public function getTitle(): string
    {
        return __('Hotline and emergency numbers');
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->allows($user);
    }

    /**
     * One row per kind, the GMS hotline included before it has a number.
     *
     * @return array<string, array{kind: string, line: string, number: ?string, emergency: bool, confirmed: bool, shown: bool, changed_by_name: ?string, changed_at: ?string}>
     */
    public function rows(): array
    {
        $saved = [];
        foreach (app(Hotlines::class)->list(StepUpCode::user()) as $row) {
            $saved[$row['kind']] = $row;
        }

        $rows = [];
        foreach (Hotlines::KINDS as $kind) {
            $row = $saved[$kind] ?? null;
            $rows[$kind] = [
                'kind' => $kind,
                'line' => __('api.hotline.'.$kind),
                'number' => $row['number'] ?? null,
                'emergency' => $kind !== 'gms',
                'confirmed' => $row['confirmed'] ?? false,
                'shown' => $row['shown'] ?? false,
                'changed_by_name' => $row['changed_by_name'] ?? null,
                'changed_at' => $row['changed_at'] ?? null,
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('line')->label(__('Line')),
                TextColumn::make('number')->label(__('Number'))->placeholder(__('Not set')),
                IconColumn::make('emergency')->label(__('Emergency'))->boolean(),
                IconColumn::make('confirmed')->label(__('Confirmed by the client'))->boolean(),
                IconColumn::make('shown')->label(__('Shown to citizens'))->boolean(),
                TextColumn::make('changed_by_name')->label(__('Last changed by'))->placeholder('—'),
                TextColumn::make('changed_at')->label(__('Changed at'))->placeholder('—'),
            ])
            ->recordActions([$this->changeAction()]);
    }

    private function changeAction(): Action
    {
        return Action::make('change')
            ->label(__('Change'))
            ->icon('heroicon-o-pencil-square')
            ->modalHeading(fn (array $record): string => __('Change: :line', ['line' => $record['line']]))
            ->fillForm(fn (array $record): array => [
                'number' => $record['number'],
                'confirmed' => $record['confirmed'],
                'shown' => $record['number'] === null ? true : $record['shown'],
            ])
            ->schema([
                TextInput::make('number')
                    ->label(__('Number'))
                    ->helperText(__('3 to 10 digits. Spaces and dashes are dropped.'))
                    ->required()
                    ->maxLength(20)
                    ->regex('/^[0-9 -]+$/'),
                Toggle::make('confirmed')->label(__('The client has confirmed this number')),
                Toggle::make('shown')->label(__('Show it on the citizen sites')),
                Textarea::make('reason')
                    ->label(__('Reason'))
                    ->helperText(__('Kept with the change. 10 to 2000 characters.'))
                    ->required()
                    ->minLength(10)
                    ->maxLength(2000),
                StepUpCode::field(),
            ])
            ->action(function (array $data, array $record, Action $action): void {
                StepUpCode::grant($action, Hotlines::STEP_UP, null, $data);

                try {
                    $changed = app(Hotlines::class)->set(
                        StepUpCode::user(),
                        $record['kind'],
                        is_string($data['number'] ?? null) ? $data['number'] : '',
                        ($data['confirmed'] ?? false) === true,
                        ($data['shown'] ?? false) === true,
                        is_string($data['reason'] ?? null) ? $data['reason'] : '',
                        StaffAddress::current(),
                    );
                } catch (InvalidArgumentException|HotlineChangeRefused|StepUpRequired $e) {
                    Notification::make()->danger()->title(__('Not changed'))->body($e->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title($changed ? __('Saved') : __('Nothing changed'))->send();
            });
    }
}
