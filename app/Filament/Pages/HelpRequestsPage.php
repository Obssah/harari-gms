<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\OfficeHelp;
use App\Domain\Cases\HelpRequestNotFound;
use App\Domain\Cases\HelpRequestRefused;
use App\Filament\Admin\Pages\Concerns\FreshTableRows;
use App\Filament\Support\ConsoleChange;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use LogicException;
use UnitEnum;

/**
 * Help requests to the person's offices (FM-042; issue #528; Q132), over
 * OfficeHelp::inbox (#344). The office asked reads the question, the
 * office that asked and the due day, never the case. Staff who handle
 * cases there answer an open request; a supervisor or office head there
 * declines it with a reason.
 */
final class HelpRequestsPage extends Page implements HasTable
{
    use FreshTableRows;
    use InteractsWithTable;

    /** Who opens the page and answers (cases.answer_help_request). */
    public const ROLES = ['case_officer', 'supervisor', 'office_head'];

    /** Who declines (cases.decline_help_request). */
    public const DECLINERS = ['supervisor', 'office_head'];

    public const REFUSALS = [HelpRequestRefused::class, HelpRequestNotFound::class];

    protected string $view = 'filament.pages.help-requests';

    protected static ?string $slug = 'help-requests';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, self::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Help requests');
    }

    public function getTitle(): string
    {
        return __('Help requests');
    }

    /**
     * The requests to the person's offices, keyed by id, ready to show.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (app(OfficeHelp::class)->inbox($this->user()) as $request) {
            $rows[$request['id']] = $request + [
                'question_text' => $request['question'] ?? __('Text removed with the case\'s'),
                'from_text' => __('From :office, :at', ['office' => $request['from_office_name'], 'at' => MyWorkPage::time($request['asked_at'])]),
                'status_text' => self::status($request['status'], $request['overdue']),
            ];
        }

        return $rows;
    }

    /** A request's status as staff read it. */
    public static function status(string $status, bool $overdue): string
    {
        return match (true) {
            $status === 'open' && $overdue => __('Overdue'),
            $status === 'open' => __('Open'),
            $status === 'answered' => __('Answered'),
            $status === 'declined' => __('Declined'),
            default => __('Withdrawn'),
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No other office has asked your offices for help'))
            ->columns([
                TextColumn::make('question_text')->label(__('Question'))->wrap()
                    ->description(fn (array $record): string => is_string($record['from_text'] ?? null) ? $record['from_text'] : ''),
                TextColumn::make('to_office_name')->label(__('Asked of')),
                TextColumn::make('due_on')->label(__('Due on')),
                TextColumn::make('status_text')->label(__('Status')),
                TextColumn::make('reply')->label(__('Reply'))->wrap(),
            ])
            ->recordActions([
                Action::make('answer')
                    ->label(__('Answer'))
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->visible(fn (array $record): bool => ($record['status'] ?? null) === 'open')
                    ->modalDescription(__('The office that asked reads your answer on the case. Answering is final.'))
                    ->schema([
                        Textarea::make('answer')->label(__('Answer'))->required()->minLength(3)->maxLength(2000)->rows(4),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        app(OfficeHelp::class)->answer($this->user(), self::text($record, 'id'), self::text($data, 'answer'), StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
                Action::make('decline')
                    ->label(__('Decline'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (array $record): bool => ($record['status'] ?? null) === 'open' && $this->declines())
                    ->modalDescription(__('A supervisor or office head of the office asked declines a request, with a reason the office that asked reads. Declining is final.'))
                    ->schema([
                        Textarea::make('reason')->label(__('Reason'))->required()->minLength(3)->maxLength(2000)->rows(4),
                    ])
                    ->action(fn (array $data, array $record, Action $action) => ConsoleChange::run($action, function () use ($data, $record): bool {
                        app(OfficeHelp::class)->decline($this->user(), self::text($record, 'id'), self::text($data, 'reason'), StaffAddress::current());

                        return true;
                    }, self::REFUSALS)),
            ]);
    }

    /** Whether the person is a supervisor or office head in force. */
    private function declines(): bool
    {
        return app(CaseRoleAccess::class)->actsAs($this->user(), self::DECLINERS);
    }

    /** @param  array<string, mixed>  $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();
        if (! $user instanceof StaffUser) {
            throw new LogicException('The help requests page needs a signed-in staff user.');
        }

        return $user;
    }
}
