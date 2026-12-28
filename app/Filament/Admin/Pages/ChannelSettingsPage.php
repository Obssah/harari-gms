<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Config\ChannelSettings;
use App\Actions\Config\ListFeatureSwitches;
use App\Domain\Config\ChannelChangeRefused;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ReasonField;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * D16 Channels (staff-console-map.md §5; notifications.md §2, §7; Q100;
 * issue #408). An administrator pauses SMS or email at once, with a
 * reason; resuming it and setting the SMS sender ID and short code take a
 * fresh authenticator code too. While SMS is paused the citizen site and
 * the app offer nothing by SMS (issue #1108). Telegram stays off
 * (ADR-0016) and there is no USSD.
 */
final class ChannelSettingsPage extends Page implements HasTable
{
    use AdministratorsOnly;
    use FreshTableRows;
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.channel-settings';

    protected static ?string $slug = 'channels';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Content & channels';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    public static function getNavigationLabel(): string
    {
        return __('Channels');
    }

    public function getTitle(): string
    {
        return __('Outside channels');
    }

    /**
     * @return array<string, array{channel: string, name: string, paused: bool, sms_sender_id: ?string, sms_short_code: ?string, changed_by_name: ?string, changed_at: ?string}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(ChannelSettings::class)->list(StepUpCode::user()) as $row) {
            $rows[$row['channel']] = ['name' => self::channelName($row['channel'])] + $row;
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label(__('Channel')),
                IconColumn::make('paused')->label(__('Paused'))->boolean(),
                TextColumn::make('sms_sender_id')->label(__('SMS sender ID'))->placeholder('—'),
                TextColumn::make('sms_short_code')->label(__('SMS short code'))->placeholder('—'),
                TextColumn::make('changed_by_name')->label(__('Last changed by'))->placeholder('—'),
                TextColumn::make('changed_at')->label(__('Changed at'))->dateTime('Y-m-d H:i', EthiopianCalendar::timezone())->placeholder('—'),
            ])
            ->recordActions([$this->pauseAction(), $this->resumeAction(), $this->smsSenderAction()]);
    }

    private function pauseAction(): Action
    {
        return Action::make('pause')
            ->label(__('Pause'))
            ->icon('heroicon-o-pause')
            ->color('danger')
            ->visible(fn (array $record): bool => ! $record['paused'])
            ->modalHeading(fn (array $record): string => __('Pause :channel', ['channel' => $record['name']]))
            ->modalDescription(fn (array $record): string => $record['channel'] === 'sms'
                ? __('Notices by SMS wait until it is resumed. The citizen site and the app also stop offering anything by SMS: sign-in with a phone code, a receipt copy by SMS and SMS for updates. Resuming needs a fresh authenticator code.')
                : __('Notices on this channel wait until it is resumed. Resuming needs a fresh authenticator code.'))
            ->schema([ReasonField::make()])
            ->action(fn (array $data, array $record, Action $action) => $this->change($action, fn (): bool => app(ChannelSettings::class)->pause(
                StepUpCode::user(), $record['channel'], ReasonField::from($data), StaffAddress::current(),
            )));
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label(__('Resume'))
            ->icon('heroicon-o-play')
            ->visible(fn (array $record): bool => $record['paused'])
            ->modalHeading(fn (array $record): string => __('Resume :channel', ['channel' => $record['name']]))
            ->schema([ReasonField::make(), StepUpCode::field()])
            ->action(function (array $data, array $record, Action $action): void {
                StepUpCode::grant($action, ChannelSettings::RESUME_STEP_UP, null, $data);

                $this->change($action, fn (): bool => app(ChannelSettings::class)->resume(
                    StepUpCode::user(), $record['channel'], ReasonField::from($data), StaffAddress::current(),
                ));
            });
    }

    private function smsSenderAction(): Action
    {
        return Action::make('smsSender')
            ->label(__('SMS sender'))
            ->icon('heroicon-o-identification')
            ->visible(fn (array $record): bool => $record['channel'] === 'sms')
            ->modalHeading(__('SMS sender ID and short code'))
            ->fillForm(fn (array $record): array => [
                'sender_id' => $record['sms_sender_id'],
                'short_code' => $record['sms_short_code'],
            ])
            ->schema([
                TextInput::make('sender_id')
                    ->label(__('Sender ID'))
                    ->helperText(__('3 to 11 letters, digits or spaces, with at least one letter. Leave empty to clear it.'))
                    ->maxLength(11),
                TextInput::make('short_code')
                    ->label(__('Short code'))
                    ->helperText(__('3 to 6 digits. Leave empty to clear it.'))
                    ->maxLength(6)
                    ->regex('/^[0-9]*$/'),
                ReasonField::make(),
                StepUpCode::field(),
            ])
            ->action(function (array $data, Action $action): void {
                StepUpCode::grant($action, ChannelSettings::SMS_SENDER_STEP_UP, null, $data);

                $this->change($action, fn (): bool => app(ChannelSettings::class)->setSmsSender(
                    StepUpCode::user(),
                    self::optional($data, 'sender_id'),
                    self::optional($data, 'short_code'),
                    ReasonField::from($data),
                    StaffAddress::current(),
                ));
            });
    }

    /**
     * The prototype's D16 cards (issue #1227): SMS and Email from the
     * channel settings, Telegram from its feature flag, which stays locked
     * while the bot would send data abroad.
     *
     * @param  array<string, array{channel: string, name: string, paused: bool, sms_sender_id: ?string, sms_short_code: ?string, changed_by_name: ?string, changed_at: ?string}>  $rows
     * @param  list<array{key: string, enabled: bool, locked: bool, changed_by_name: ?string, changed_at: ?string}>  $flags
     * @return list<array{name: string, status: string, color: string, facts: array<string, string>}>
     */
    public static function cards(array $rows, array $flags): array
    {
        $cards = [];
        foreach (['sms', 'email'] as $channel) {
            $row = $rows[$channel] ?? null;
            if ($row === null) {
                continue;
            }
            $facts = $channel === 'sms'
                ? [__('Sender ID') => $row['sms_sender_id'] ?? __('Not set'), __('Short code') => $row['sms_short_code'] ?? __('Not set')]
                : [];
            $facts[__('Last changed')] = $row['changed_at'] === null ? __('Never') : __(':at by :name', ['at' => MyWorkPage::time($row['changed_at']), 'name' => (string) $row['changed_by_name']]);
            $cards[] = ['name' => $row['name'], 'status' => $row['paused'] ? __('Paused') : __('Sending'), 'color' => $row['paused'] ? 'warning' : 'success', 'facts' => $facts];
        }

        $telegram = array_values(array_filter($flags, fn (array $f): bool => $f['key'] === 'channel.telegram'))[0] ?? null;
        $cards[] = [
            'name' => __('Telegram'),
            'status' => $telegram !== null && $telegram['enabled'] ? __('On') : __('Off'),
            'color' => $telegram !== null && $telegram['enabled'] ? 'success' : 'gray',
            'facts' => [__('Flag') => 'channel.telegram', __('Turned on by') => ($telegram['locked'] ?? true) ? __('A reviewed migration only: the bot sends data abroad') : __('An administrator, on Feature flags')],
        ];

        return $cards;
    }

    /**
     * The cards for this page's rows and the feature flags.
     *
     * @return list<array{name: string, status: string, color: string, facts: array<string, string>}>
     */
    public function channelCards(): array
    {
        return self::cards($this->rows(), app(ListFeatureSwitches::class)->handle(StepUpCode::user())['flags']);
    }

    /** @param  Closure(): bool  $change */
    private function change(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, $change, [ChannelChangeRefused::class]);
    }

    /** A channel key in words; the admin home shows it too (issue #1155). */
    public static function channelName(string $channel): string
    {
        return match ($channel) {
            'sms' => __('SMS'),
            'email' => __('Email'),
            default => $channel,
        };
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /** @param  array<string, mixed>  $data */
    private static function optional(array $data, string $key): ?string
    {
        $value = trim(self::text($data, $key));

        return $value === '' ? null : $value;
    }
}
