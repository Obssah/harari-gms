<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Audit\SubjectRequests;
use App\Actions\Citizen\AddEvidence;
use App\Actions\Citizen\CaseMessages;
use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\CitizenHearings;
use App\Actions\Citizen\CitizenLetters;
use App\Actions\Citizen\CitizenShutdowns;
use App\Actions\Citizen\DataRightsRequests;
use App\Actions\Citizen\NamedOffice;
use App\Actions\Citizen\NoticeChoices;
use App\Actions\Citizen\ReceiptCopies;
use App\Actions\Citizen\RetaliationCheckins;
use App\Actions\Citizen\SealCaseIdentity;
use App\Actions\Citizen\ViewCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceKind;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Evidence\EvidenceQuotaReached;
use App\Domain\Evidence\EvidenceRefused;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ContactAddress;
use App\Domain\Intake\Submission;
use App\Domain\Messaging\ChannelPaused;
use App\Domain\Messaging\MessageLimitReached;
use App\Support\Letters\LetterPdf;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The case operations of /api/v1 (issue #112): what a filer does with an
 * open case, holding its proof as a bearer token (data-model.md §5.3).
 *
 * - No proof, a proof for another case, an expired proof and an unknown
 *   case all answer 404, alike.
 * - A step the case's state or windows do not allow answers 409.
 * - Every answer is Cache-Control: no-store.
 */
final class CaseController
{
    public function view(Request $request, string $caseId, ViewCase $view, NamedOffice $named): SymfonyResponse
    {
        return self::guard(function () use ($request, $caseId, $view, $named): SymfonyResponse {
            $case = $view->handle($caseId, self::proof($request), app()->getLocale());
            $case['stage_since'] = CarbonImmutable::parse($case['stage_since'])->toIso8601String();
            // The office the filer named, never the official (A09; Q279).
            $case['named_office'] = $named->find($caseId, self::proof($request), app()->getLocale());

            return NoStore::json($case);
        });
    }

    public function withdraw(Request $request, string $caseId, CitizenCaseActions $actions): SymfonyResponse
    {
        return self::guard(function () use ($request, $caseId, $actions): SymfonyResponse {
            $actions->withdraw($caseId, self::proof($request));

            return self::noContent();
        });
    }

    public function rate(Request $request, string $caseId, CitizenCaseActions $actions): SymfonyResponse
    {
        /** @var array{score: int, comment?: ?string, comment_language?: ?string} $input */
        $input = $request->validate([
            'score' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'comment_language' => ['nullable', Rule::in(Submission::TEXT_LANGUAGES)],
        ]);

        return self::guard(fn (): SymfonyResponse => NoStore::json([
            'appeal_unlocked' => $actions->rate(
                $caseId,
                self::proof($request),
                (int) $input['score'],
                $input['comment'] ?? null,
                isset($input['comment']) ? ($input['comment_language'] ?? 'und') : null,
            ),
        ]));
    }

    public function appeal(Request $request, string $caseId, CitizenCaseActions $actions): SymfonyResponse
    {
        /** @var array{grounds_code: string, grounds?: ?string, grounds_language?: ?string} $input */
        $input = $request->validate([
            'grounds_code' => ['required', Rule::in(CitizenCaseActions::APPEAL_GROUNDS)],
            'grounds' => ['nullable', 'string', 'max:'.Submission::DESCRIPTION_MAX],
            'grounds_language' => ['nullable', Rule::in(Submission::TEXT_LANGUAGES)],
        ]);

        return self::guard(function () use ($request, $caseId, $actions, $input): SymfonyResponse {
            $actions->appeal(
                $caseId,
                self::proof($request),
                $input['grounds_code'],
                $input['grounds'] ?? null,
                isset($input['grounds']) ? ($input['grounds_language'] ?? 'und') : null,
            );

            return self::noContent();
        });
    }

    public function evidence(Request $request, string $caseId, AddEvidence $add): SymfonyResponse
    {
        $request->validate([
            'file' => ['required', 'file'],
            'kind' => ['sometimes', Rule::in([EvidenceKind::File->value, EvidenceKind::VoiceNote->value])],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        if ($file->getSize() > EvidenceLimits::MAX_BYTES) {
            return NoStore::json(['message' => __('api.evidence.too_large')], 413);
        }

        return self::guard(function () use ($request, $caseId, $add, $file): SymfonyResponse {
            try {
                $id = $add->handle(
                    $caseId,
                    self::proof($request),
                    $file->getClientOriginalName(),
                    (string) file_get_contents($file->getRealPath()),
                    EvidenceKind::from($request->string('kind', EvidenceKind::File->value)->toString()),
                );
            } catch (EvidenceQuotaReached) {
                // All citizens' files for the day are in (TM-6.4, Q193): the
                // file can be sent again from midnight, Addis Ababa time.
                $now = CarbonImmutable::now('Africa/Addis_Ababa');

                return NoStore::json(['message' => __('api.evidence.quota')], 503)
                    ->header('Retry-After', (string) max(1, (int) $now->diffInSeconds($now->addDay()->startOfDay())));
            } catch (EvidenceRefused $e) {
                // The database's own limit on files per case is a state of the
                // case; everything else is about the file.
                return $e->getPrevious() instanceof QueryException
                    ? NoStore::json(['message' => __('api.evidence.too_many')], 409)
                    : NoStore::json(['message' => __('api.evidence.type'), 'errors' => ['file' => [__('api.evidence.type')]]], 422);
            }

            return NoStore::json(['evidence_id' => $id], 201);
        });
    }

    public function messages(Request $request, string $caseId, CaseMessages $messages): SymfonyResponse
    {
        return self::guard(function () use ($request, $caseId, $messages): SymfonyResponse {
            $proof = self::proof($request);
            $thread = array_map(function (array $message): array {
                $message['created_at'] = CarbonImmutable::parse($message['created_at'])->toIso8601String();

                return $message;
            }, $messages->list($caseId, $proof));

            $open = $messages->openRequest($caseId, $proof);
            if ($open !== null) {
                $open['asked_at'] = CarbonImmutable::parse($open['asked_at'])->toIso8601String();
            }

            return NoStore::json(['messages' => $thread, 'open_request' => $open]);
        });
    }

    public function answer(Request $request, string $caseId, CaseMessages $messages): SymfonyResponse
    {
        /** @var array{body: string, body_language?: ?string} $input */
        $input = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'body_language' => ['nullable', Rule::in(Submission::TEXT_LANGUAGES)],
        ]);

        return self::guard(fn (): SymfonyResponse => NoStore::json([
            'message_id' => $messages->answer($caseId, self::proof($request), $input['body'], $input['body_language'] ?? 'und'),
        ], 201));
    }

    public function postMessage(Request $request, string $caseId, CaseMessages $messages): SymfonyResponse
    {
        /** @var array{body: string, body_language?: ?string} $input */
        $input = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'body_language' => ['nullable', Rule::in(Submission::TEXT_LANGUAGES)],
        ]);

        return self::guard(function () use ($request, $caseId, $messages, $input): SymfonyResponse {
            try {
                $id = $messages->post($caseId, self::proof($request), $input['body'], $input['body_language'] ?? 'und');
            } catch (MessageLimitReached) {
                // The cap is per local day (Q51): it lifts at the next local midnight.
                $now = CarbonImmutable::now((string) config('gms.timezone'));

                return NoStore::json(['message' => __('api.message.too_many')], 429)
                    ->header('Retry-After', (string) max(1, (int) $now->diffInSeconds($now->addDay()->startOfDay())));
            }

            return NoStore::json(['message_id' => $id], 201);
        });
    }

    /** The hearings of the filer's case: when, where and whether planned, held or cancelled (C05e, A17; issue #348; Q134). */
    public function hearings(Request $request, string $caseId, CitizenHearings $hearings): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['hearings' => $hearings->list($caseId, self::proof($request))]));
    }

    /** The network shutdowns that paused the filer's case (sla-escalation.md §7.5; issue #358; Q139). */
    public function shutdowns(Request $request, string $caseId, CitizenShutdowns $shutdowns): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['shutdowns' => $shutdowns->list($caseId, self::proof($request))]));
    }

    /** The filer's issued letters (C15, E04; issue #276). */
    public function letters(Request $request, string $caseId, CitizenLetters $letters): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['letters' => $letters->list($caseId, self::proof($request))]));
    }

    /**
     * GET /api/v1/cases/{caseId}/letters/{letterId}/pdf (operation
     * downloadLetter; issue #278; ADR-0026): the letter's PDF, drawn from
     * its issued content. A letter that is not the case's, or whose content
     * was cleared, is a 404.
     */
    public function letterPdf(Request $request, string $caseId, string $letterId, CitizenLetters $letters, LetterPdf $pdf): SymfonyResponse
    {
        return self::guard(function () use ($request, $caseId, $letterId, $letters, $pdf): SymfonyResponse {
            $letter = $letters->one($caseId, self::proof($request), $letterId);
            if ($letter === null) {
                return NoStore::json(['message' => __('api.letter.not_found')], 404);
            }

            return response($pdf->render($letter['content'], $letter['verify_code'], $letter['content_sha256']), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="letter-'.$letter['verify_code'].'.pdf"',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /**
     * POST /api/v1/cases/{caseId}/receipt-copy (operation requestReceiptCopy;
     * issue #362; screen A15; notifications.md §5.4; Q141): one copy of the
     * receipt by SMS or email, to the address given here, asked for within
     * the hour of filing and never in discreet mode. Sent once, later, by
     * the sender.
     */
    public function receiptCopy(Request $request, string $caseId, ReceiptCopies $copies): SymfonyResponse
    {
        /** @var array{receipt: string, channel: string, contact: string} $input */
        $input = $request->validate([
            'receipt' => ['required', 'string', 'min:17', 'max:40'],
            'channel' => ['required', Rule::in(ContactAddress::CHANNELS)],
            'contact' => ['required', 'string', 'max:254'],
        ]);

        return self::guard(function () use ($request, $caseId, $copies, $input): SymfonyResponse {
            $copies->request($caseId, self::proof($request), $input['receipt'], $input['channel'], $input['contact']);

            return NoStore::json(['requested' => true], 202);
        });
    }

    /**
     * POST /api/v1/cases/{caseId}/confidential (operation sealIdentity): an
     * anonymous case becomes confidential, its name sealed (A23; #400).
     */
    public function sealIdentity(Request $request, string $caseId, SealCaseIdentity $seals, CitizenChannels $channels): SymfonyResponse
    {
        /** @var array{name: string, represented_person?: ?string, contact_channel?: ?string, contact?: ?string} $input */
        $input = $request->validate([
            'name' => ['required', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'represented_person' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'contact_channel' => ['nullable', Rule::in(ContactAddress::CHANNELS), 'required_with:contact'],
            'contact' => ['nullable', 'string', 'max:254', 'required_with:contact_channel'],
        ]);

        // No SMS for updates while an administrator has paused it (D16; issue #1108).
        if ($channels->refuses($input['contact_channel'] ?? null)) {
            throw ValidationException::withMessages(['contact_channel' => [__('api.sms_off')]]);
        }

        try {
            $identity = new ConfidentialIdentity(
                name: $input['name'],
                representedPerson: $input['represented_person'] ?? null,
                contactChannel: $input['contact_channel'] ?? null,
                contact: $input['contact'] ?? null,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['name' => [__('api.filing.identity')]]);
        }

        return self::guard(function () use ($request, $caseId, $seals, $identity): SymfonyResponse {
            $seals->seal($caseId, self::proof($request), $identity);

            return self::noContent();
        });
    }

    public function notices(Request $request, string $caseId, NoticeChoices $choices): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json($choices->get($caseId, self::proof($request))));
    }

    public function setNotices(Request $request, string $caseId, NoticeChoices $choices): SymfonyResponse
    {
        /** @var array{channels: list<string>, discreet?: ?bool} $input */
        $input = $request->validate([
            'channels' => ['present', 'list', 'max:3'],
            'channels.*' => ['string', 'distinct', Rule::in(NoticeChoices::CHANNELS)],
            'discreet' => ['nullable', 'boolean'],
        ]);

        return self::guard(fn (): SymfonyResponse => NoStore::json(
            $choices->set($caseId, self::proof($request), $input['channels'], $input['discreet'] ?? null),
        ));
    }

    /**
     * GET /api/v1/cases/{caseId}/data-rights (operation listDataRights;
     * issue #325; screen A27b; Q123): the filer's data-rights requests
     * about the case, newest first.
     */
    public function dataRights(Request $request, string $caseId, DataRightsRequests $requests): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['requests' => $requests->list($caseId, self::proof($request))]));
    }

    /**
     * POST /api/v1/cases/{caseId}/data-rights (operation requestDataRights):
     * one open request per case; it answers the date a reply is due.
     */
    public function requestDataRights(Request $request, string $caseId, DataRightsRequests $requests): SymfonyResponse
    {
        /** @var array{rights: list<string>, summary: string} $input */
        $input = $request->validate([
            'rights' => ['required', 'list', 'min:1', 'max:'.count(SubjectRequests::RIGHTS)],
            'rights.*' => ['string', 'distinct', Rule::in(SubjectRequests::RIGHTS)],
            'summary' => ['required', 'string', 'min:'.DataRightsRequests::SUMMARY_MIN, 'max:'.DataRightsRequests::SUMMARY_MAX],
        ]);

        return self::guard(fn (): SymfonyResponse => NoStore::json(
            ['due_on' => $requests->request($caseId, self::proof($request), $input['rights'], $input['summary'])],
            201,
        ));
    }

    /**
     * GET /api/v1/cases/{caseId}/retaliation-checkins (operation
     * listRetaliationCheckins; issue #327; screen A24; Q124): the check-ins
     * the filer chose after closure, which are open, and any follow-up case.
     */
    public function retaliationCheckins(Request $request, string $caseId, RetaliationCheckins $checkins): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['checkins' => $checkins->list($caseId, self::proof($request))]));
    }

    /**
     * POST /api/v1/cases/{caseId}/retaliation-checkins (operation
     * chooseRetaliationCheckins): within 30 days of closure, once.
     */
    public function chooseRetaliationCheckins(Request $request, string $caseId, RetaliationCheckins $checkins): SymfonyResponse
    {
        return self::guard(fn (): SymfonyResponse => NoStore::json(['due_on' => $checkins->choose($caseId, self::proof($request))], 201));
    }

    /**
     * POST /api/v1/cases/{caseId}/retaliation-checkins/{afterDays}
     * (operation answerRetaliationCheckin): a due check-in, answered once.
     * A yes opens a follow-up case for the independent queue.
     */
    public function answerRetaliationCheckin(Request $request, string $caseId, string $afterDays, RetaliationCheckins $checkins): SymfonyResponse
    {
        /** @var array{answer: string, description?: string, description_language?: string} $input */
        $input = $request->validate([
            'answer' => ['required', Rule::in(RetaliationCheckins::ANSWERS)],
            'description' => ['required_if:answer,yes', 'prohibited_if:answer,no', 'string', 'min:'.RetaliationCheckins::DESCRIPTION_MIN, 'max:'.Submission::DESCRIPTION_MAX],
            'description_language' => ['required_if:answer,yes', 'prohibited_if:answer,no', Rule::in(Submission::TEXT_LANGUAGES)],
        ]);

        return self::guard(function () use ($request, $caseId, $afterDays, $checkins, $input): SymfonyResponse {
            $followUp = $checkins->answer(
                $caseId, self::proof($request), (int) $afterDays, $input['answer'],
                $input['description'] ?? null, $input['description_language'] ?? null,
            );

            return NoStore::json(['follow_up_case_id' => $followUp]);
        });
    }

    /**
     * The case actions' errors as the contract's answers.
     *
     * @param  Closure(): SymfonyResponse  $call
     */
    private static function guard(Closure $call): SymfonyResponse
    {
        try {
            return $call();
        } catch (CaseNotFound) {
            return NoStore::json(['message' => __('api.case.not_found')], 404);
        } catch (TransitionNotAllowed|TransitionRefused) {
            return NoStore::json(['message' => __('api.case.not_now')], 409);
        } catch (InvalidArgumentException) {
            return NoStore::json(['message' => __('api.case.invalid')], 422);
        } catch (ChannelPaused) {
            return NoStore::json(['message' => __('api.sms_off')], 503);
        }
    }

    /**
     * The bearer proof. Without one, the case is not found, as with a wrong one.
     */
    private static function proof(Request $request): string
    {
        $proof = $request->bearerToken();
        if ($proof === null || $proof === '' || strlen($proof) > 512) {
            throw new CaseNotFound('No proof.');
        }

        return $proof;
    }

    private static function noContent(): Response
    {
        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
