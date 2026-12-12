<?php

namespace App\Filament\Pages;

use App\Actions\Access\CaseRoleAccess;
use App\Actions\Cases\ListCaseClocks;
use App\Actions\Cases\ShowCaseOverview;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;
use LogicException;

/**
 * C05 the case workspace, part a: the Overview tab (staff-console-map.md
 * §2; issue #458), over ShowCaseOverview and ListCaseClocks (#396, Q157).
 * The internal state beside the public stage, how the case was filed, who
 * has it, the flags to see first, and its SLA clocks, in Addis Ababa time.
 * The database decides who sees the case: one the person cannot see, is
 * excluded from, or that does not exist is a 404 that says nothing about
 * it. No filer, description or map point. Actions and the other tabs come
 * later.
 */
final class CasePage extends Page
{
    protected string $view = 'filament.pages.case';

    protected static ?string $slug = 'case';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $case = '';

    /** @var ?array<string, mixed> read once per request */
    private ?array $overview = null;

    /** @var ?list<array<string, mixed>> read once per request */
    private ?array $clocks = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && app(CaseRoleAccess::class)->actsAs($user, QueuesPage::ROLES);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/cases/{case}';
    }

    /** The case page's address. */
    public static function urlFor(string $caseId): string
    {
        return self::getUrl(['case' => $caseId]);
    }

    public function mount(string $case): void
    {
        $this->case = $case;
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $case) !== 1) {
            abort(404);
        }
        $this->overview();
    }

    public function getTitle(): string
    {
        return __('Case :reference', ['reference' => $this->overview()['reference']]);
    }

    /**
     * The overview, in words, ready to show.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        if ($this->overview !== null) {
            return $this->overview;
        }

        try {
            $case = app(ShowCaseOverview::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->overview = [
            'reference' => $case['reference'],
            'state' => MyWorkPage::state($case['state']),
            'public_stage' => MyWorkPage::state($case['public_stage']),
            'since' => MyWorkPage::time($case['state_changed_at']),
            'closure_reason' => $case['closure_reason'] === null ? null : MyWorkPage::state($case['closure_reason']),
            'merged_into' => $case['primary_case_id'],
            'channel' => $case['channel'] === null ? null : MyWorkPage::state($case['channel']),
            'filed_by' => MyWorkPage::state($case['filed_by']),
            'identity_mode' => $case['identity_mode'] === null ? null : MyWorkPage::state($case['identity_mode']),
            'locale' => $case['locale'],
            'filed_at' => MyWorkPage::time($case['created_at']),
            'lead_office' => $case['lead_office_name'],
            'officer' => $case['officer_name'],
            'accepted_at' => $case['accepted_at'] === null ? null : MyWorkPage::time($case['accepted_at']),
            'health' => $case['sla_health'] === null ? null : (MyWorkPage::healths()[$case['sla_health']] ?? $case['sla_health']),
            'health_key' => $case['sla_health'],
            'urgent' => $case['is_urgent'],
            'level' => 'L'.$case['escalation_level'],
            'sensitivity' => MyWorkPage::state($case['sensitivity']),
            'transfers' => $case['transfer_count'],
            'appeals' => $case['appeal_count'],
            'consent_missing' => $case['consent_missing'],
            'duplicate_suspected' => $case['duplicate_suspected'],
        ];
    }

    /**
     * The case's SLA clocks, oldest first, ready to show.
     *
     * @return list<array<string, mixed>>
     */
    public function clocks(): array
    {
        if ($this->clocks !== null) {
            return $this->clocks;
        }

        try {
            $clocks = app(ListCaseClocks::class)->handle($this->user(), $this->case);
        } catch (CaseNotFound) {
            abort(404);
        }

        return $this->clocks = array_map(fn (array $clock): array => [
            'kind' => MyWorkPage::clocks()[$clock['kind']] ?? $clock['kind'],
            'started' => MyWorkPage::time($clock['started_at']),
            'first_due' => MyWorkPage::time($clock['original_due_at']),
            'due' => MyWorkPage::time($clock['due_at']),
            'extension_days' => $clock['extension_days'],
            'used' => $clock['used_pct'] === null ? null : MyWorkPage::share((float) $clock['used_pct']),
            'status' => self::status($clock['paused'], $clock['stopped_at'] !== null, $clock['met_original']),
        ], $clocks);
    }

    /** Whether a clock runs, is paused, or stopped and met its first due time or not. */
    public static function status(bool $paused, bool $stopped, ?bool $metOriginal): string
    {
        return match (true) {
            $stopped && $metOriginal === true => __('Stopped, on time'),
            $stopped && $metOriginal === false => __('Stopped, late'),
            $stopped => __('Stopped'),
            $paused => __('Paused'),
            default => __('Running'),
        };
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('A case is for a signed-in staff member.');
        }

        return $user;
    }
}
