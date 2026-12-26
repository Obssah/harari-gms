<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Analytics\DownloadReport;
use App\Actions\Analytics\ScheduledReports;
use App\Actions\Audit\AuditLogLabels;
use App\Domain\Analytics\ReportNotFound;
use App\Domain\Analytics\ReportScheduleRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Scheduled reports (screen C19; issue #556), over ScheduledReports
 * (#313; Q117) and DownloadReport (#315; Q118). The President's Office
 * viewer schedules a monthly report for the region or an office, and an
 * office head for their offices; each keeps a distribution list of staff
 * who can read that scope. The page lists the person's own schedules and
 * the reports they read, and gives each built report as PDF or DOCX. The
 * schedule changes are audited in the database; reading a report is not.
 */
final class ScheduledReportsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who schedules and receives reports (analytics.schedule_report). */
    public const ROLES = ['president_office_viewer', 'office_head'];

    /** The scope value for a report on the whole region. */
    public const REGION = 'region';

    protected string $view = 'filament.pages.scheduled-reports';

    protected static ?string $slug = 'reports';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Oversight';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?int $navigationSort = 10;

    /** @var ?list<array{id: string, office_id: ?string, office_name: ?string, locale: string, formats: list<string>, created_at: string, stopped_at: ?string, recipients: list<array{id: string, name: string}>}> */
    private ?array $schedules = null;

    /** @var ?list<array{id: string, schedule_id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: list<string>, status: string, built_at: string, owned: bool}> */
    private ?array $reports = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    /** The menu's name for it, as in the Gate D prototype; the page keeps its title (issue #1172). */
    public static function getNavigationLabel(): string
    {
        return __('Reports');
    }

    public function getTitle(): string
    {
        return __('Scheduled reports');
    }

    /** @return array<string, string> report language => name */
    public static function locales(): array
    {
        return ['har' => __('Harari'), 'om' => __('Afaan Oromoo'), 'am' => __('Amharic'), 'en' => __('English')];
    }

    /** @return array<string, string> file format => name */
    public static function formats(): array
    {
        return ['pdf' => __('PDF'), 'docx' => __('DOCX (Word)')];
    }

    /**
     * The person's schedules, live ones first, ready to show.
     *
     * @return list<array{id: string, scope: string, language: string, formats: string, recipients: string, since: string, stopped: ?string}>
     */
    public function schedules(): array
    {
        return array_map(fn (array $schedule): array => [
            'id' => $schedule['id'],
            'scope' => self::scope($schedule['office_name']),
            'language' => self::locales()[$schedule['locale']] ?? $schedule['locale'],
            'formats' => self::formatNames($schedule['formats']),
            'recipients' => $schedule['recipients'] === []
                ? __('Sent to you only')
                : __('Sent to you and :names', ['names' => implode(', ', array_column($schedule['recipients'], 'name'))]),
            'since' => self::time($schedule['created_at']),
            'stopped' => $schedule['stopped_at'] === null ? null : self::time($schedule['stopped_at']),
        ], $this->scheduleRows());
    }

    /**
     * When the newest report of a schedule was made, as the page shows
     * times; null before its first (the "Last run" column, issue #1219).
     */
    public function lastRun(string $scheduleId): ?string
    {
        $built = array_column(array_filter($this->reportRows(), fn (array $report): bool => $report['schedule_id'] === $scheduleId), 'built_at');
        if ($built === []) {
            return null;
        }
        usort($built, fn (string $a, string $b): int => CarbonImmutable::parse($b)->getTimestamp() <=> CarbonImmutable::parse($a)->getTimestamp());

        return self::time($built[0]);
    }

    /**
     * The reports the person reads, newest month first, keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reportRecords(): array
    {
        $rows = [];
        foreach ($this->reportRows() as $report) {
            $rows[$report['id']] = $report + [
                'month_name' => CarbonImmutable::parse($report['month'])->format('F Y'),
                'scope' => self::scope($report['office_name']),
                'language' => self::locales()[$report['locale']] ?? $report['locale'],
                'format_names' => self::formatNames($report['formats']),
                'state' => $report['status'] === 'built' ? __('Ready') : __('Not built: you no longer held a role for it'),
                'built' => self::time($report['built_at']),
                'whose' => $report['owned'] ? __('Yours') : __('Sent to you'),
            ];
        }

        return $rows;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->reportRecords())
            ->paginated(false)
            ->heading(__('Reports'))
            ->columns([
                TextColumn::make('month_name')->label(__('Month')),
                TextColumn::make('scope')->label(__('For')),
                TextColumn::make('language')->label(__('Language')),
                TextColumn::make('format_names')->label(__('Files')),
                TextColumn::make('state')->label(__('Status')),
                TextColumn::make('built')->label(__('Made')),
                TextColumn::make('whose')->label(__('Whose')),
            ])
            ->emptyStateHeading(__('No report yet.'))
            ->emptyStateDescription(__('A report is made early each month for the month before.'));
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('schedule_report')
                ->label(__('Schedule a report'))
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->scopeOptions() !== [])
                ->modalDescription(__('A report on the month before is made early each month, with counts only, and sent to you and the people you add.'))
                ->schema([
                    Select::make('scope')->label(__('For'))->options(fn (): array => $this->scopeOptions())->required(),
                    Select::make('locale')->label(__('Language'))->options(self::locales())->required(),
                    CheckboxList::make('formats')->label(__('Files'))->options(self::formats())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, fn (): bool => app(ScheduledReports::class)->schedule(
                    $this->user(),
                    self::text($data, 'scope') === self::REGION ? null : self::text($data, 'scope'),
                    self::text($data, 'locale'),
                    self::list($data, 'formats'),
                    StaffAddress::current(),
                ) !== '')),
            Action::make('change_schedule')
                ->label(__('Change a schedule'))
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => $this->liveSchedules() !== [])
                ->schema([
                    Select::make('schedule')->label(__('Schedule'))->options(fn (): array => $this->liveSchedules())->required(),
                    Select::make('locale')->label(__('Language'))->options(self::locales())->required(),
                    CheckboxList::make('formats')->label(__('Files'))->options(self::formats())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, function () use ($data): bool {
                    app(ScheduledReports::class)->change($this->user(), self::text($data, 'schedule'), self::text($data, 'locale'), self::list($data, 'formats'), StaffAddress::current());

                    return true;
                })),
            Action::make('add_recipient')
                ->label(__('Add a recipient'))
                ->icon('heroicon-o-user-plus')
                ->visible(fn (): bool => $this->liveSchedules() !== [])
                ->modalDescription(__('The person must be able to read the report\'s office or region themselves.'))
                ->schema([
                    Select::make('schedule')->label(__('Schedule'))->options(fn (): array => $this->liveSchedules())->required(),
                    TextInput::make('email')->label(__('Their staff email'))->email()->required()->maxLength(254),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, function () use ($data): bool {
                    $staff = app(AuditLogLabels::class)->staffByEmail($this->user(), self::text($data, 'email'));
                    if ($staff === null) {
                        throw new InvalidArgumentException(__('No staff account has that email.'));
                    }
                    app(ScheduledReports::class)->addRecipient($this->user(), self::text($data, 'schedule'), $staff, StaffAddress::current());

                    return true;
                })),
            Action::make('remove_recipient')
                ->label(__('Remove a recipient'))
                ->icon('heroicon-o-user-minus')
                ->visible(fn (): bool => $this->recipients(null) !== [])
                ->schema([
                    Select::make('schedule')->label(__('Schedule'))->options(fn (): array => $this->liveSchedules())->required()->live(),
                    Select::make('recipient')->label(__('Recipient'))->options(fn (Get $get): array => $this->recipients($get('schedule')))->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, function () use ($data): bool {
                    app(ScheduledReports::class)->removeRecipient($this->user(), self::text($data, 'schedule'), self::text($data, 'recipient'), StaffAddress::current());

                    return true;
                })),
            Action::make('stop_schedule')
                ->label(__('Stop a schedule'))
                ->icon('heroicon-o-stop-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->liveSchedules() !== [])
                ->modalDescription(__('No more reports are made for it. The reports already made stay, and a stopped schedule cannot be started again.'))
                ->schema([
                    Select::make('schedule')->label(__('Schedule'))->options(fn (): array => $this->liveSchedules())->required(),
                ])
                ->action(fn (array $data, Action $action) => $this->change($action, function () use ($data): bool {
                    app(ScheduledReports::class)->stop($this->user(), self::text($data, 'schedule'), StaffAddress::current());

                    return true;
                })),
            Action::make('download_report')
                ->label(__('Download a report'))
                ->icon('heroicon-o-document-arrow-down')
                ->visible(fn (): bool => $this->builtReports() !== [])
                ->schema([
                    Select::make('report')->label(__('Report'))->options(fn (): array => $this->builtReports())->required()->live(),
                    Select::make('format')->label(__('File'))->options(fn (Get $get): array => $this->reportFormats($get('report')))->required(),
                ])
                ->action(fn (array $data, Action $action): ?StreamedResponse => $this->download($action, self::text($data, 'report'), self::text($data, 'format'))),
        ];
    }

    /**
     * Where the person may schedule a report: the region, then offices.
     *
     * @return array<string, string>
     */
    private function scopeOptions(): array
    {
        $scopes = app(ScheduledReports::class)->scopes($this->user());

        return ($scopes['region'] ? [self::REGION => __('The whole region')] : []) + $scopes['offices'];
    }

    /** @return array<string, string> the person's live schedules, id => what each is */
    private function liveSchedules(): array
    {
        $live = [];
        foreach ($this->scheduleRows() as $schedule) {
            if ($schedule['stopped_at'] === null) {
                $live[$schedule['id']] = __(':scope, in :language', [
                    'scope' => self::scope($schedule['office_name']),
                    'language' => self::locales()[$schedule['locale']] ?? $schedule['locale'],
                ]);
            }
        }

        return $live;
    }

    /** @return array<string, string> the recipients of $scheduleId (of any live one when null), id => name; the owner is not on the list */
    private function recipients(mixed $scheduleId): array
    {
        $recipients = [];
        foreach ($this->scheduleRows() as $schedule) {
            if ($schedule['stopped_at'] === null && ($scheduleId === null || $schedule['id'] === $scheduleId)) {
                foreach ($schedule['recipients'] as $recipient) {
                    $recipients[$recipient['id']] = $recipient['name'];
                }
            }
        }

        return $recipients;
    }

    /** @return array<string, string> the built reports the person reads, id => what each is */
    private function builtReports(): array
    {
        $built = [];
        foreach ($this->reportRecords() as $id => $report) {
            if ($report['status'] === 'built') {
                $built[$id] = __(':month, :scope', ['month' => $report['month_name'], 'scope' => $report['scope']]);
            }
        }

        return $built;
    }

    /** @return array<string, string> the files $reportId was scheduled in */
    private function reportFormats(mixed $reportId): array
    {
        $formats = $this->reportRecords()[is_string($reportId) ? $reportId : '']['formats'] ?? [];

        return array_intersect_key(self::formats(), array_flip(is_array($formats) ? $formats : []));
    }

    private function download(Action $action, string $reportId, string $format): ?StreamedResponse
    {
        try {
            $file = app(DownloadReport::class)->handle($this->user(), $reportId, $format);
        } catch (ReportNotFound|InvalidArgumentException $e) {
            Notification::make()->danger()->title(__('Not opened'))->body($e->getMessage())->send();
            $action->halt();

            return null;
        }

        return response()->streamDownload(function () use ($file): void {
            echo $file['bytes'];
        }, $file['filename'], ['Content-Type' => $file['mime']]);
    }

    /** @param  Closure(): bool  $change */
    private function change(Action $action, Closure $change): void
    {
        ConsoleChange::run($action, $change, [ReportScheduleRefused::class, ReportNotFound::class]);
        $this->schedules = null;
        $this->reports = null;
    }

    private static function scope(?string $officeName): string
    {
        return $officeName ?? __('The whole region');
    }

    /** @param  list<string>  $formats */
    private static function formatNames(array $formats): string
    {
        return implode(', ', array_map(fn (string $format): string => self::formats()[$format] ?? $format, $formats));
    }

    private static function time(string $at): string
    {
        return CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function list(array $data, string $key): array
    {
        $values = is_array($data[$key] ?? null) ? $data[$key] : [];

        return array_values(array_filter($values, 'is_string'));
    }

    /** @return list<array{id: string, office_id: ?string, office_name: ?string, locale: string, formats: list<string>, created_at: string, stopped_at: ?string, recipients: list<array{id: string, name: string}>}> */
    private function scheduleRows(): array
    {
        return $this->schedules ??= app(ScheduledReports::class)->schedules($this->user());
    }

    /** @return list<array{id: string, schedule_id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: list<string>, status: string, built_at: string, owned: bool}> */
    private function reportRows(): array
    {
        return $this->reports ??= app(ScheduledReports::class)->reports($this->user());
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('Scheduled reports need a signed-in staff member.');
        }

        return $user;
    }
}
