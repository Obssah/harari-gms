<?php

namespace App\Filament\Pages;

use App\Actions\Messaging\CountUnreadStaffNotices;
use App\Actions\Messaging\ListStaffNotices;
use App\Actions\Messaging\ListSystemAlerts;
use App\Actions\Messaging\MarkStaffNoticesSeen;
use App\Actions\Messaging\SetStaffAlerts;
use App\Actions\Messaging\ShowStaffAlerts;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\StaffNoticeKind;
use App\Domain\Messaging\SystemAlertKind;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\ConsoleTopbar;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use LogicException;

/**
 * The staff notification centre (notifications.md §6; issue #578; Q178),
 * over ListStaffNotices (#172, Q58) and ListSystemAlerts (#208, Q72): the
 * signed-in person's items, newest first, with the unread ones marked,
 * and the system alerts their roles receive. Everything is read in the
 * person's RLS context, so a case they cannot see, or are excluded from,
 * never appears. An item says what happened, the case reference where it
 * has one and the time in Addis Ababa; never the case text.
 *
 * "Mark all as seen" moves the person's one "seen until" mark to now
 * (MarkStaffNoticesSeen). "Alerts outside the staff site" sets the
 * content-free SMS or email alerts (SetStaffAlerts, #200, Q68): only
 * counts are sent, never a reference.
 *
 * Every staff member may open it. Read once per request.
 */
final class NotificationsPage extends Page
{
    protected string $view = 'filament.pages.notifications';

    protected static ?string $slug = 'notifications';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell';

    protected static ?int $navigationSort = -2;

    /**
     * @var ?array{unread: int, items: list<array{label: string, reference: ?string, url: ?string, at: string, unread: bool}>, alerts: list<array{label: string, at: string, unread: bool}>}
     */
    private ?array $centre = null;

    public static function canAccess(): bool
    {
        return Filament::auth()->user() instanceof StaffUser;
    }

    public static function getNavigationLabel(): string
    {
        return __('Notifications');
    }

    public function getTitle(): string
    {
        return __('Notifications');
    }

    /**
     * The unread count on the menu entry, as on the bell (issue #1175;
     * Q178): remembered for a minute, none when nothing is unread.
     */
    public static function getNavigationBadge(): ?string
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            return null;
        }

        return ConsoleTopbar::badge(app(CountUnreadStaffNotices::class)->handle($user));
    }

    /**
     * The items and the system alerts, ready to show, with how many of
     * them are unread.
     *
     * @return array{unread: int, items: list<array{label: string, reference: ?string, url: ?string, at: string, unread: bool}>, alerts: list<array{label: string, at: string, unread: bool}>}
     */
    public function centre(): array
    {
        if ($this->centre !== null) {
            return $this->centre;
        }

        $user = $this->user();
        $notices = app(ListStaffNotices::class)->handle($user);
        $alerts = app(ListSystemAlerts::class)->handle($user);
        $cases = CasePage::canAccess();

        return $this->centre = [
            'unread' => $notices['unread'] + $alerts['unread'],
            'items' => array_map(fn (array $item): array => [
                'label' => self::noticeLabel($item['kind'], $item['level']),
                'reference' => $item['reference'],
                'url' => $this->noticeUrl($item['kind'], $item['case_id'], $cases),
                'at' => MyWorkPage::time($item['at']),
                'unread' => $item['unread'],
            ], $notices['items']),
            'alerts' => array_map(fn (array $alert): array => [
                'label' => self::alertLabel($alert),
                'at' => MyWorkPage::time($alert['at']),
                'unread' => $alert['unread'],
            ], $alerts['items']),
        ];
    }

    /**
     * The person's alerts outside the staff site, in words.
     */
    public function alertChoice(): string
    {
        $choice = app(ShowStaffAlerts::class)->handle($this->user());
        if ($choice === null) {
            return __('Off: nothing is sent outside the staff site.');
        }

        $cadence = self::cadences()[$choice['cadence']] ?? $choice['cadence'];
        $locale = DeskFilingPage::locales()[$choice['locale']] ?? $choice['locale'];

        return $choice['channel'] === 'sms'
            ? __('By text message to the number ending :ending, :cadence, in :language.', ['ending' => $choice['phone_ending'] ?? '', 'cadence' => $cadence, 'language' => $locale])
            : __('By email to your account address, :cadence, in :language.', ['cadence' => $cadence, 'language' => $locale]);
    }

    /**
     * What an item says: what happened, with the level of an escalation.
     */
    public static function noticeLabel(StaffNoticeKind $kind, ?int $level): string
    {
        return match ($kind) {
            StaffNoticeKind::Escalation => __('Escalated, level :level', ['level' => 'L'.($level ?? 0)]),
            StaffNoticeKind::Assignment => __('Assigned to your office, and nobody has accepted it'),
            StaffNoticeKind::InformationAnswered => __('The citizen answered a request for information'),
            StaffNoticeKind::HoldReviewDue => __('The review of a hold is due'),
            StaffNoticeKind::ApprovalWaiting => __('Waits for your approval'),
            StaffNoticeKind::TranslationWaiting => __('A citizen text waits for a translation'),
            StaffNoticeKind::CaseHandedOver => __('A case was handed to you'),
            StaffNoticeKind::ReportReady => __('A monthly report is ready'),
            StaffNoticeKind::TaskAssigned => __('A task was given to you'),
            StaffNoticeKind::TaskDue => __('A task of yours is due today'),
            StaffNoticeKind::HelpWaiting => __('Another office asks your office for help'),
            StaffNoticeKind::HelpReplied => __('Your request for help was answered or declined'),
            StaffNoticeKind::RequestDecided => __('Your request was approved or declined'),
        };
    }

    /**
     * What a system alert says.
     *
     * @param  array{kind: SystemAlertKind, eth_year: ?int, days: ?int, channel: ?string, tries: ?int, failed: ?int}  $alert
     */
    public static function alertLabel(array $alert): string
    {
        return match ($alert['kind']) {
            SystemAlertKind::HolidayCalendarMissing => __('No movable holiday is confirmed for the Ethiopian year :year.', ['year' => $alert['eth_year'] ?? '']),
            SystemAlertKind::ShutdownStillDeclared => __('A shutdown has been declared for :days days.', ['days' => $alert['days'] ?? '']),
            SystemAlertKind::DeliveryFailures => __(':failed of :tries citizen notices by :channel failed in the past hour.', ['failed' => $alert['failed'] ?? '', 'tries' => $alert['tries'] ?? '', 'channel' => $alert['channel'] ?? '']),
            SystemAlertKind::OtpBudgetSpent => __('All :tries phone codes for today were asked for; no more are sent until tomorrow.', ['tries' => $alert['tries'] ?? '']),
            SystemAlertKind::ExclusionDrift => __('The nightly check repaired the exclusions of :failed of :tries cases. The audit log lists them as case.exclusions_repaired.', ['failed' => $alert['failed'] ?? '', 'tries' => $alert['tries'] ?? '']),
            SystemAlertKind::ContactReadsCapped => __('The notice sender reached its limit of 600 citizen contacts in an hour and stopped until the hour has room. It read :tries contacts in the past 24 hours. The audit log lists each as contact.resolved.', ['tries' => $alert['tries'] ?? '']),
            SystemAlertKind::EvidenceQuotaNear => __('Citizens uploaded :tries files today, 90% of the day\'s quota. Past the quota, citizens cannot add files until midnight; their cases are not affected. The audit log lists each as evidence.uploaded.', ['tries' => $alert['tries'] ?? '']),
            SystemAlertKind::CaseViewsUnusual => __('Staff members over the line today: :tries. Each opened at least 50 cases, three times their usual day or more; the most by one person was :failed. The audit log lists each opening as case.viewed.', ['tries' => $alert['tries'] ?? '', 'failed' => $alert['failed'] ?? '']),
            SystemAlertKind::ReceiptGuessing => __('Receipts may be being guessed: in the 5 minutes from the time shown, :tries wrong PINs and :failed receipts that do not exist were tried, five times the usual or more. Each receipt locks after 5 wrong PINs; the hosting team can look at the traffic at the edge.', ['tries' => $alert['tries'] ?? '', 'failed' => $alert['failed'] ?? '']),
            SystemAlertKind::InvitationsNotDelivered => __('New staff accounts waiting for a fresh invitation: :tries. The e-mail with their invitation link could not be delivered in time. On Account requests, use Resend the invitation.', ['tries' => $alert['tries'] ?? '']),
        };
    }

    /** @return array<string, string> */
    public static function cadences(): array
    {
        return ['daily' => __('a daily count'), 'immediate' => __('at once, at most hourly')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mark_seen')
                ->label(__('Mark all as seen'))
                ->icon('heroicon-o-check')
                ->visible(fn (): bool => $this->centre()['unread'] > 0)
                ->action(function (): void {
                    app(MarkStaffNoticesSeen::class)->handle($this->user());
                    $this->centre = null;
                    // The bell and the menu count go to none at once (issue #1175).
                    $this->dispatch('refresh-topbar');
                    $this->dispatch('refresh-sidebar');
                    Notification::make()->success()->title(__('Marked as seen'))->send();
                }),
            // Not for a demo account (ADR-0048): a stranger could send alerts to anyone's number or mailbox.
            Action::make('alerts')
                ->visible(fn (): bool => ! DemoMode::session())
                ->label(__('Alerts outside the staff site'))
                ->icon('heroicon-o-device-phone-mobile')
                ->modalDescription(fn (): string => __('Now: :choice', ['choice' => $this->alertChoice()]).' '.__('An alert says only how many items wait, never a case reference or text.'))
                ->modalSubmitActionLabel(__('Save'))
                ->schema([
                    Radio::make('channel')->label(__('Send alerts'))->required()->default('off')->live()->options([
                        'off' => __('No, only in the staff site'),
                        'sms' => __('By text message'),
                        'email' => __('By email to my account address'),
                    ]),
                    Radio::make('cadence')->label(__('How often'))->default('daily')->options([
                        'daily' => __('A daily count in the morning'),
                        'immediate' => __('At once, at most once an hour'),
                    ])
                        ->required(fn (Get $get): bool => $get('channel') !== 'off')
                        ->visible(fn (Get $get): bool => $get('channel') !== 'off'),
                    Select::make('locale')->label(__('Language'))->options(DeskFilingPage::locales())
                        ->required(fn (Get $get): bool => $get('channel') !== 'off')
                        ->visible(fn (Get $get): bool => $get('channel') !== 'off'),
                    TextInput::make('phone')->label(__('Mobile number'))->tel()->maxLength(20)
                        ->helperText(__('An Ethiopian mobile number. Type it each time you save.'))
                        ->required(fn (Get $get): bool => $get('channel') === 'sms')
                        ->visible(fn (Get $get): bool => $get('channel') === 'sms'),
                ])
                ->action(function (array $data, Action $action): void {
                    ConsoleChange::run($action, fn (): bool => $this->setAlerts($data), [TransitionRefused::class]);
                }),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function setAlerts(array $data): bool
    {
        $channel = match ($data['channel'] ?? null) {
            'sms' => 'sms',
            'email' => 'email',
            default => null,
        };
        $cadence = match ($data['cadence'] ?? null) {
            'immediate' => 'immediate',
            default => 'daily',
        };
        $locale = $data['locale'] ?? null;
        $phone = $data['phone'] ?? null;

        app(SetStaffAlerts::class)->handle(
            $this->user(),
            $channel,
            $cadence,
            is_string($locale) ? $locale : null,
            $channel === 'sms' && is_string($phone) ? ContactAddress::normalise('sms', $phone) : null,
            StaffAddress::current(),
        );

        return true;
    }

    /**
     * Where an item leads: the case where it has one and the person may
     * open the case page, else the page that lists such items.
     */
    private function noticeUrl(StaffNoticeKind $kind, ?string $caseId, bool $cases): ?string
    {
        if ($caseId !== null) {
            return $cases ? CasePage::urlFor($caseId) : null;
        }

        return match ($kind) {
            StaffNoticeKind::TranslationWaiting => TranslationRequestsPage::canAccess() ? TranslationRequestsPage::getUrl() : null,
            StaffNoticeKind::ReportReady => ScheduledReportsPage::canAccess() ? ScheduledReportsPage::getUrl() : null,
            StaffNoticeKind::HelpWaiting => HelpRequestsPage::canAccess() ? HelpRequestsPage::getUrl() : null,
            default => null,
        };
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The notification centre is for a signed-in staff member.');
        }

        return $user;
    }
}
