<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\ListFeatureSwitches;
use App\Actions\Config\SetFeatureFlag;
use App\Domain\Config\FeatureChangeRefused;
use App\Domain\Config\FeatureLocked;
use App\Domain\Config\FeatureNotFound;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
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
 * D13 feature flags (staff-console-map.md §5; Q93; issue #410). Every
 * flag is off at launch. Turning one on takes a reason and a fresh
 * authenticator code; turning one off takes a reason only. A locked flag
 * sends data abroad and only a migration turns it on (ADR-0016).
 */
final class FeatureFlagsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const REFUSALS = [FeatureChangeRefused::class, FeatureLocked::class, FeatureNotFound::class];

    protected string $view = 'filament.admin.pages.feature-flags';

    protected static ?string $slug = 'feature-flags';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-flag';

    public static function getNavigationLabel(): string
    {
        return __('Feature flags');
    }

    public function getTitle(): string
    {
        return __('Feature flags');
    }

    /**
     * The prototype's D13 has the flags and the AI kill switches on one
     * screen (issue #1227): each AI capability with the languages it is on
     * in, read from the AI switches page, which keeps their actions. Both
     * pages are for administrators.
     *
     * @return array{flags_on: int, flags: int, switches_on: int, switches: int, capabilities: list<array{capability: string, on: list<string>, all: int}>}
     */
    public function summary(): array
    {
        $flags = $this->rows();
        $switches = app(AiSwitchesPage::class)->rows();

        $capabilities = [];
        foreach ($switches as $switch) {
            $capabilities[$switch['capability']] ??= ['capability' => $switch['capability'], 'on' => [], 'all' => 0];
            $capabilities[$switch['capability']]['all']++;
            if ($switch['enabled']) {
                $capabilities[$switch['capability']]['on'][] = $switch['language'];
            }
        }

        return [
            'flags_on' => count(array_filter($flags, fn (array $f): bool => $f['enabled'])),
            'flags' => count($flags),
            'switches_on' => count(array_filter($switches, fn (array $s): bool => $s['enabled'])),
            'switches' => count($switches),
            'capabilities' => array_values($capabilities),
        ];
    }

    /**
     * Keyed by flag key, unlocked flags first.
     *
     * @return array<string, array{key: string, enabled: bool, locked: bool, changed_by_name: ?string, changed_at: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ListFeatureSwitches::class)->handle(StepUpCode::user())['flags'] as $flag) {
            $rows[$flag['key']] = $flag;
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('key')->label(__('Flag'))->fontFamily('mono'),
                TextColumn::make('about')->label(__('What it does'))->wrap()
                    ->state(fn (array $record): string => self::about($record['key'])[0]),
                TextColumn::make('when')->label(__('When'))->wrap()
                    ->state(fn (array $record): string => self::about($record['key'])[1]),
                IconColumn::make('enabled')->label(__('On'))->boolean(),
                IconColumn::make('locked')->label(__('Locked: sends data abroad'))->boolean(),
                TextColumn::make('changed_by_name')->label(__('Last changed by'))->placeholder('—'),
                TextColumn::make('changed_at')->label(__('Changed at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone())->placeholder('—'),
            ])
            ->recordActions([
                Action::make('turnOn')
                    ->label(__('Turn on'))
                    ->icon('heroicon-o-play')
                    ->visible(fn (array $record): bool => ! $record['enabled'] && ! $record['locked'])
                    ->modalHeading(fn (array $record): string => __('Turn on :flag', ['flag' => $record['key']]))
                    ->schema([ReasonField::make(), StepUpCode::field()])
                    ->action(function (array $data, array $record, Action $action): void {
                        StepUpCode::grant($action, SetFeatureFlag::STEP_UP_ACTION, null, $data);
                        $this->set($action, $record['key'], true, $data);
                    }),
                Action::make('turnOff')
                    ->label(__('Turn off'))
                    ->icon('heroicon-o-stop')
                    ->color('danger')
                    ->visible(fn (array $record): bool => $record['enabled'])
                    ->modalHeading(fn (array $record): string => __('Turn off :flag', ['flag' => $record['key']]))
                    ->schema([ReasonField::make()])
                    ->action(fn (array $data, array $record, Action $action) => $this->set($action, $record['key'], false, $data)),
            ]);
    }

    /**
     * What a flag does and when it is meant to be turned on, so an
     * administrator need not know the keys (Q93, Q285). Fayda sign-in
     * is for a later release and stays off at the first (obssa,
     * 2026-12-14; "Decisions of 2026-12-14, later" in 00-open-questions.md).
     *
     * @return array{0: string, 1: string}
     */
    public static function about(string $key): array
    {
        $locked = __('Locked: only a reviewed migration turns it on.');

        return match ($key) {
            'locale.so' => [__('The citizen site in Somali.'), __('Later: needs Somali texts checked by a person first.')],
            'intake.voice_notes' => [__('Citizens may record a voice note when they file.'), __('First release: install FFmpeg on the worker host first.')],
            'citizen.fayda_sign_in' => [__('Citizens sign in with their Fayda national ID.'), __('Later release: not used at the first release; needs Fayda onboarding with NIDP.')],
            'public.statistics' => [__('The public statistics page and its data on /api/v1.'), __('First release: when the office is ready to publish.')],
            'channel.telegram' => [__('Filing and notices through a Telegram bot.'), $locked],
            'channel.push' => [__('Push notices to the mobile app through foreign servers.'), $locked],
            'channel.foreign_email' => [__('Email through a provider outside Ethiopia.'), $locked],
            'channel.foreign_sms' => [__('Text messages through a provider outside Ethiopia.'), $locked],
            'channel.sms_inbound' => [__('Citizens text the short code to file a grievance or check a case (the aggregator\'s webhook).'), __('Later release: needs the short code, the aggregator and its processing agreement (Q13, Q281).')],
            default => [__('No description yet.'), '—'],
        };
    }

    /** @param  array<string, mixed>  $data */
    private function set(Action $action, string $key, bool $enabled, array $data): void
    {
        ConsoleChange::run($action, fn (): bool => app(SetFeatureFlag::class)->handle(
            StepUpCode::user(), $key, $enabled, ReasonField::from($data), StaffAddress::current(),
        ), self::REFUSALS);
    }
}
