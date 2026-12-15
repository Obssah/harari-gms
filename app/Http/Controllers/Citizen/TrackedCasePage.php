<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Audit\SubjectRequests;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\CaseChoices;
use App\Actions\Citizen\CaseFiles;
use App\Actions\Citizen\CaseMessages;
use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Citizen\CitizenFlags;
use App\Actions\Citizen\CitizenHearings;
use App\Actions\Citizen\CitizenLetters;
use App\Actions\Citizen\CitizenShutdowns;
use App\Actions\Citizen\DataRightsRequests;
use App\Actions\Citizen\NamedOffice;
use App\Actions\Citizen\NoticeChoices;
use App\Actions\Citizen\RetaliationCheckins;
use App\Actions\Citizen\SealCaseIdentity;
use App\Actions\Citizen\ViewCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Intake\Submission;
use App\Http\Support\KeptWords;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use App\Support\Locale\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;

/**
 * GET /{locale}/track/case (screen A17; issue #846; Q238): each case of
 * the receipt opened in this session, as the filer sees it: the public
 * stage and since when, the expected decision date, an interim reply,
 * the decision, an appeal decision and an early closure, in the
 * citizen's calendar. Never internal states, notes or staff names
 * (ViewCase decides what is shown).
 *
 * With them, the case's hearings (when, where, and whether planned, held
 * or cancelled) and the network shutdowns that paused its time limits
 * (A17; issue #878; Q134, Q139, Q254), each in the citizen's calendar
 * with the time of day. Never a hearing's title or outcome, or why a
 * shutdown was declared.
 *
 * And the letters issued about it (C15, A17; issue #880; Q102, Q255):
 * what each is about, the day it was issued, its language, whether a
 * newer copy replaced it, and a link to its PDF while its content is
 * kept. Never the letter's text on the page itself.
 *
 * Below each case is its thread with the office (A18; issue #848; Q239):
 * staff shown by role only, and an open question with its own answer
 * form (A19). Reading the thread marks the office's messages read, as
 * the API does.
 *
 * Then what the filer may do now (A17, A21, A22; issue #850; Q240):
 * withdraw, rate the decision, appeal, each only while citizen.case_choices
 * allows it, with the day its window ends.
 *
 * And the files the filer has added, as a count of the most allowed, with
 * a form to add one more while the case takes them (A12; issue #868;
 * Q249). Never the files' names or types.
 *
 * Once the case is closed, the retaliation check-ins (A24; issue #870;
 * Q124, Q250): the offer to be asked, until its last day, then each
 * check-in with its day, a form for the one that is due, and the
 * reference of any follow-up case a "yes" opened.
 *
 * And how the filer is told about it (A26; issue #872; Q251): SMS or
 * email to the contact sealed with the case, when there is one, and
 * discreet mode. Never the contact itself.
 *
 * And the filer's data-rights requests about it (A27b; issue #874; Q123,
 * Q252): each with the rights asked, its day, the day a reply is due and
 * the outcome, never the DPO's note; and a form to ask while no request
 * from the site is open.
 *
 * And, while an anonymous case is open, a form to seal the filer's name
 * on it, and the represented person's when a representative filed it
 * (A23 part b; issue #876; Q159, Q253). One-way: it says so first.
 *
 * Once the proofs end, or none of them opens a case any more, the
 * session forgets them and the filer is sent back to the form.
 */
final class TrackedCasePage
{
    /** The sub-notes of the public stage (domain model §1.5), as citizen.case_view gives them. */
    public const NOTES = ['information_needed', 'paused'];

    /** The closure reasons a closed case shows; a merged case shows its primary case instead. */
    public const CLOSURES = ['resolved', 'appeal_dismissed', 'redirected', 'not_accepted', 'withdrawn', 'no_response'];

    public function __invoke(Request $request, ViewCase $view, CaseMessages $messages, CaseChoices $choices, CaseFiles $files, RetaliationCheckins $checkins, NoticeChoices $notices, DataRightsRequests $rights, SealCaseIdentity $seals, CitizenHearings $hearings, CitizenShutdowns $shutdowns, CitizenLetters $letters, EthiopianCalendar $calendar, LetterComposer $composer, AccountSessions $sessions, NamedOffice $named, CitizenFlags $flags): Response|RedirectResponse
    {
        $locale = app()->getLocale();

        $cases = [];
        foreach (TrackedSession::proofs($request) as $caseId => $proof) {
            try {
                $cases[] = self::shown($caseId, $view->handle($caseId, $proof, $locale), $composer, $locale)
                    + self::thread($messages->list($caseId, $proof), $messages->openRequest($caseId, $proof), $composer, $locale)
                    + ['choices' => self::choices($choices->handle($caseId, $proof), $composer, $locale)]
                    + ['files' => $files->handle($caseId, $proof)]
                    + ['checkins' => self::checkins($checkins->until($caseId, $proof), $checkins->list($caseId, $proof), $composer, $locale)]
                    + ['notices' => $notices->get($caseId, $proof)]
                    + ['rights' => self::rights($rights->list($caseId, $proof), $composer, $locale)]
                    + ['identity' => $seals->takes($caseId, $proof)]
                    + self::times($hearings->list($caseId, $proof), $shutdowns->list($caseId, $proof), $calendar, $locale)
                    + ['letters' => self::letters($letters->list($caseId, $proof), $composer, $locale)]
                    // The office the filer named, never the official (A09; Q279).
                    + ['office' => $named->find($caseId, $proof, $locale)];
            } catch (CaseNotFound) {
                continue;
            }
        }

        if ($cases === []) {
            $request->session()->forget(OpenTrackedReceipt::SESSION);
            // Words a form held when the receipt's time ran out go on to the track page (Q266).
            KeptWords::keep($request);

            return redirect()->route('citizen.track')->withErrors(['receipt' => __('track.ended')]);
        }

        return response()->view('citizen.tracked-case', [
            'cases' => $cases,
            // A signed-in citizen may put an anonymous case under the account (issue #892; Q261).
            'signedIn' => SignedInAccount::token($request, $sessions) !== null,
            'warning' => TrackedSession::failedSinceOpen($request),
            'max' => TrackedCaseMessages::MAX,
            'commentMax' => TrackedCaseActions::COMMENT_MAX,
            'groundsMax' => Submission::DESCRIPTION_MAX,
            'grounds' => CitizenCaseActions::APPEAL_GROUNDS,
            'fileMb' => intdiv(EvidenceLimits::MAX_BYTES, 1024 * 1024),
            // The recorder only while the D13 flag is on (ADR-0038; issue #971).
            'voiceNotes' => $flags->on(CitizenFlags::VOICE_NOTES),
            'voiceMinutes' => intdiv(EvidenceLimits::MAX_VOICE_NOTE_SECONDS, 60),
            'voiceSeconds' => EvidenceLimits::MAX_VOICE_NOTE_SECONDS,
            'checkinMin' => RetaliationCheckins::DESCRIPTION_MIN,
            'webChannels' => TrackedCaseNotices::WEB_CHANNELS,
            'rightKinds' => SubjectRequests::RIGHTS,
            'rightsMin' => DataRightsRequests::SUMMARY_MIN,
            'rightsMax' => DataRightsRequests::SUMMARY_MAX,
        ]);
    }

    /**
     * The letters as the page shows them, newest first, their days in the
     * citizen's calendar. A letter whose content was cleared has no link.
     *
     * @param  list<array{id: string, kind: string, locale: string, issued_on: string, verify_code: string, content_sha256: string, current: bool, content: array<string, mixed>|null}>  $list
     * @return list<array{id: string, kind: string, issued: string, language: string, locale: string, current: bool, kept: bool, code: string}>
     */
    private static function letters(array $list, LetterComposer $composer, string $locale): array
    {
        return array_reverse(array_map(fn (array $letter): array => [
            'id' => $letter['id'],
            'kind' => $letter['kind'],
            'issued' => $composer->day($letter['issued_on'], $locale),
            'language' => Locales::nativeName($letter['locale']),
            'locale' => $letter['locale'],
            'current' => $letter['current'],
            'kept' => $letter['content'] !== null,
            'code' => $letter['verify_code'],
        ], $list));
    }

    /**
     * The hearings and the shutdown pauses as the page shows them, each
     * moment in the citizen's calendar with the time of day (Addis Ababa).
     *
     * @param  list<array{id: string, starts_at: string, place: ?string, status: string}>  $hearings
     * @param  list<array{started_at: string, ended_at: ?string, kind: string, note_key: string}>  $shutdowns
     * @return array{hearings: list<array{on: string, place: ?string, status: string}>, pauses: list<array{from: string, to: ?string, kind: string, note: string}>}
     */
    private static function times(array $hearings, array $shutdowns, EthiopianCalendar $calendar, string $locale): array
    {
        $at = fn (string $moment): string => $calendar->format(CarbonImmutable::parse($moment), $locale, withTime: true);

        return [
            'hearings' => array_map(fn (array $hearing): array => [
                'on' => $at($hearing['starts_at']),
                'place' => $hearing['place'],
                'status' => $hearing['status'],
            ], $hearings),
            'pauses' => array_map(fn (array $shutdown): array => [
                'from' => $at($shutdown['started_at']),
                'to' => $shutdown['ended_at'] === null ? null : $at($shutdown['ended_at']),
                'kind' => $shutdown['kind'],
                // A note a translator has not written yet falls back to the kind's own.
                'note' => Lang::has($shutdown['note_key']) ? $shutdown['note_key'] : 'sla.shutdown.'.$shutdown['kind'],
            ], $shutdowns),
        ];
    }

    /**
     * The data-rights requests as the page shows them, their days in the
     * citizen's calendar, and whether one is still open.
     *
     * @param  list<array{received_at: string, rights: list<string>, due_on: string, closed_at: ?string, outcome: ?string}>  $list
     * @return array{open: bool, list: list<array{rights: list<string>, received: string, due: string, closed: ?string, outcome: ?string}>}
     */
    private static function rights(array $list, LetterComposer $composer, string $locale): array
    {
        $day = fn (string $at): string => $composer->day(
            CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
            $locale,
        );

        return [
            'open' => array_filter($list, fn (array $request): bool => $request['closed_at'] === null) !== [],
            'list' => array_map(fn (array $request): array => [
                'rights' => $request['rights'],
                'received' => $day($request['received_at']),
                'due' => $composer->day($request['due_on'], $locale),
                'closed' => $request['closed_at'] === null ? null : $day($request['closed_at']),
                'outcome' => $request['outcome'],
            ], $list),
        ];
    }

    /**
     * The check-ins as the page shows them, their days in the citizen's calendar.
     *
     * @param  list<array{after_days: int, due_on: string, open: bool, answered_at: ?string, answer: ?string, follow_up: array{case_id: string, reference: string}|null}>  $list
     * @return array{until: ?string, list: list<array{after: int, due: string, open: bool, answer: ?string, answered: ?string, follow_up: ?string}>}
     */
    private static function checkins(?string $until, array $list, LetterComposer $composer, string $locale): array
    {
        return [
            'until' => $until === null ? null : $composer->day($until, $locale),
            'list' => array_map(fn (array $checkin): array => [
                'after' => $checkin['after_days'],
                'due' => $composer->day($checkin['due_on'], $locale),
                'open' => $checkin['open'],
                'answer' => $checkin['answer'],
                'answered' => $checkin['answered_at'] === null ? null : $composer->day(
                    CarbonImmutable::parse($checkin['answered_at'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
                    $locale,
                ),
                'follow_up' => $checkin['follow_up']['reference'] ?? null,
            ], $list),
        ];
    }

    /**
     * The choices as the page shows them, their last days in the citizen's calendar.
     *
     * @param  array{can_withdraw: bool, can_rate: bool, score: ?int, can_appeal: bool, rate_until: ?string, appeal_until: ?string}  $choices
     * @return array{withdraw: bool, rate: ?string, score: ?int, appeal: ?string}
     */
    private static function choices(array $choices, LetterComposer $composer, string $locale): array
    {
        $day = fn (?string $at): ?string => $at === null ? null : $composer->day(
            CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
            $locale,
        );

        return [
            'withdraw' => $choices['can_withdraw'],
            'rate' => $choices['can_rate'] ? $day($choices['rate_until']) : null,
            'score' => $choices['score'],
            'appeal' => $choices['can_appeal'] ? $day($choices['appeal_until']) : null,
        ];
    }

    /**
     * The thread as the page shows it: who wrote (the filer, the office by
     * role, or the system), the day in the citizen's calendar, and which
     * message is the open question.
     *
     * @param  list<array{id: string, author_kind: string, author_role: ?string, body: ?string, language: ?string, created_at: string}>  $thread
     * @param  array{question_message_id: string, asked_at: string}|null  $open
     * @return array{messages: list<array{from: string, mine: bool, body: ?string, language: ?string, on: string, question: bool}>, question: ?string}
     */
    private static function thread(array $thread, ?array $open, LetterComposer $composer, string $locale): array
    {
        $day = fn (string $at): string => $composer->day(
            CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d'),
            $locale,
        );

        return [
            'messages' => array_map(fn (array $message): array => [
                'from' => match ($message['author_kind']) {
                    'citizen' => __('track.from.you'),
                    'staff' => in_array($message['author_role'], ['case_officer', 'supervisor', 'independent_queue_handler'], true)
                        ? __('track.from.'.$message['author_role'])
                        : __('track.from.staff'),
                    default => __('track.from.system'),
                },
                'mine' => $message['author_kind'] === 'citizen',
                'body' => $message['body'],
                'language' => $message['language'],
                'on' => $day($message['created_at']),
                'question' => $open !== null && $open['question_message_id'] === $message['id'],
            ], $thread),
            'question' => $open === null ? null : $day($open['asked_at']),
        ];
    }

    /**
     * The case as the page shows it, its days in the citizen's calendar.
     *
     * @param  array{reference: string, public_stage: string, public_note: ?string, closure_reason: ?string, stage_since: string, expected_by: ?string, interim_reply: array{reason: string, explanation: string, language: string, new_date: string}|null, appeal_decision: array{decision: string, reasons: ?string, language: ?string, decided_on: string}|null, resolution: array{outcome: string, explanation: ?string, language: ?string, corrective_action: ?string, resolved_on: string}|null, early_closure: array{reason_code: string, explanation: ?string, language: ?string, referral: array{code: string, kind: string, name: string, name_lang: ?string, contact: string, hours: ?string, hours_lang: ?string}|null}|null}  $case
     * @return array{id: string, reference: string, stage: string, note: ?string, closure: ?string, since: string, expected_by: ?string, interim: array{explanation: string, language: string, new_date: string}|null, resolution: array{explanation: ?string, language: ?string, corrective_action: ?string, on: string}|null, appeal: array{upheld: bool, reasons: ?string, language: ?string, on: string}|null, early: array{redirected: bool, explanation: ?string, language: ?string, referral: ?string, contact: ?string, hours: ?string}|null}
     */
    private static function shown(string $id, array $case, LetterComposer $composer, string $locale): array
    {
        $day = fn (string $date): string => $composer->day($date, $locale);
        $since = CarbonImmutable::parse($case['stage_since'])->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d');
        $early = $case['early_closure'];
        $referral = $early['referral'] ?? null;

        return [
            'id' => $id,
            'reference' => $case['reference'],
            'stage' => $case['public_stage'],
            // The sub-note of §1.5 and, once closed, the closure reason's label;
            // a merged case already shows its primary case's (domain model §1.4).
            'note' => in_array($case['public_note'], self::NOTES, true) ? $case['public_note'] : null,
            'closure' => $case['public_stage'] === 'closed' && in_array($case['closure_reason'], self::CLOSURES, true) ? $case['closure_reason'] : null,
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
