<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\MyCases;
use App\Domain\Identity\MyCase;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * My grievances on the citizen site (screen A25; issue #884; Q149, Q257):
 * the signed-in account's identified cases, newest first, each with its
 * reference, public stage and filing day in the citizen's calendar, as
 * GET /api/v1/account/cases gives them. Opening one puts its account
 * proof into this session, as a receipt and PIN would, and shows the case
 * page (A17). The proofs are never in the page.
 */
final class MyGrievancesPage
{
    /** GET /{locale}/account */
    public function __invoke(Request $request, AccountSessions $sessions, MyCases $cases, LetterComposer $composer): Response|RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        $locale = app()->getLocale();

        return response()->view('citizen.account.grievances', [
            'cases' => array_map(fn (MyCase $case): array => [
                'id' => $case->caseId,
                'reference' => $case->reference,
                'stage' => $case->publicStage,
                'filed' => $composer->day($case->filedAt->setTimezone(new DateTimeZone(EthiopianCalendar::timezone()))->format('Y-m-d'), $locale),
            ], $cases->list($token)),
            'warn' => $request->session()->get(CitizenSignIn::WARN) === true,
            'made' => $request->session()->get(CitizenRegistration::MADE) === true,
        ]);
    }

    /** POST /{locale}/account/cases/{case}: open one of the account's cases on the case page. */
    public function open(Request $request, string $case, AccountSessions $sessions, MyCases $cases): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        foreach ($cases->list($token) as $mine) {
            if ($mine->caseId === $case) {
                $request->session()->put(OpenTrackedReceipt::SESSION, [
                    'proofs' => [$mine->caseId => $mine->proof],
                    'expires_at' => $mine->proofExpiresAt->getTimestamp(),
                    'failed_since_open' => 0,
                ]);

                return redirect()->route('citizen.track.case');
            }
        }

        return redirect()->route('citizen.account');
    }
}
