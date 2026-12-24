<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\CitizenChannels;
use App\Actions\Intake\FilingErrors;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\FilingParty;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use App\Http\Support\SentOnce;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * POST /api/v1/cases (operation fileCase; issue #110): T1 from the app,
 * anonymous or confidential, through RegisterCase. The receipt is in this
 * answer and nowhere else, so the answer is never stored by a cache.
 *
 * With "identified": true and the session from phone sign-in as the bearer
 * token, the case is filed under the signed-in account (issue #380; Q149),
 * and the proof is an account proof. No live sign-in is a 401.
 *
 * With an Idempotency-Key header the same filing sent again, because its
 * answer was lost, gets the same answer and files nothing (issue #932;
 * Q271): the app's outbox (B07) sends with one. The same key with another
 * filing is a 422; while the first is still being filed, a 409.
 *
 * With `party` the filer names whom the grievance is about (screen A09;
 * ADR-0035; issue #948): an office from listOffices and one of its listed
 * officials, or no official and an optional hint. The database records it
 * as the case's first reported party, so the official is kept out of the
 * case from the start. A party it does not know is a 422 on `party`.
 */
final class FileCaseController
{
    /** Letters, digits, - and _: a UUID fits. */
    private const KEY_FORMAT = '/\A[A-Za-z0-9_-]{16,64}\z/';

    /** How long the answer is kept for a repeat: an outbox may send again the next day. */
    private const KEEP_SECONDS = 86400;

    private const SENT = 'api-filing';

    public function __invoke(Request $request, RegisterCase $register, CitizenChannels $channels): JsonResponse
    {
        /** @var array{identified?: bool, description: string, description_language: string, pin: string, category_id?: ?string, questionnaire_version_id?: ?string, incident_date?: ?string, woreda_id?: ?string, kebele_id?: ?string, is_urgent?: bool, answers?: array<string, scalar|list<scalar>|null>, confidential?: array{name: string, represented_person?: ?string, contact_channel?: ?string, contact?: ?string}, party?: ?array{office_id: string, official_id?: ?string, hint?: ?string}} $input */
        $input = $request->validate([
            'description' => ['required', 'string', 'max:'.Submission::DESCRIPTION_MAX],
            'description_language' => ['required', Rule::in(Submission::TEXT_LANGUAGES)],
            'pin' => ['required', 'string', 'min:'.ReceiptPin::MIN, 'max:'.ReceiptPin::MAX, self::acceptablePin(...)],
            'category_id' => ['nullable', 'uuid'],
            'questionnaire_version_id' => ['nullable', 'uuid'],
            'incident_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'woreda_id' => ['nullable', 'uuid', 'required_with:kebele_id'],
            'kebele_id' => ['nullable', 'uuid'],
            'is_urgent' => ['sometimes', 'boolean'],
            'answers' => ['sometimes', 'array', self::answers(...)],
            'identified' => ['sometimes', 'boolean'],
            'confidential' => ['sometimes', 'array:name,represented_person,contact_channel,contact'],
            'confidential.name' => ['required_with:confidential', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'confidential.represented_person' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'confidential.contact_channel' => ['nullable', Rule::in(['sms', 'email']), 'required_with:confidential.contact'],
            'confidential.contact' => ['nullable', 'string', 'max:254', 'required_with:confidential.contact_channel'],
            'party' => ['sometimes', 'nullable', 'array:office_id,official_id,hint'],
            'party.office_id' => ['required_with:party', 'uuid'],
            'party.official_id' => ['nullable', 'uuid'],
            'party.hint' => ['nullable', 'string', 'max:'.FilingParty::HINT_MAX],
        ]);

        // No SMS for updates while an administrator has paused it (D16; issue #1108).
        if ($channels->refuses($input['confidential']['contact_channel'] ?? null)) {
            throw ValidationException::withMessages(['confidential.contact_channel' => [__('api.sms_off')]]);
        }

        $party = null;
        if (isset($input['party'])) {
            try {
                $party = new FilingParty(
                    officeId: $input['party']['office_id'],
                    officialId: $input['party']['official_id'] ?? null,
                    hint: $input['party']['hint'] ?? null,
                );
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['party.hint' => [__('api.filing.party_hint')]]);
            }
        }

        try {
            $submission = new Submission(
                channel: 'app',
                locale: app()->getLocale(),
                description: $input['description'],
                descriptionLanguage: $input['description_language'],
                categoryId: $input['category_id'] ?? null,
                questionnaireVersionId: $input['questionnaire_version_id'] ?? null,
                incidentDate: isset($input['incident_date']) ? new DateTimeImmutable($input['incident_date']) : null,
                woredaId: $input['woreda_id'] ?? null,
                kebeleId: $input['kebele_id'] ?? null,
                isUrgent: (bool) ($input['is_urgent'] ?? false),
                answers: $input['answers'] ?? [],
                party: $party,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['description' => [__('validation.required', ['attribute' => 'description'])]]);
        }

        $identified = (bool) ($input['identified'] ?? false);
        if ($identified && isset($input['confidential'])) {
            throw ValidationException::withMessages(['identified' => [__('api.filing.identified_or_confidential')]]);
        }

        $confidential = null;
        if (isset($input['confidential'])) {
            try {
                $confidential = new ConfidentialIdentity(
                    name: $input['confidential']['name'],
                    representedPerson: $input['confidential']['represented_person'] ?? null,
                    contactChannel: $input['confidential']['contact_channel'] ?? null,
                    contact: $input['confidential']['contact'] ?? null,
                );
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['confidential' => [__('api.filing.identity')]]);
            }
        }

        $key = $request->headers->get('Idempotency-Key');
        if ($key === null) {
            return $this->file($register, $submission, $input['pin'], $identified, $request->bearerToken(), $confidential, null)[0];
        }
        if (preg_match(self::KEY_FORMAT, $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => [__('api.filing.idempotency_key')]]);
        }

        // The filing as sent, so that a repeat is told from another filing under the same key.
        $fingerprint = hash('sha256', json_encode(self::sorted($input + ['session' => $identified ? hash('sha256', (string) $request->bearerToken()) : null]), JSON_THROW_ON_ERROR));

        return SentOnce::run(
            self::SENT,
            $key,
            self::KEEP_SECONDS,
            config()->integer('gms.sent_once_wait_seconds', 20),
            fn (): array => $this->file($register, $submission, $input['pin'], $identified, $request->bearerToken(), $confidential, $fingerprint),
            fn (array $earlier): JsonResponse => self::again($earlier, $fingerprint),
            fn (): JsonResponse => NoStore::json(['message' => __('api.filing.still_filing')], 409),
        );
    }

    /**
     * Files the case; returns the answer and, with a fingerprint, what a repeat gets back.
     *
     * @return array{0: JsonResponse, 1: array<string, mixed>|null}
     */
    private function file(RegisterCase $register, Submission $submission, string $pin, bool $identified, ?string $token, ?ConfidentialIdentity $confidential, ?string $fingerprint): array
    {
        try {
            $case = $identified
                ? $register->handleIdentified($submission, $pin, $token)
                : $register->handle($submission, $pin, $confidential);
        } catch (NotSignedIn) {
            return [NoStore::json(['message' => __('api.account.signed_out')], 401), null];
        } catch (QueryException $e) {
            // Answers that do not fit the questionnaire version (Q97).
            if (FilingErrors::answers($e) !== null) {
                throw ValidationException::withMessages(['answers' => [__('api.filing.answers')]]);
            }

            // A category the citizen site does not offer (Q98).
            if (FilingErrors::category($e) !== null) {
                throw ValidationException::withMessages(['category_id' => [__('api.filing.place')]]);
            }

            // An office or official the filer may not name, or a hint that does not fit (issue #948).
            $party = FilingErrors::party($e);
            if ($party !== null) {
                throw ValidationException::withMessages($party === 'hint'
                    ? ['party.hint' => [__('api.filing.party_hint')]]
                    : ['party' => [__('api.filing.party')]]);
            }

            // An unknown woreda, kebele or category, or a kebele outside its woreda.
            if (in_array($e->getCode(), ['23503', '22023'], true)) {
                throw ValidationException::withMessages(['woreda_id' => [__('api.filing.place')]]);
            }

            throw $e;
        }

        $answer = [
            'case_id' => $case->caseId,
            'reference' => $case->reference,
            'receipt' => $case->receipt->display(),
            'notice_tag' => $case->noticeTag,
            'proof' => $case->proof,
            'proof_expires_at' => $case->proofExpiresAt->format(DATE_RFC3339),
        ];

        return [NoStore::json($answer, 201), $fingerprint === null ? null : ['answer' => $answer, 'fingerprint' => $fingerprint]];
    }

    /**
     * A repeat under a key already used: the same answer for the same filing.
     *
     * @param  array<string, mixed>  $earlier
     */
    private static function again(array $earlier, string $fingerprint): JsonResponse
    {
        if (! is_string($earlier['fingerprint'] ?? null) || ! hash_equals($earlier['fingerprint'], $fingerprint) || ! is_array($earlier['answer'] ?? null)) {
            throw ValidationException::withMessages(['idempotency_key' => [__('api.filing.idempotency_reused')]]);
        }

        $response = response()->json($earlier['answer'], 201);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Keys in order at every level, lists left as they are. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private static function acceptablePin(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ReceiptPin::isAcceptable($value)) {
            $fail(__('api.filing.pin'));
        }
    }

    /**
     * Question keys like service.kind; answers a scalar, null, or a list of scalars.
     */
    private static function answers(string $attribute, mixed $value, Closure $fail): void
    {
        foreach ((array) $value as $key => $answer) {
            $scalars = is_array($answer) && array_is_list($answer) && array_filter($answer, fn (mixed $v): bool => ! is_scalar($v)) === [];
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_.]*$/', $key) !== 1 || ! ($answer === null || is_scalar($answer) || $scalars)) {
                $fail(__('validation.array', ['attribute' => $attribute]));

                return;
            }
        }
    }
}
