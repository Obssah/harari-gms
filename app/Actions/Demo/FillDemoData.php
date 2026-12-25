<?php

namespace App\Actions\Demo;

use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Config\CreateCategory;
use App\Actions\Config\ListCategories;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Intake\DeskOffices;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Access\DemoDataRefused;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryKeyTaken;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Demo data on a staging installation (gms:demo-data; ADR-0048; issue
 * #1165), so that a visitor who uses the demo sign-in finds queues, cases
 * in many states, notes, messages, tasks and numbers. Everything is done
 * as the demo accounts, through the actions the staff pages use, so every
 * rule of the database and every audit event applies:
 *
 * - the demo content owner adds the demo categories that are missing,
 *   each routed to its synthetic office where the directory has one;
 * - the demo case staff work the test cases (DemoCaseWork);
 * - on request, the demo intake clerk files new test grievances at the
 *   desk, which stay new;
 * - the case facts behind the dashboards are rebuilt, where this
 *   database role may (the worker's may; the staff site's may not).
 *
 * Staging, local or testing only, with the staff site's settings, once
 * gms:demo-staff has made the demo accounts. Safe to run again.
 *
 * @phpstan-import-type CaseWork from DemoCaseWork
 */
final class FillDemoData
{
    /** The demo accounts the demo data needs (DemoMode::roster). */
    public const ACCOUNTS = ['content-owner', 'triage-officer', 'case-officer-water', 'case-officer-land', 'supervisor-water', 'intake-clerk'];

    /**
     * The demo categories, top-level and offered to citizens: key => [English name, routing office code].
     *
     * @var array<string, array{0: string, 1: ?string}>
     */
    public const CATEGORIES = [
        'demo_water_supply' => ['Water supply', 'O-WATER'],
        'demo_land_permits' => ['Land and building permits', 'O-LAND'],
        'demo_health_services' => ['Health services', 'O-HEALTH'],
        'demo_roads' => ['Roads and transport', null],
        'demo_electricity' => ['Electricity', null],
        'demo_education' => ['Education', null],
        'demo_civil_registration' => ['Civil registration', null],
        'demo_other' => ['Other public services', 'O-PRES'],
    ];

    /** How many new test grievances --more files when no number is given. */
    public const MORE = 5;

    public const MORE_MAX = 50;

    /** What the new test grievances say, in turn. Synthetic, marked (TEST). */
    private const GRIEVANCES = [
        '(TEST) Synthetic demo grievance: the water in our kebele has been off for four days, and nobody at the bureau answers the phone.',
        '(TEST) Synthetic demo grievance: I applied for a building permit three months ago and have heard nothing since.',
        '(TEST) Synthetic demo grievance: the health centre sent me away twice without seeing me.',
        '(TEST) Synthetic demo grievance: the road to the market has been closed for repairs for weeks, and no work is being done.',
        '(TEST) Synthetic demo grievance: I paid for a birth certificate and was told to come back next month.',
    ];

    public function __construct(
        private readonly ListCategories $listCategories,
        private readonly CreateCategory $createCategory,
        private readonly OrgDirectory $directory,
        private readonly DemoCaseWork $work,
        private readonly DeskOffices $desks,
        private readonly RegisterAssistedCase $register,
        private readonly RefreshCaseFacts $facts,
    ) {}

    /**
     * Adds the demo data.
     *
     * @param  int  $more  how many new test grievances the demo intake clerk files at the desk, after the case work
     * @return array{categories: list<array{key: string, name: string, office: ?string, outcome: 'made'|'kept'}>, cases: list<CaseWork>, filed: list<string>, filing_stopped: ?string, facts: ?int}
     *
     * @throws DemoDataRefused
     */
    public function handle(int $more = 0): array
    {
        $accounts = $this->ready();
        if ($more < 0 || $more > self::MORE_MAX) {
            throw new DemoDataRefused('--more files 1 to '.self::MORE_MAX.' grievances.');
        }

        $offices = $this->offices($accounts['content-owner']);
        [$categories, $ids] = $this->categories($accounts['content-owner'], $offices);
        $cases = $this->work->handle($accounts, $ids, $offices);
        [$filed, $stopped] = $more === 0 ? [[], null] : $this->file($accounts['intake-clerk'], $more);

        return [
            'categories' => $categories,
            'cases' => $cases,
            'filed' => $filed,
            'filing_stopped' => $stopped,
            'facts' => $this->refreshFacts(),
        ];
    }

    /**
     * The demo accounts the demo data needs, by demo key, once this
     * installation may hold demo data.
     *
     * @return array<string, StaffUser>
     *
     * @throws DemoDataRefused
     */
    public function ready(): array
    {
        if (! DemoMode::allowedHere()) {
            throw new DemoDataRefused('Demo data is for a staging installation only. This installation is '.app()->environment().'.');
        }
        if (Site::currentOrNull() !== Site::Staff) {
            throw new DemoDataRefused('Run the command with the staff site\'s settings (staff.env), as the staff pages run.');
        }

        $accounts = [];
        foreach (StaffUser::query()->whereIn('demo_key', self::ACCOUNTS)->where('status', 'active')->get() as $user) {
            $accounts[(string) $user->demo_key] = $user;
        }

        $missing = array_diff(self::ACCOUNTS, array_keys($accounts));
        if ($missing !== []) {
            throw new DemoDataRefused('These demo accounts are missing or disabled: '.implode(', ', $missing).'. To make them, run gms:demo-staff first, with the migrator\'s settings.');
        }

        return $accounts;
    }

    /**
     * Adds each demo category that is missing, as the demo content owner.
     *
     * @param  array<string, string>  $offices  office code => id
     * @return array{0: list<array{key: string, name: string, office: ?string, outcome: 'made'|'kept'}>, 1: array<string, string>} what was done, and every category's id by key
     *
     * @throws DemoDataRefused
     */
    private function categories(StaffUser $owner, array $offices): array
    {
        $have = array_column($this->listCategories->handle($owner), 'id', 'key');
        $done = [];
        $sort = 0;

        foreach (self::CATEGORIES as $key => [$name, $code]) {
            $sort += 10;
            $office = $code !== null && isset($offices[$code]) ? $code : null;
            $outcome = 'kept';

            if (! isset($have[$key])) {
                try {
                    $this->createCategory->handle($owner, $key, $name, null, $office === null ? null : $offices[$office], 'normal', $sort);
                    $outcome = 'made';
                } catch (CategoryKeyTaken) {
                    // Added meanwhile, by another run.
                } catch (CategoryChangeRefused|InvalidArgumentException $e) {
                    throw new DemoDataRefused("The demo category {$key} was refused: {$e->getMessage()}", previous: $e);
                }
            }

            $done[] = ['key' => $key, 'name' => $name, 'office' => $office, 'outcome' => $outcome];
        }

        return [$done, array_column($this->listCategories->handle($owner), 'id', 'key')];
    }

    /**
     * The directory's active offices.
     *
     * @return array<string, string> code => id
     */
    private function offices(StaffUser $user): array
    {
        return array_column(array_filter($this->directory->tree($user), fn (array $office): bool => $office['active']), 'id', 'code');
    }

    /**
     * Files new test grievances at the demo intake clerk's desk, as the
     * desk page does: on the assisted channel, in English, with no
     * category and no phone. The receipt goes nowhere and the PIN is
     * random, so nobody opens them on the citizen site.
     *
     * @return array{0: list<string>, 1: ?string} the references, and why filing stopped early
     */
    private function file(StaffUser $clerk, int $count): array
    {
        $desk = array_key_first($this->desks->for($clerk));
        if ($desk === null) {
            return [[], 'the demo intake clerk has no desk to file at'];
        }

        $filed = [];
        for ($i = 0; $i < $count; $i++) {
            $form = new Submission(
                channel: 'assisted',
                locale: 'en',
                description: self::GRIEVANCES[$i % count(self::GRIEVANCES)],
                descriptionLanguage: 'en',
                atDesk: true,
            );

            try {
                $filed[] = $this->register->handle($clerk, $form, self::pin(), $desk, true)->reference;
            } catch (InvalidArgumentException|TransitionRefused|TransitionNotAllowed|QueryException $e) {
                return [$filed, DemoCaseWork::why($e)];
            }
        }

        return [$filed, null];
    }

    /** A PIN nobody is told, for a receipt nobody keeps. */
    private static function pin(): string
    {
        do {
            $pin = Str::random(20);
        } while (! ReceiptPin::isAcceptable($pin));

        return $pin;
    }

    /**
     * Rebuilds the case facts behind the dashboards, as the worker does
     * each night; null where this database role may not (only the
     * worker's may). In a transaction of its own, or a savepoint inside an
     * open one, so a refusal undoes nothing else.
     */
    private function refreshFacts(): ?int
    {
        try {
            return DB::transaction(fn (): int => $this->facts->handle());
        } catch (QueryException) {
            return null;
        }
    }
}
