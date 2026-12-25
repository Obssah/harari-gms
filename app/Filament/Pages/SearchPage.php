<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\SearchCases;
use App\Domain\Cases\CaseState;
use App\Domain\Cases\SearchTimedOut;
use App\Events\RateLimitReached;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use UnitEnum;

/**
 * C04 Search (staff-console-map.md §2; issue #456), over SearchCases (#242,
 * ADR-0005, Q89): a case by its reference, or the cases whose description
 * holds the words typed, a part of a word or a near spelling, the best
 * first. The database decides what the person may find, so a case they
 * cannot see, or are excluded from, gives no hit. No case text is shown.
 * A hit opens the case (C05, #458).
 *
 * Each staff member has a number of searches a minute
 * (gms.rate_limits.staff_search_per_minute), and a search has its own
 * statement timeout (SearchCases); past either, the page runs or shows no
 * search and says why (threat model §8; issue #739; Q204).
 */
final class SearchPage extends Page implements HasTable
{
    use InteractsWithTable;

    /** A search is 2 to 200 characters (cases.search_cases). */
    public const MIN_LENGTH = 2;

    public const MAX_LENGTH = 200;

    protected string $view = 'filament.pages.search';

    protected static ?string $slug = 'search';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass';

    protected static ?int $navigationSort = 1;

    /** Why the last search showed nothing, when it was not run to the end; not Livewire state. */
    private ?string $stopped = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, QueuesPage::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Search');
    }

    public function getTitle(): string
    {
        return __('Search cases');
    }

    /**
     * The hits for $search, best first, keyed by case; none for a search
     * that is too short or too long, one past the person's searches a
     * minute, or one the database stopped.
     *
     * @return array<string, array<string, mixed>>
     */
    public function hits(?string $search, ?string $state): array
    {
        $this->stopped = null;
        $query = self::query($search);
        if ($query === null) {
            return [];
        }

        $user = $this->user();
        $key = self::rateKey($user);
        if (RateLimiter::tooManyAttempts($key, self::perMinute())) {
            $this->stopped = 'too_many';
            // The first refusal in a minute is an audit event (ASVS V16.3.3; Q233).
            event(new RateLimitReached('staff-search', staffId: $user->id, sourceIp: StaffAddress::current()));

            return [];
        }
        RateLimiter::hit($key, 60);

        try {
            $found = app(SearchCases::class)->handle($user, $query, $state, null, SearchCases::MAX_RESULTS);
        } catch (SearchTimedOut) {
            $this->stopped = 'timed_out';

            return [];
        }

        $hits = [];
        foreach ($found as $hit) {
            $hits[$hit['id']] = $hit;
        }

        return $hits;
    }

    /** Searches each staff member may run in a minute: at least 1. */
    public static function perMinute(): int
    {
        return max(1, (int) config('gms.rate_limits.staff_search_per_minute'));
    }

    /** The rate limiter's key for $user's searches. */
    public static function rateKey(StaffUser $user): string
    {
        return 'staff-search:'.$user->id;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters, ?string $search): array => $this->hits($search, self::state($filters)))
            ->searchable()
            ->searchPlaceholder(__('Reference, or words from the description'))
            ->paginated(false)
            ->filters([
                SelectFilter::make('state')->label(__('State'))->options(self::states()),
            ])
            ->columns([
                TextColumn::make('reference')->label(__('Case'))->fontFamily('mono'),
                TextColumn::make('matched')->label(__('Found by'))
                    ->formatStateUsing(fn (string $state): string => self::matches()[$state] ?? $state),
                TextColumn::make('state')->label(__('State'))
                    ->formatStateUsing(fn (string $state): string => MyWorkPage::state($state)),
                TextColumn::make('lead_office_name')->label(__('Lead office'))->placeholder(__('No lead office yet')),
                TextColumn::make('created_at')->label(__('Filed'))
                    ->dateTime('Y-m-d H:i', EthiopianCalendar::timezone()),
            ])
            ->recordUrl(fn (array $record): string => CasePage::urlFor($record['id']))
            ->emptyStateHeading(fn (): string => self::emptyHeading($this->getTableSearch(), $this->stopped));
    }

    /** The search as the database takes it, trimmed; null when too short or too long. */
    public static function query(?string $search): ?string
    {
        $query = trim($search ?? '');
        $length = mb_strlen($query);

        return $length >= self::MIN_LENGTH && $length <= self::MAX_LENGTH ? $query : null;
    }

    /** What the table says when it shows no case; $stopped is why a search did not run to the end. */
    public static function emptyHeading(?string $search, ?string $stopped = null): string
    {
        $length = mb_strlen(trim($search ?? ''));

        return match (true) {
            $length < self::MIN_LENGTH => __('Type a reference, or at least 2 characters of the description.'),
            $length > self::MAX_LENGTH => __('A search is at most 200 characters.'),
            $stopped === 'too_many' => __('You have searched many times this minute. Wait a moment, then search again.'),
            $stopped === 'timed_out' => __('This search took too long and was stopped. Add more words, or choose a state.'),
            default => __('No case you may see matches.'),
        };
    }

    /** @return array<string, string> */
    public static function states(): array
    {
        $states = [];
        foreach (CaseState::cases() as $state) {
            $states[$state->value] = MyWorkPage::state($state->value);
        }

        return $states;
    }

    /** @return array<string, string> */
    public static function matches(): array
    {
        return [
            'reference' => __('Reference'),
            'description' => __('Description'),
        ];
    }

    /**
     * The state chosen in the filter, when it is a state.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public static function state(?array $filters): ?string
    {
        $chosen = $filters['state'] ?? null;
        $chosen = is_array($chosen) ? ($chosen['value'] ?? null) : null;

        return is_string($chosen) && CaseState::tryFrom($chosen) !== null ? $chosen : null;
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('Case search is for a signed-in staff member.');
        }

        return $user;
    }
}
