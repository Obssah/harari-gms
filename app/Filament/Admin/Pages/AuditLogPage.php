<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Audit\AuditLogLabels;
use App\Actions\Audit\ExportAuditLog;
use App\Actions\Audit\ListEventHashes;
use App\Actions\Audit\SearchAuditLog;
use App\Actions\Audit\ShowAuditIntegrity;
use App\Domain\Audit\AuditExportTooLarge;
use App\Domain\Audit\AuditLogRefused;
use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\StepUpCode;
use App\Support\Auth\DemoMode;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use JsonException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * C20 audit log (staff-console-map.md C20; domain-model.md §7 Auditor;
 * ADR-0023; Q88; issue #548), for an auditor or the DPO, over
 * SearchAuditLog and ExportAuditLog (#240). Events by who acted (staff
 * email), the case (reference), the action (exactly, or a prefix such as
 * "case") and days in Addis Ababa, newest first, 50 at a time. The
 * table's own policy decides which events show. Export takes a range of
 * at most 31 days and a step-up; the export is itself on the log.
 * Above the table, the last check of the chain as a badge; in it, each
 * event's chain hash, short (screen C20; issue #1220).
 */
final class AuditLogPage extends Page implements HasTable
{
    use AuditReviewersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    public const PAGE = 50;

    protected string $view = 'filament.admin.pages.audit-log';

    protected static ?string $slug = 'audit-log';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    /** The id the page reads before ("Older events"); null for the newest. */
    #[Locked]
    public ?int $before = null;

    /** The filters $before was taken under: other filters start from the newest again. */
    #[Locked]
    public ?string $beforeFilters = null;

    /** Why the filters found nothing, when they cannot be used as given. */
    #[Locked]
    public ?string $problem = null;

    public static function getNavigationLabel(): string
    {
        return __('Audit log');
    }

    public function getTitle(): string
    {
        return __('Audit log');
    }

    /**
     * The filters as SearchAuditLog takes them; a string when one of them
     * names nobody or nothing the person may see.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array{actor: ?string, case: ?string, action: ?string, from: ?CarbonImmutable, to: ?CarbonImmutable}|string
     */
    public function criteria(?array $filters): array|string
    {
        $find = is_array($filters['find'] ?? null) ? $filters['find'] : [];
        $text = fn (string $key): ?string => is_string($find[$key] ?? null) && trim($find[$key]) !== '' ? trim($find[$key]) : null;
        $labels = app(AuditLogLabels::class);

        $actor = null;
        // A demo session finds no one by email (ADR-0048): strangers use it.
        if (! DemoMode::session() && ($email = $text('actor')) !== null) {
            $actor = $labels->staffByEmail(StepUpCode::user(), $email);
            if ($actor === null) {
                return __('No staff account has the email :email.', ['email' => $email]);
            }
        }

        $case = null;
        if (($reference = $text('reference')) !== null) {
            $case = $labels->caseByReference(StepUpCode::user(), $reference);
            if ($case === null) {
                return __('No case you may see has the reference :reference.', ['reference' => $reference]);
            }
        }

        return [
            'actor' => $actor,
            'case' => $case,
            'action' => $text('action'),
            'from' => self::day($text('from')),
            'to' => self::day($text('to'))?->addDay(),
        ];
    }

    /**
     * The events on the page, ready to show, keyed by id.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array<int, array<string, mixed>>
     */
    public function events(?array $filters): array
    {
        $this->problem = null;
        $signature = json_encode($filters, JSON_THROW_ON_ERROR);
        if ($signature !== $this->beforeFilters) {
            $this->before = null;
            $this->beforeFilters = $signature;
        }

        $criteria = $this->criteria($filters);
        if (is_string($criteria)) {
            $this->problem = $criteria;

            return [];
        }

        try {
            $events = app(SearchAuditLog::class)->handle(
                StepUpCode::user(), $criteria['actor'], $criteria['case'], $criteria['action'],
                $criteria['from'], $criteria['to'], $this->before, self::PAGE,
            );
        } catch (InvalidArgumentException) {
            $this->problem = __('The range ends before it starts.');

            return [];
        } catch (AuditLogRefused $e) {
            $this->problem = $e->getMessage();

            return [];
        }

        $labels = app(AuditLogLabels::class);
        $names = $labels->staffNames(StepUpCode::user(), array_values(array_unique(array_filter(
            array_map(fn (array $e): ?string => $e['actor_kind'] === 'staff' ? $e['actor_ref'] : null, $events),
        ))));
        $references = $labels->caseReferences(StepUpCode::user(), array_values(array_unique(array_filter(array_column($events, 'case_id')))));
        // Read as the person, so the hashes are of the events they may read (issue #1220).
        $hashes = app(ListEventHashes::class)->handle(StepUpCode::user(), array_column($events, 'id'));

        // A demo session (ADR-0048) sees no address, and names only demo accounts.
        $demo = DemoMode::session();
        if ($demo) {
            $names = array_intersect_key($names, array_flip(DemoMode::demoAccounts(array_keys($names))));
        }

        $rows = [];
        foreach ($events as $event) {
            $rows[$event['id']] = $event + [
                'when' => CarbonImmutable::parse($event['occurred_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i:s'),
                'who' => self::who($event, $names),
                'case' => $event['case_id'] === null ? null : ($references[$event['case_id']] ?? $event['case_id']),
                'details' => $event['data'] === [] ? null : json_encode($event['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'hash' => $hashes[$event['id']] ?? null,
                'short_hash' => self::shortHash($hashes[$event['id']] ?? null),
            ];
            if ($demo) {
                $rows[$event['id']]['source_ip'] = null;
            }
        }

        return $rows;
    }

    /**
     * The last check of the chain, for the badge above the table: sound,
     * a problem, or not checked yet; how many events it covered (the
     * events are numbered from 1 with no gap, so the last one it checked
     * is their count), when it ran, and the events written since that no
     * check has covered yet. Null when the database does not give the
     * status to this person.
     *
     * @return array{state: 'sound'|'problem'|'unchecked', entries: int, checked_at: ?string, newer: int}|null
     */
    public function chain(): ?array
    {
        try {
            $status = app(ShowAuditIntegrity::class)->handle(StepUpCode::user());
        } catch (AuditLogRefused|JsonException) {
            return null;
        }

        $check = $status['last_check'];
        if ($check === null) {
            return ['state' => 'unchecked', 'entries' => $status['last_event_id'], 'checked_at' => null, 'newer' => $status['last_event_id']];
        }

        return [
            'state' => $check['sound'] ? 'sound' : 'problem',
            'entries' => $check['up_to_event_id'],
            'checked_at' => CarbonImmutable::parse($check['checked_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i'),
            'newer' => max(0, $status['last_event_id'] - $check['up_to_event_id']),
        ];
    }

    /** The id of the oldest event on a full page, where "Older events" goes on from; null when the page is not full. */
    public function oldestOnPage(): ?int
    {
        $records = $this->getTableRecords();
        if (! $records instanceof Collection || $records->count() !== self::PAGE) {
            return null;
        }

        $oldest = $records->keys()->last();

        return is_int($oldest) ? $oldest : null;
    }

    /**
     * Who acted, in words.
     *
     * @param  array{actor_kind: string, actor_ref: ?string}  $event
     * @param  array<string, string>  $names
     */
    public static function who(array $event, array $names): string
    {
        return match ($event['actor_kind']) {
            'staff' => $names[(string) $event['actor_ref']] ?? __('A staff account'),
            'citizen' => __('A citizen'),
            default => __('The system'),
        };
    }

    /** A chain hash, short as the case's audit trail shows it: its first and last four hex digits (C05g, C20). */
    public static function shortHash(?string $hash): ?string
    {
        return $hash === null || strlen($hash) < 8 ? $hash : substr($hash, 0, 4).'…'.substr($hash, -4);
    }

    /** The start of $date, a Y-m-d day, in Addis Ababa; null when it is not a day. */
    private static function day(?string $date): ?CarbonImmutable
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $date.' 00:00:00', EthiopianCalendar::timezone()) ?: null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters): array => $this->events($filters))
            ->paginated(false)
            ->filters([
                Filter::make('find')
                    ->schema([
                        TextInput::make('actor')->label(__('Who acted (staff email)'))->email()->maxLength(254)
                            ->hidden(fn (): bool => DemoMode::session()),
                        TextInput::make('reference')->label(__('Case reference'))->maxLength(20),
                        TextInput::make('action')->label(__('Action, or the start of one'))->maxLength(100)->placeholder('case'),
                        DatePicker::make('from')->label(__('From (day)')),
                        DatePicker::make('to')->label(__('To (day, included)')),
                    ]),
            ])
            ->columns([
                TextColumn::make('when')->label(__('When')),
                TextColumn::make('who')->label(__('Who'))
                    ->description(fn (array $record): ?string => is_string($record['actor_role'] ?? null) ? $record['actor_role'] : null),
                TextColumn::make('action')->label(__('Action'))->fontFamily('mono'),
                TextColumn::make('case')->label(__('Case'))->fontFamily('mono')->placeholder('—'),
                TextColumn::make('subject')->label(__('Subject'))->wrap()->placeholder('—'),
                TextColumn::make('details')->label(__('Details'))->fontFamily('mono')->wrap()->placeholder('—'),
                TextColumn::make('source_ip')->label(__('Address'))->placeholder('—')
                    ->hidden(fn (): bool => DemoMode::session()),
                TextColumn::make('short_hash')->label(__('Hash'))->fontFamily('mono')->placeholder('—')
                    ->tooltip(fn (array $record): ?string => is_string($record['hash'] ?? null) ? $record['hash'] : null),
            ])
            ->emptyStateHeading(fn (): string => $this->problem ?? __('No event matches.'));
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('older')
                ->label(__('Older events'))
                ->icon('heroicon-o-chevron-double-down')
                ->color('gray')
                ->visible(fn (): bool => $this->oldestOnPage() !== null)
                ->action(function (): void {
                    $this->before = $this->oldestOnPage();
                }),
            Action::make('newest')
                ->label(__('Newest events'))
                ->icon('heroicon-o-chevron-double-up')
                ->color('gray')
                ->visible(fn (): bool => $this->before !== null)
                ->action(function (): void {
                    $this->before = null;
                }),
            // Not in a demo session (ADR-0048): the export holds the addresses.
            Action::make('export')
                ->visible(fn (): bool => ! DemoMode::session())
                ->label(__('Export'))
                ->icon('heroicon-o-arrow-down-tray')
                ->modalDescription(__('A CSV of the events from the first day to the last, at most 31 days and 10 000 events, with the filters now set. The export is itself recorded in the audit log.'))
                ->schema([
                    DatePicker::make('from')->label(__('From (day)'))->required(),
                    DatePicker::make('to')->label(__('To (day, included)'))->required()->afterOrEqual('from'),
                    StepUpCode::field(),
                ])
                ->action(function (array $data, Action $action): ?StreamedResponse {
                    $criteria = $this->criteria($this->tableFilters);
                    $from = self::day(is_string($data['from'] ?? null) ? substr($data['from'], 0, 10) : null);
                    $to = self::day(is_string($data['to'] ?? null) ? substr($data['to'], 0, 10) : null)?->addDay();
                    if (is_string($criteria) || $from === null || $to === null) {
                        Notification::make()->danger()->title(__('Not exported'))->body(is_string($criteria) ? $criteria : __('Choose the days.'))->send();
                        $action->halt();

                        return null;
                    }

                    StepUpCode::grant($action, ExportAuditLog::STEP_UP_ACTION, null, $data);

                    try {
                        $csv = app(ExportAuditLog::class)->handle(StepUpCode::user(), $from, $to, $criteria['actor'], $criteria['case'], $criteria['action']);
                    } catch (AuditExportTooLarge|AuditLogRefused|JsonException $e) {
                        Notification::make()->danger()->title(__('Not exported'))->body($e->getMessage())->send();
                        $action->halt();

                        return null;
                    } catch (InvalidArgumentException) {
                        Notification::make()->danger()->title(__('Not exported'))->body(__('An export covers at most 31 days.'))->send();
                        $action->halt();

                        return null;
                    }

                    return response()->streamDownload(function () use ($csv): void {
                        echo $csv;
                    }, 'audit-'.$from->format('Ymd').'-'.$to->subDay()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }
}
