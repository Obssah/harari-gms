<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ListCaseCategories;
use App\Actions\Cases\ShowMyWork;
use App\Domain\Cases\CaseQueue;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use LogicException;
use UnitEnum;

/**
 * C02 My work (staff-console-map.md §2; issue #452), over ShowMyWork
 * (#303, Q112): the signed-in person's running deadlines with how much of
 * each is used and its health, the interim replies due, a count for each
 * queue tab they may open, and the cases escalated to them. Everything is
 * read in the person's RLS context, so a case they cannot see, or are
 * excluded from, never appears. Times are in Addis Ababa. Read once per
 * request. Each case reference opens the case (C05, #458).
 *
 * As the prototype's C02 (issue #1205): each row has its case's category
 * (ListCaseCategories, in the same RLS context), and the due and since
 * times read in both calendars (i18n.md §6.1), the leading one first.
 */
final class MyWorkPage extends Page
{
    /** The roles C02 is for (staff-console-map.md §2), as cases.my_work_clocks() checks. */
    public const ROLES = ['case_officer', 'independent_queue_handler', 'triage_officer', 'supervisor', 'office_head'];

    protected string $view = 'filament.pages.my-work';

    protected static ?string $slug = 'my-work';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-briefcase';

    protected static ?int $navigationSort = -1;

    /**
     * @var ?array{clocks: list<array<string, mixed>>, interim: list<array<string, mixed>>, queues: list<array{key: string, label: string, count: int}>, escalations: list<array<string, mixed>>}
     */
    private ?array $work = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('My work');
    }

    public function getTitle(): string
    {
        return __('My work');
    }

    /**
     * The page's four parts, ready to show.
     *
     * @return array{clocks: list<array<string, mixed>>, interim: list<array<string, mixed>>, queues: list<array{key: string, label: string, count: int}>, escalations: list<array<string, mixed>>}
     */
    public function work(): array
    {
        if ($this->work !== null) {
            return $this->work;
        }

        $work = app(ShowMyWork::class)->handle($this->user());
        $categories = app(ListCaseCategories::class)->handle($this->user(), [
            ...array_column($work['clocks'], 'case_id'),
            ...array_column($work['interim_replies_due'], 'case_id'),
            ...array_column($work['escalations'], 'id'),
        ]);
        $category = fn (string $caseId): string => $categories[$caseId] ?? __('Not chosen yet');
        $clock = fn (array $row): array => [
            'case_id' => $row['case_id'],
            'reference' => $row['reference'],
            'url' => CasePage::urlFor($row['case_id']),
            'category' => $category($row['case_id']),
            'state' => self::state($row['state']),
            'clock' => self::clocks()[$row['clock']] ?? $row['clock'],
            'due' => self::bothCalendars($row['due_at']),
            'due_at' => $row['due_at'],
            'used' => self::share($row['used_pct']),
            'health' => self::healths()[$row['health']] ?? $row['health'],
            'health_key' => $row['health'],
            'interim_reply_due' => $row['interim_reply_due'],
        ];

        $queues = [];
        foreach ($work['queues'] as $queue => $count) {
            $queues[] = ['key' => (string) $queue, 'label' => self::queues()[$queue] ?? $queue, 'count' => $count];
        }

        return $this->work = [
            'clocks' => array_map($clock, $work['clocks']),
            'interim' => array_map($clock, $work['interim_replies_due']),
            'queues' => $queues,
            'escalations' => array_map(fn (array $row): array => [
                'case_id' => $row['id'],
                'reference' => $row['reference'],
                'url' => CasePage::urlFor($row['id']),
                'category' => $category($row['id']),
                'state' => self::state($row['state']),
                'level' => 'L'.$row['escalation_level'],
                'since' => self::bothCalendars($row['since']),
                'since_at' => $row['since'],
            ], $work['escalations']),
        ];
    }

    /** A time from the database, in Addis Ababa, to the minute. */
    public static function time(string $value): string
    {
        return CarbonImmutable::parse($value)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
    }

    /**
     * A time from the database in both calendars, to the minute, in Addis
     * Ababa: "Tahsas 17, 2019 EC (26 Dec 2026), 08:14" (i18n.md §6.1).
     */
    public static function bothCalendars(string $value): string
    {
        return app(EthiopianCalendar::class)->format(CarbonImmutable::parse($value)->setTimezone(EthiopianCalendar::timezone()), withTime: true);
    }

    /** The share of a deadline used, to one decimal place: 50 is "50.0%". */
    public static function share(float $pct): string
    {
        return number_format($pct, 1).'%';
    }

    /** A case state key as words: "awaiting_citizen" is "Awaiting citizen". */
    public static function state(string $state): string
    {
        return ucfirst(str_replace('_', ' ', $state));
    }

    /** @return array<string, string> */
    public static function clocks(): array
    {
        return [
            'first_response' => __('First response'),
            'resolution' => __('Resolution'),
            'appeal' => __('Appeal'),
        ];
    }

    /** @return array<string, string> */
    public static function healths(): array
    {
        return [
            'on_track' => __('On track'),
            'at_risk' => __('At risk'),
            'breached' => __('Breached'),
        ];
    }

    /**
     * The queue tabs by name (staff-console-map.md §4).
     *
     * @return array<string, string>
     */
    public static function queues(): array
    {
        return [
            CaseQueue::Triage->value => __('Triage'),
            CaseQueue::MyCases->value => __('My cases'),
            CaseQueue::NotAccepted->value => __('Not accepted'),
            CaseQueue::AwaitingCitizen->value => __('Awaiting citizen'),
            CaseQueue::OnHoldReviewDue->value => __('On hold, review due'),
            CaseQueue::AtRiskOrBreached->value => __('At risk or breached'),
            CaseQueue::EscalatedToMe->value => __('Escalated to me'),
            CaseQueue::Approvals->value => __('Approvals'),
            CaseQueue::Appeals->value => __('Appeals'),
            CaseQueue::IndependentQueue->value => __('Independent queue'),
            CaseQueue::SuspectedSpam->value => __('Suspected spam'),
        ];
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('My work is for a signed-in staff member.');
        }

        return $user;
    }
}
