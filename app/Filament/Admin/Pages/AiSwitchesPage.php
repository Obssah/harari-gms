<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\ListFeatureSwitches;
use App\Actions\Config\SetCapabilitySwitch;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D13 AI kill switches (staff-console-map.md §5; ADR-0012 rule 1; Q93;
 * issue #410): one switch per capability and language, off until the
 * capability is evaluated. Turning one on takes a reason and a fresh
 * authenticator code. Turning one off, or a whole capability in every
 * language at once (the kill switch), takes a reason only. Harari text
 * goes to human translators only, so Harari translation and
 * transcription are never turned on (rule 5).
 */
final class AiSwitchesPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    /** Capability and language pairs that never have a "Turn on". */
    public const HUMAN_ONLY = ['translation:har', 'transcription:har'];

    protected string $view = 'filament.admin.pages.ai-switches';

    protected static ?string $slug = 'ai-switches';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    public static function getNavigationLabel(): string
    {
        return __('AI kill switches');
    }

    public function getTitle(): string
    {
        return __('AI kill switches');
    }

    /**
     * Keyed "capability:locale".
     *
     * @return array<string, array{capability: string, locale: string, language: string, enabled: bool, changed_by_name: ?string, changed_at: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ListFeatureSwitches::class)->handle(StepUpCode::user())['switches'] as $switch) {
            $rows[$switch['capability'].':'.$switch['locale']] = [
                'capability' => $switch['capability'],
                'locale' => $switch['locale'],
                'language' => self::language($switch['locale']),
                'enabled' => $switch['enabled'],
                'changed_by_name' => $switch['changed_by_name'],
                'changed_at' => $switch['changed_at'],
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
                TextColumn::make('capability')->label(__('Capability'))->fontFamily('mono'),
                TextColumn::make('language')->label(__('Language')),
                IconColumn::make('enabled')->label(__('On'))->boolean(),
                TextColumn::make('changed_by_name')->label(__('Last changed by'))->placeholder('—'),
                TextColumn::make('changed_at')->label(__('Changed at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone())->placeholder('—'),
            ])
            ->headerActions([
                Action::make('killSwitch')
                    ->label(__('Kill switch'))
                    ->icon('heroicon-o-power')
                    ->color('danger')
                    ->modalHeading(__('Turn a capability off in every language'))
                    ->modalDescription(__('This takes effect at once and needs no authenticator code.'))
                    ->schema([
                        Select::make('capability')
                            ->label(__('Capability'))
                            ->options(array_combine(SetCapabilitySwitch::CAPABILITIES, SetCapabilitySwitch::CAPABILITIES))
                            ->required(),
                        ReasonField::make(),
                    ])
                    ->action(fn (array $data, Action $action) => $this->set(
                        $action, is_string($data['capability'] ?? null) ? $data['capability'] : '', null, false, $data,
                    )),
            ])
            ->recordActions([
                Action::make('turnOn')
                    ->label(__('Turn on'))
                    ->icon('heroicon-o-play')
                    ->visible(fn (array $record): bool => ! $record['enabled']
                        && ! in_array($record['capability'].':'.$record['locale'], self::HUMAN_ONLY, true))
                    ->modalHeading(fn (array $record): string => __('Turn on :capability in :language', ['capability' => $record['capability'], 'language' => $record['language']]))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, SetCapabilitySwitch::STEP_UP_ACTION, null, $data);
                        $this->set($action, $record['capability'], $record['locale'], true, $data);
                    }),
                Action::make('turnOff')
                    ->label(__('Turn off'))
                    ->icon('heroicon-o-stop')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['enabled'])
                    ->modalHeading(fn (array $record): string => __('Turn off :capability in :language', ['capability' => $record['capability'], 'language' => $record['language']]))
                    ->schema([ReasonField::make()])
                    ->action(fn (array $data, array $record, Action $action) => $this->set($action, $record['capability'], $record['locale'], false, $data)),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    private function set(Action $action, string $capability, ?string $locale, bool $enabled, array $data): void
    {
        ConsoleChange::run($action, fn (): int => app(SetCapabilitySwitch::class)->handle(
            StepUpCode::user(), $capability, $locale, $enabled, ReasonField::from($data), StaffAddress::current(),
        ), FeatureFlagsPage::REFUSALS);
    }

    private static function language(string $locale): string
    {
        return match ($locale) {
            'har' => __('Harari'),
            'om' => __('Afaan Oromoo'),
            'am' => __('Amharic'),
            'en' => __('English'),
            default => $locale,
        };
    }
}
