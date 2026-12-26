<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Audit\DeletionCertificates;
use App\Filament\Admin\Pages\Concerns\AuditReviewersOnly;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * C21, the deletion certificates (staff-console-map.md §4 "RetentionRuns";
 * data-model.md §9; Q173; issue #564), over DeletionCertificates (#84).
 * The auditor and the DPO read every certificate the retention run wrote
 * when it reduced a case to a tombstone: counts only, with its hash, which
 * the database checks again on every read. A certificate downloads as the
 * exact text that was hashed and its hash, for anyone to check.
 */
final class DeletionCertificatesPage extends Page implements HasTable
{
    use AuditReviewersOnly;
    use FreshTableRows;
    use InteractsWithTable;

    protected string $view = 'filament.admin.pages.deletion-certificates';

    protected static ?string $slug = 'deletion-certificates';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Assurance';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    public static function getNavigationLabel(): string
    {
        return __('Deletion certificates');
    }

    public function getTitle(): string
    {
        return __('Deletion certificates');
    }

    /** @return array<string, string> item => what was deleted */
    public static function items(): array
    {
        return [
            'vault_entries' => __('Identity vault entries'),
            'vault_contacts' => __('Contact details'),
            'unseal_requests' => __('Unseal requests'),
            'evidence_shredded' => __('Evidence files shredded'),
            'answers' => __('Questionnaire answers'),
            'receipts' => __('Receipts'),
            'rating_comments' => __('Rating comments'),
            'appeal_texts' => __('Appeal texts'),
        ];
    }

    /**
     * Every certificate, newest first, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(DeletionCertificates::class)->list($this->user()) as $certificate) {
            $deleted = [];
            foreach (self::items() as $item => $label) {
                if (($certificate['items'][$item] ?? 0) > 0) {
                    $deleted[] = $label.': '.$certificate['items'][$item];
                }
            }

            $rows[$certificate['id']] = $certificate + [
                'closed' => CarbonImmutable::parse($certificate['closed_month'])->format('Y-m'),
                'deleted' => CarbonImmutable::parse($certificate['deleted_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i'),
                'what' => $deleted === [] ? __('Only the case\'s own details') : implode(', ', $deleted),
                'check' => $certificate['intact'] ? __('Matches') : __('Does not match: the certificate was changed'),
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
                TextColumn::make('case_reference')->label(__('Case')),
                TextColumn::make('retention_class')->label(__('Retention class')),
                TextColumn::make('closed')->label(__('Closed in')),
                TextColumn::make('deleted')->label(__('Reduced to a tombstone')),
                TextColumn::make('what')->label(__('What was deleted'))->wrap(),
                TextColumn::make('hash')->label(__('SHA-256'))->fontFamily('mono')->wrap(),
                TextColumn::make('check')->label(__('Hash check'))
                    ->color(fn (array $record): string => $record['intact'] === true ? 'success' : 'danger'),
            ])
            ->recordActions([
                Action::make('download')
                    ->label(__('Download'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn (array $record): StreamedResponse => $this->download((string) $record['id'])),
            ])
            ->emptyStateHeading(__('No case has been deleted yet.'));
    }

    /** The certificate $id as text: the hashed text, then its SHA-256. */
    private function download(string $id): StreamedResponse
    {
        $certificate = $this->rows()[$id] ?? throw new LogicException('No such deletion certificate.');
        $text = $certificate['canonical']."\n".'SHA-256: '.$certificate['hash']."\n";

        return response()->streamDownload(function () use ($text): void {
            echo $text;
        }, 'deletion-certificate-'.$certificate['case_reference'].'.txt', ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('Deletion certificates need a signed-in staff member.');
        }

        return $user;
    }
}
