<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Audit\CheckAuditChainNow;
use App\Actions\Audit\ShowAuditIntegrity;
use App\Domain\Audit\AuditLogRefused;
use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use UnitEnum;

/**
 * D17 audit integrity (staff-console-map.md §5; data-model.md §8; Q90;
 * issue #412), for an auditor or the DPO: the chain's last event, the
 * last check and what it found, the last anchor and the events since it,
 * and the year the partitions reach. "Check now" runs the nightly check
 * on demand and keeps the result with the person's name. Above the
 * sections, three tiles as the prototype's D17 (issue #1225).
 */
final class AuditIntegrity extends Page
{
    use AuditReviewersOnly;

    protected string $view = 'filament.admin.pages.audit-integrity';

    protected static ?string $slug = 'audit-integrity';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-link';

    public static function getNavigationLabel(): string
    {
        return __('Audit integrity');
    }

    public function getTitle(): string
    {
        return __('Audit integrity');
    }

    /**
     * @return array{last_event_id: int, last_check: ?array{id: int, checked_at: string, checked_by: ?string, up_to_event_id: int, sound: bool, problem: ?string, first_bad_id: ?int, anchor_problems: list<string>}, last_anchor: ?array{id: int, up_to_event_id: int, anchored_at: string}, events_since_anchor: int, partitioned_through: int}
     */
    public function status(): array
    {
        return app(ShowAuditIntegrity::class)->handle(StepUpCode::user());
    }

    /**
     * The three tiles of the prototype's D17: the chain's status after the
     * last check, when that check ran and who ran it, and the last anchor
     * with the events written since.
     *
     * @param  array{last_event_id: int, last_check: ?array{id: int, checked_at: string, checked_by: ?string, up_to_event_id: int, sound: bool, problem: ?string, first_bad_id: ?int, anchor_problems: list<string>}, last_anchor: ?array{id: int, up_to_event_id: int, anchored_at: string}, events_since_anchor: int, partitioned_through: int}  $status
     * @return list<array{label: string, value: string, note: string, tone: 'good'|'bad'|'none'}>
     */
    public static function tiles(array $status): array
    {
        $check = $status['last_check'];
        $anchor = $status['last_anchor'];

        return [
            [
                'label' => __('Chain status'),
                'value' => $check === null ? __('Not checked yet') : ($check['sound'] ? __('Sound') : __('Problem found')),
                'note' => $check === null
                    ? __(':count events written', ['count' => number_format($status['last_event_id'])])
                    : __('Up to event :id', ['id' => number_format($check['up_to_event_id'])]),
                'tone' => $check === null ? 'none' : ($check['sound'] ? 'good' : 'bad'),
            ],
            [
                'label' => __('Last check'),
                'value' => $check === null ? __('Never') : MyWorkPage::time($check['checked_at']),
                'note' => match (true) {
                    $check === null => __('The nightly check has not run yet.'),
                    $check['checked_by'] === null => __('The nightly check'),
                    default => __('Run with "Check now"'),
                },
                'tone' => 'none',
            ],
            [
                'label' => __('Last anchor'),
                'value' => $anchor === null ? __('None yet') : MyWorkPage::time($anchor['anchored_at']),
                'note' => trans_choice(':count event since|:count events since', $status['events_since_anchor'], ['count' => number_format($status['events_since_anchor'])]),
                'tone' => 'none',
            ],
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkNow')
                ->label(__('Check now'))
                ->icon('heroicon-o-shield-check')
                ->requiresConfirmation()
                ->modalDescription(__('This checks every event and anchor. The result is kept with your name.'))
                ->action(function (): void {
                    try {
                        $result = app(CheckAuditChainNow::class)->handle(StepUpCode::user());
                    } catch (AuditLogRefused $e) {
                        Notification::make()->danger()->title(__('Not checked'))->body($e->getMessage())->send();

                        return;
                    }

                    if ($result->isSound()) {
                        Notification::make()->success()->title(__('The chain is sound'))
                            ->body(__(':events events and :anchors anchors checked.', ['events' => $result->checked, 'anchors' => $result->anchors]))
                            ->send();

                        return;
                    }

                    Notification::make()->danger()->persistent()->title(__('The check found a problem'))
                        ->body(implode(' ', array_filter([$result->problem, ...$result->anchorProblems])))
                        ->send();
                }),
        ];
    }
}
