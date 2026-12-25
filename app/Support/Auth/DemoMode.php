<?php

namespace App\Support\Auth;

use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * Demo staff on a staging installation (ADR-0048): one synthetic account
 * per staff role, and a button per account on the staff sign-in page that
 * signs in without a password or a code.
 *
 * Three locks keep it off the real system:
 * - the installation is staging, local or testing, never production
 *   (allowedHere);
 * - the staff site's settings switch the buttons on (GMS_DEMO_SIGN_IN;
 *   enabled);
 * - a button signs in only an account the database marks as a demo
 *   account (access.staff_users.demo_key), and the database never gives a
 *   demo account the role administrator.
 *
 * A demo account is shared by whoever opens the page, so a demo session
 * leaves no address in the audit log, cannot change the account's
 * password, authenticator, alerts or sessions, and every page says it is
 * a demo (session).
 */
final class DemoMode
{
    /** The installations that may hold demo staff. */
    public const ENVIRONMENTS = ['staging', 'local', 'testing'];

    /** The demo address's domain: no mail server delivers to .invalid (RFC 2606). */
    public const EMAIL_DOMAIN = 'demo.gms.invalid';

    /** Demo staff may exist here: never on a production installation. */
    public static function allowedHere(): bool
    {
        return ! app()->isProduction() && app()->environment(self::ENVIRONMENTS);
    }

    /** The sign-in page offers the demo buttons, and demo sessions may go on. */
    public static function enabled(): bool
    {
        return self::allowedHere() && config('gms.demo_sign_in') === true;
    }

    public static function isDemo(mixed $user): bool
    {
        return $user instanceof StaffUser && $user->demo_key !== null;
    }

    /** The signed-in person is a demo account. */
    public static function session(): bool
    {
        return self::isDemo(Filament::auth()->user());
    }

    /** The demo account's name in a demo session; null otherwise. */
    public static function sessionName(): ?string
    {
        $user = Filament::auth()->user();

        return $user instanceof StaffUser && $user->demo_key !== null ? $user->name : null;
    }

    /**
     * Those of $ids that are demo accounts.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function demoAccounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<string> $demo */
        $demo = StaffUser::query()->whereIn('id', $ids)->whereNotNull('demo_key')->pluck('id')->all();

        return array_values(array_map('strval', $demo));
    }

    /**
     * The demo accounts, one per staff role, in the order of the sign-in
     * page. Scopes use the synthetic offices of DirectorySeeder. No
     * administrator, ever.
     *
     * @return array<string, array{group: string, label: string, name: string, roles: list<array{role: string, scope_kind: string, office?: string, locale?: string}>}>
     */
    public static function roster(): array
    {
        $caseWork = __('Case work');
        $oversight = __('Oversight');
        $assurance = __('Assurance');
        $content = __('Content and languages');

        return [
            'intake-clerk' => ['group' => $caseWork, 'label' => __('Intake clerk'), 'name' => 'Demo Intake Clerk',
                'roles' => [['role' => 'intake_clerk', 'scope_kind' => 'office', 'office' => 'O-PRES']]],
            'triage-officer' => ['group' => $caseWork, 'label' => __('Triage officer'), 'name' => 'Demo Triage Officer',
                'roles' => [['role' => 'triage_officer', 'scope_kind' => 'region']]],
            'case-officer-water' => ['group' => $caseWork, 'label' => __('Case officer (Water)'), 'name' => 'Demo Case Officer (Water)',
                'roles' => [['role' => 'case_officer', 'scope_kind' => 'office', 'office' => 'O-WATER']]],
            'case-officer-land' => ['group' => $caseWork, 'label' => __('Case officer (Land)'), 'name' => 'Demo Case Officer (Land)',
                'roles' => [['role' => 'case_officer', 'scope_kind' => 'office', 'office' => 'O-LAND']]],
            'supervisor-water' => ['group' => $caseWork, 'label' => __('Supervisor (Water)'), 'name' => 'Demo Supervisor (Water)',
                'roles' => [['role' => 'supervisor', 'scope_kind' => 'office', 'office' => 'O-WATER']]],
            'office-head-water' => ['group' => $caseWork, 'label' => __('Office head (Water)'), 'name' => 'Demo Office Head (Water)',
                'roles' => [['role' => 'office_head', 'scope_kind' => 'office', 'office' => 'O-WATER']]],
            'independent-queue' => ['group' => $caseWork, 'label' => __('Independent queue handler'), 'name' => 'Demo Independent Queue Handler',
                'roles' => [['role' => 'independent_queue_handler', 'scope_kind' => 'independent_queue']]],
            'appellate-officer' => ['group' => $caseWork, 'label' => __('Appellate officer'), 'name' => 'Demo Appellate Officer',
                'roles' => [['role' => 'appellate_officer', 'scope_kind' => 'region']]],
            'grievance-office-head' => ['group' => $oversight, 'label' => __('Grievance office head'), 'name' => 'Demo Grievance Office Head',
                'roles' => [['role' => 'grievance_office_head', 'scope_kind' => 'region']]],
            'president-office-viewer' => ['group' => $oversight, 'label' => __("President's Office viewer"), 'name' => "Demo President's Office Viewer",
                'roles' => [['role' => 'president_office_viewer', 'scope_kind' => 'region']]],
            'shutdown-deputy' => ['group' => $oversight, 'label' => __('Shutdown deputy'), 'name' => 'Demo Shutdown Deputy',
                'roles' => [['role' => 'shutdown_deputy', 'scope_kind' => 'region']]],
            'auditor' => ['group' => $assurance, 'label' => __('Auditor'), 'name' => 'Demo Auditor',
                'roles' => [['role' => 'auditor', 'scope_kind' => 'region']]],
            'dpo' => ['group' => $assurance, 'label' => __('Data protection officer'), 'name' => 'Demo Data Protection Officer',
                'roles' => [['role' => 'dpo', 'scope_kind' => 'region']]],
            'content-owner' => ['group' => $content, 'label' => __('Content owner'), 'name' => 'Demo Content Owner',
                'roles' => [['role' => 'content_owner', 'scope_kind' => 'region']]],
            'translator-am' => ['group' => $content, 'label' => __('Translator (Amharic)'), 'name' => 'Demo Translator (Amharic)',
                'roles' => [['role' => 'translator', 'scope_kind' => 'locale', 'locale' => 'am']]],
            'language-reviewer-am' => ['group' => $content, 'label' => __('Language reviewer (Amharic)'), 'name' => 'Demo Language Reviewer (Amharic)',
                'roles' => [['role' => 'language_reviewer', 'scope_kind' => 'locale', 'locale' => 'am']]],
        ];
    }
}
