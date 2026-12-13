<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\ViewCase;
use App\Domain\Cases\CaseNotFound;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /{locale}/track/case (screen A17; issue #846; Q238): each case of
 * the receipt opened in this session, as the filer sees it: the public
 * stage and since when, the expected decision date, an interim reply,
 * the decision, an appeal decision and an early closure, in the
 * citizen's calendar. Never internal states, notes or staff names
 * (ViewCase decides what is shown).
 *
 * Once the proofs end, or none of them opens a case any more, the
 * session forgets them and the filer is sent back to the form.
 */
final class TrackedCasePage
{
    public function __invoke(Request $request, ViewCase $view, LetterComposer $composer): Response|RedirectResponse
    {
        /** @var array{proofs?: array<string, string>, expires_at?: int, failed_since_open?: int}|null $track */
        $track = $request->session()->get(OpenTrackedReceipt::SESSION);
        $proofs = $track['proofs'] ?? [];
        $locale = app()->getLocale();

        $cases = [];
        if (($track['expires_at'] ?? 0) > now()->getTimestamp()) {
            foreach ($proofs as $caseId => $proof) {
                try {
                    $cases[] = self::shown($view->handle($caseId, $proof, $locale), $composer, $locale);
                } catch (CaseNotFound) {
                    continue;
                }
            }
        }

        if ($cases === []) {
            $request->session()->forget(OpenTrackedReceipt::SESSION);

            return redirect()->route('citizen.track')->withErrors(['receipt' => __('track.ended')]);
        }

        return response()->view('citizen.tracked-case', [
            'cases' => $cases,
            'warning' => ($track['failed_since_open'] ?? 0) > 0,
        ]);
    }

    /**
     * The case as the page shows it, its days in the citizen's calendar.
     *
     * @param  array{reference: string, public_stage: string, stage_since: string, expected_by: ?string, interim_reply: array{reason: string, explanation: string, language: string, new_date: string}|null, appeal_decision: array{decision: string, reasons: ?string, language: ?string, decided_on: string}|null, resolution: array{outcome: string, explanation: ?string, language: ?string, corrective_action: ?string, resolved_on: string}|null, early_closure: array{reason_code: string, explanation: ?string, language: ?string, referral: array{code: string, kind: string, name: string, name_lang: ?string, contact: string, hours: ?string, hours_lang: ?string}|null}|null}  $case
     * @return array{reference: string, stage: string, since: string, expected_by: ?string, interim: array{explanation: string, language: string, new_date: string}|null, resolution: array{explanation: ?string, language: ?string, corrective_action: ?string, on: string}|null, appeal: array{upheld: bool, reasons: ?string, language: ?string, on: string}|null, early: array{redirected: bool, explanation: ?string, language: ?string, referral: ?string, contact: ?string, hours: ?string}|null}
     */
    private static function shown(array $case, LetterComposer $composer, string $locale): array
    {
        $day = fn (string $date): string => $composer->day($date, $locale);
        $since = CarbonImmutable::parse($case['stage_since'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d');
        $early = $case['early_closure'];
        $referral = $early['referral'] ?? null;

        return [
            'reference' => $case['reference'],
            'stage' => $case['public_stage'],
            'since' => $day($since),
            'expected_by' => $case['expected_by'] === null ? null : $day($case['expected_by']),
            'interim' => $case['interim_reply'] === null ? null : [
                'explanation' => $case['interim_reply']['explanation'],
                'language' => $case['interim_reply']['language'],
                'new_date' => $day($case['interim_reply']['new_date']),
            ],
            'resolution' => $case['resolution'] === null ? null : [
                'explanation' => $case['resolution']['explanation'],
                'language' => $case['resolution']['language'],
                'corrective_action' => $case['resolution']['corrective_action'],
                'on' => $day($case['resolution']['resolved_on']),
            ],
            'appeal' => $case['appeal_decision'] === null ? null : [
                'upheld' => $case['appeal_decision']['decision'] === 'upheld',
                'reasons' => $case['appeal_decision']['reasons'],
                'language' => $case['appeal_decision']['language'],
                'on' => $day($case['appeal_decision']['decided_on']),
            ],
            'early' => $early === null ? null : [
                'redirected' => $referral !== null,
                'explanation' => $early['explanation'],
                'language' => $early['language'],
                'referral' => $referral['name'] ?? null,
                'contact' => $referral['contact'] ?? null,
                'hours' => $referral['hours'] ?? null,
            ],
        ];
    }
}
