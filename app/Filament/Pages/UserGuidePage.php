<?php

namespace App\Filament\Pages;

use App\Actions\Access\ListOwnRoles;
use App\Filament\Support\ConsoleHome;
use App\Models\StaffUser;
use App\Support\Guide\StaffGuide;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use LogicException;

/**
 * The user guide (issue #1248): how to do each job in the console, step by
 * step, with pictures of the real screens. In both consoles, open to every
 * member of staff who has signed in (PageAccessRulesTest), like the home
 * page: the guide holds no case data, only how the screens work.
 *
 * The contents page puts "Getting started" first, then a chapter for each
 * role the person holds, then every other chapter, so anyone can read how
 * a colleague's part of the work goes. A chapter opens on its own page
 * (?chapter=…), with the one before and after it at the foot.
 *
 * The text is in StaffGuide; the pictures are in public/img/guide/staff,
 * taken from staging with the demo roles and made-up cases
 * (scripts/guide/README.md).
 *
 * @phpstan-import-type Chapter from StaffGuide
 */
final class UserGuidePage extends Page
{
    protected string $view = 'filament.pages.user-guide';

    protected static ?string $slug = 'guide';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?int $navigationSort = -1;

    /**
     * The chapter shown; null for the contents. Read from the address once,
     * when the page opens, and locked (issue #1050): a chapter link is a
     * new page, so the browser never changes it in place.
     */
    #[Locked]
    public ?string $chapter = null;

    /** @var ?list<string> */
    private ?array $held = null;

    public function mount(): void
    {
        $chapter = request()->query('chapter');
        $this->chapter = is_string($chapter) && $chapter !== '' ? mb_substr($chapter, 0, 64) : null;
    }

    public static function getNavigationLabel(): string
    {
        return __('User guide');
    }

    public function getTitle(): string
    {
        $chapter = $this->current();

        return $chapter === null ? __('User guide') : $chapter['title'];
    }

    public function getSubheading(): string
    {
        $chapter = $this->current();

        return $chapter === null
            ? __('How to do each job in the console, step by step. Your own roles come first.')
            : __('User guide').' · '.$chapter['group'];
    }

    /** @return list<string> the role keys the person holds in force, each once */
    public function held(): array
    {
        return $this->held ??= array_values(array_unique(array_map(
            fn (array $row): string => $row['role'],
            app(ListOwnRoles::class)->handle($this->user()),
        )));
    }

    /** @return list<string> the person's roles in words */
    public function heldNames(): array
    {
        return ConsoleHome::roles($this->held());
    }

    /**
     * The contents: "Getting started", the person's own chapters, then the
     * others by group.
     *
     * @return array{start: Chapter, mine: list<Chapter>, others: array<string, list<Chapter>>}
     */
    public function contents(): array
    {
        return StaffGuide::contents($this->held());
    }

    /** @return ?Chapter the chapter asked for, or null for the contents */
    public function current(): ?array
    {
        return $this->chapter === null ? null : StaffGuide::chapter($this->chapter);
    }

    /** @return array{previous: ?Chapter, next: ?Chapter} the chapters before and after the one shown, in contents order */
    public function neighbours(): array
    {
        $order = StaffGuide::order($this->held());
        $at = array_search($this->chapter, array_column($order, 'key'), true);
        if ($at === false) {
            return ['previous' => null, 'next' => null];
        }

        return ['previous' => $order[$at - 1] ?? null, 'next' => $order[$at + 1] ?? null];
    }

    /** The address of a chapter, in the console the person is in. */
    public static function chapterUrl(string $key): string
    {
        return self::getUrl(['chapter' => $key]);
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The user guide needs a signed-in member of staff.');
        }

        return $user;
    }
}
