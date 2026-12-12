<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\AdminPanelAccess;
use App\Actions\Config\ChannelSettings;
use App\Domain\Config\ChannelChangeRefused;
use App\Filament\Support\StaffAddress;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;

/**
 * D16 Channels (staff-console-map.md §5; notifications.md §2, §7; Q100;
 * issue #408). An administrator pauses SMS or email at once, with a
 * reason; resuming it and setting the SMS sender ID and short code take a
 * fresh authenticator code too. Telegram stays off (ADR-0016) and there
 * is no USSD.
 */
final class ChannelSettingsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.channel-settings';

    protected static ?string $slug = 'channels';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    public static function getNavigationLabel(): string
    {
        return __('Channels');
    }

    public function getTitle(): string
    {
        return __('Outside channels');
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(AdminPanelAccess::class)->allows($user);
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
                TextColumn::make('changed_at')->label(__('Changed at'))->placeholder('—'),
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
            ->modalDescription(__('Notices on this channel wait until it is resumed. Resuming needs a fresh authenticator code.'))
            ->schema([self::reasonField()])
            ->action(fn (array $data, array $record, Action $action) => $this->change($action, fn (): bool => app(ChannelSettings::class)->pause(
                StepUpCode::user(), $record['channel'], self::text($data, 'reason'), StaffAddress::current(),
            )));
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label(__('Resume'))
            ->icon('heroicon-o-play')
            ->visible(fn (array $record): bool => $record['paused'])
            ->modalHeading(fn (array $record): string => __('Resume :channel', ['channel' => $record['name']]))
            ->schema([self::reasonField(), StepUpCode::field()])
            ->action(function (array $data, array $record, Action $action): void {
                StepUpCode::grant($action, ChannelSettings::RESUME_STEP_UP, null, $data);

                $this->change($action, fn (): bool => app(ChannelSettings::class)->resume(
                    StepUpCode::user(), $record['channel'], self::text($data, 'reason'), StaffAddress::current(),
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
                self::reasonField(),
                StepUpCode::field(),
            ])
            ->action(function (array $data, Action $action): void {
                StepUpCode::grant($action, ChannelSettings::SMS_SENDER_STEP_UP, null, $data);

                $this->change($action, fn (): bool => app(ChannelSettings::class)->setSmsSender(
                    StepUpCode::user(),
                    self::optional($data, 'sender_id'),
                    self::optional($data, 'short_code'),
                    self::text($data, 'reason'),
                    StaffAddress::current(),
                ));
            });
    }

    /**
     * Runs one change and says how it went; a refusal keeps the dialog open.
     *
     * @param  Closure(): bool  $change
     */
    private function change(Action $action, Closure $change): void
    {
        try {
            $changed = $change();
        } catch (InvalidArgumentException|ChannelChangeRefused|StepUpRequired $e) {
            Notification::make()->danger()->title(__('Not changed'))->body($e->getMessage())->send();
            $action->halt();

            return;
        }

        Notification::make()->success()->title($changed ? __('Saved') : __('Nothing changed'))->send();
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label(__('Reason'))
            ->helperText(__('Kept with the change. 10 to 2000 characters.'))
            ->required()
            ->minLength(10)
            ->maxLength(2000);
    }

    private static function channelName(string $channel): string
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
