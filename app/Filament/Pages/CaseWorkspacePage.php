<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\FindCaseByReference;
use App\Actions\Cases\ListRecentCaseViews;
use App\Models\StaffUser;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use LogicException;
use UnitEnum;

/**
 * "Case workspace" in the staff menu, as in the Gate D prototype (C05;
 * console plan, package 4; issue #1177). The case page itself needs a case
 * in its address, so this page leads there: open a case by its number, or
 * one of the cases the person opened lately. It opens for the roles the
 * case page opens for. A number the person may not see is "not found",
 * exactly as one that does not exist (FindCaseByReference).
 */
final class CaseWorkspacePage extends Page
{
    protected string $view = 'filament.pages.case-workspace';

    protected static ?string $slug = 'case-workspace';

    /** The menu group, as in the Gate D prototype. */
    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    /** After Search, as in STAFF_NAV. */
    protected static ?int $navigationSort = 2;

    /** The case number typed; not a secret, and kept only while the page is open. */
    public string $reference = '';

    /** True after a number that found no case the person may open; set by the page only. */
    #[Locked]
    public bool $notFound = false;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, QueuesPage::ROLES);
    }

    public static function getNavigationLabel(): string
    {
        return __('Case workspace');
    }

    public function getTitle(): string
    {
        return __('Case workspace');
    }

    /** Opens the case with the number typed, or says none was found. */
    public function open(): void
    {
        $this->validate(['reference' => ['required', 'string', 'max:'.FindCaseByReference::MAX_LENGTH]], attributes: ['reference' => __('case number')]);

        $id = app(FindCaseByReference::class)->handle($this->user(), $this->reference);
        if ($id === null) {
            $this->notFound = true;

            return;
        }

        $this->notFound = false;
        $this->redirect(CasePage::urlFor($id));
    }

    /**
     * The cases the person opened lately, ready to show.
     *
     * @return list<array{reference: string, state: string, viewed_at: string, url: string}>
     */
    public function recent(): array
    {
        return array_map(fn (array $row): array => [
            'reference' => $row['reference'],
            'state' => MyWorkPage::state($row['state']),
            'viewed_at' => MyWorkPage::time($row['viewed_at']),
            'url' => CasePage::urlFor($row['id']),
        ], app(ListRecentCaseViews::class)->handle($this->user()));
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('The case workspace is for a signed-in staff member.');
        }

        return $user;
    }
}
