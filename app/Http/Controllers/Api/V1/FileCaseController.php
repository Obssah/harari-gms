<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Intake\FilingErrors;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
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
 */
final class FileCaseController
{
    public function __invoke(Request $request, RegisterCase $register): JsonResponse
    {
        /** @var array{identified?: bool, description: string, description_language: string, pin: string, category_id?: ?string, questionnaire_version_id?: ?string, incident_date?: ?string, woreda_id?: ?string, kebele_id?: ?string, is_urgent?: bool, answers?: array<string, scalar|list<scalar>|null>, confidential?: array{name: string, represented_person?: ?string, contact_channel?: ?string, contact?: ?string}} $input */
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
        ]);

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

        try {
            $case = $identified
                ? $register->handleIdentified($submission, $input['pin'], $request->bearerToken())
                : $register->handle($submission, $input['pin'], $confidential);
        } catch (NotSignedIn) {
            return NoStore::json(['message' => __('api.account.signed_out')], 401);
        } catch (QueryException $e) {
            // Answers that do not fit the questionnaire version (Q97).
            if (FilingErrors::answers($e) !== null) {
                throw ValidationException::withMessages(['answers' => [__('api.filing.answers')]]);
            }

            // A category the citizen site does not offer (Q98).
            if (FilingErrors::category($e) !== null) {
                throw ValidationException::withMessages(['category_id' => [__('api.filing.place')]]);
            }

            // An unknown woreda, kebele or category, or a kebele outside its woreda.
            if (in_array($e->getCode(), ['23503', '22023'], true)) {
                throw ValidationException::withMessages(['woreda_id' => [__('api.filing.place')]]);
            }

            throw $e;
        }

        return NoStore::json([
            'case_id' => $case->caseId,
            'reference' => $case->reference,
            'receipt' => $case->receipt->display(),
            'notice_tag' => $case->noticeTag,
            'proof' => $case->proof,
            'proof_expires_at' => $case->proofExpiresAt->format(DATE_RFC3339),
        ], 201);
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
