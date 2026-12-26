<?php

namespace App\Filament\Admin\Pages;

use App\Actions\Access\ListLeavers;
use App\Filament\Admin\Pages\Concerns\AdministratorsOnly;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Support\StepUpCode;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * D12, joiners and leavers (staff-console-map.md D12; Q109; issue #1233),
 * for an administrator, read only: who joined (approved account requests
 * and what became of their invitation), whose roles changed (roles granted
 * through an approved request, roles ended for people still active) and
 * who left (disabled accounts; their roles and sessions ended with it).
 * The actions stay on Account requests, Role requests and Users & roles.
 * No case appears here: a leaver's open cases are handed on by a
 * supervisor in the staff console.
 */
final class JoinersLeaversPage extends Page
{
    use AdministratorsOnly;

    protected string $view = 'filament.admin.pages.joiners-leavers';

    protected static ?string $slug = 'joiners-leavers';

    /** The menu group, as in the Gate D prototype (issue #1155). */
    protected static string|UnitEnum|null $navigationGroup = 'Organisation';

    // Its place in the menu: the order of AdminHome::groups() (issue #1172).
    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function getNavigationLabel(): string
    {
        return __('Joiners & leavers');
    }

    public function getTitle(): string
    {
        return __('Joiners & leavers');
    }

    /**
     * The three lists, newest first.
     *
     * @return array{joiners: list<array{name: string, at: string, by: string, state: string, color: string}>, roles: list<array{name: string, change: string, at: string, color: string}>, leavers: list<array{name: string, at: string}>}
     */
    public function changes(): array
    {
        $joiners = [];
        foreach (app(AccountRequestsPage::class)->rows() as $request) {
            if ($request['decision'] !== 'approved' || $request['decided_at'] === null) {
                continue;
            }
            [$state, $color] = self::invitation($request['invitation']);
            $joiners[] = ['name' => $request['name'], 'at' => MyWorkPage::time($request['decided_at']), 'by' => (string) $request['decided_by_name'], 'state' => $state, 'color' => $color, 'sort' => $request['decided_at']];
        }

        $roles = [];
        foreach (app(RoleRequestsPage::class)->rows() as $request) {
            if ($request['decision'] === 'approved' && $request['decided_at'] !== null) {
                $roles[] = ['name' => $request['staff_name'], 'change' => __('Granted :role · :scope', ['role' => $request['role'], 'scope' => $request['scope']]), 'at' => MyWorkPage::time($request['decided_at']), 'color' => 'success', 'sort' => $request['decided_at']];
            }
        }
        $list = app(ListLeavers::class)->handle(StepUpCode::user());
        $accounts = app(StaffAccountsPage::class);
        foreach ($list['ended_roles'] as $role) {
            $roles[] = ['name' => $role['name'], 'change' => __('Ended :role · :scope', ['role' => $role['role'], 'scope' => $accounts->scope($role['scope_kind'], $role['scope_id'], $role['scope_locale'])]), 'at' => MyWorkPage::time($role['ended_at']), 'color' => 'gray', 'sort' => $role['ended_at']];
        }

        $newest = fn (array $a, array $b): int => strcmp($b['sort'], $a['sort']);
        usort($joiners, $newest);
        usort($roles, $newest);

        return [
            'joiners' => array_map(fn (array $j): array => ['name' => $j['name'], 'at' => $j['at'], 'by' => $j['by'], 'state' => $j['state'], 'color' => $j['color']], $joiners),
            'roles' => array_map(fn (array $r): array => ['name' => $r['name'], 'change' => $r['change'], 'at' => $r['at'], 'color' => $r['color']], $roles),
            'leavers' => array_map(fn (array $l): array => ['name' => $l['name'], 'at' => MyWorkPage::time($l['disabled_at'])], $list['leavers']),
        ];
    }

    /**
     * An invitation's state in words and its badge colour, as Account
     * requests shows it; "Joined" once it was used.
     *
     * @return array{0: string, 1: string}
     */
    public static function invitation(?string $state): array
    {
        return match ($state) {
            'used' => [__('Joined'), 'success'],
            'sent' => [__('Invited, not joined yet'), 'gray'],
            'waiting' => [__('Invitation waiting to be sent'), 'gray'],
            'expired' => [__('Invitation expired'), 'danger'],
            'given_up' => [__('Invitation not delivered'), 'danger'],
            default => [__('No invitation'), 'gray'],
        };
    }
}
