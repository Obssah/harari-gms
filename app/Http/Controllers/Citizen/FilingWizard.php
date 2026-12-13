<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\ProofOfWork;
use App\Actions\Intake\ReceiptSheet;
use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * File a grievance on the citizen site (screens A04, A06, A11, A13-A15;
 * issue #862; Q246), as POST /api/v1/cases does, with no script needed:
 *
 * 1. how to be known: anonymous, or confidential with a name, the person
 *    filed for and a contact for the receipt (A04, A06);
 * 2. what happened, in which language, and whether it is urgent (A11);
 * 3. a review with links back to each step, the privacy notice and a PIN
 *    (A13); sending it registers the case (A14);
 * 4. the receipt code, its notice tag and a PDF of both (A15).
 *
 * The draft is kept in the server-side session only, never in a cookie of
 * its own, and the PIN never: it is typed on the review step and sent at
 * once. The receipt is kept in the session for 30 minutes or until the
 * filer says it is saved, and the new case opens on the track pages with
 * the proof the filing gave. Sending counts towards the API's filing
 * route for the adaptive proof-of-work check, so the web is no way round
 * it.
 */
final class FilingWizard
{
    /** The session key of the draft. */
    public const DRAFT = 'citizen_filing';

    /** The session key of the receipt just given. */
    public const FILED = 'citizen_filed';

    /** The flash key that tells the review form to load the proof-of-work script. */
    public const CHECK = 'citizen_filing_check';

    /** How long the receipt stays on its page, in minutes. */
    public const RECEIPT_MINUTES = 30;

    public const MODES = ['anonymous', 'confidential'];

    public function how(Request $request): Response
    {
        return response()->view('citizen.filing.how', ['draft' => self::draft($request)]);
    }

    public function saveHow(Request $request): RedirectResponse
    {
        /** @var array{mode: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string} $input */
        $input = $request->validate([
            'mode' => ['required', Rule::in(self::MODES)],
            'name' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX, 'required_if:mode,confidential'],
            'represented' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'contact_channel' => ['nullable', Rule::in(['sms', 'email'])],
            'contact' => ['nullable', 'string', 'max:254'],
        ], [
            'name.required_if' => __('filing.how.name_needed'),
        ]);

        $draft = ['mode' => $input['mode']];
        if ($input['mode'] === 'confidential') {
            $channel = ($input['contact'] ?? null) === null ? null : ($input['contact_channel'] ?? null);
            $contact = $channel === null ? null : $input['contact'];
            try {
                new ConfidentialIdentity(
                    name: (string) ($input['name'] ?? ''),
                    representedPerson: $input['represented'] ?? null,
                    contactChannel: $channel,
                    contact: $contact,
                );
            } catch (InvalidArgumentException) {
                return redirect()->route('citizen.filing.how')->withErrors(['contact' => __('api.filing.identity')])->withInput();
            }
            $draft += ['name' => $input['name'] ?? null, 'represented' => $input['represented'] ?? null, 'contact_channel' => $channel, 'contact' => $contact];
        }

        self::put($request, $draft + array_intersect_key(self::draft($request), array_flip(['description', 'description_language', 'is_urgent'])));

        return redirect()->route(self::draft($request)['description'] ?? null ? 'citizen.filing.review' : 'citizen.filing.what');
    }

    public function what(Request $request): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (! isset($draft['mode'])) {
            return redirect()->route('citizen.filing.how');
        }

        return response()->view('citizen.filing.what', [
            'draft' => $draft,
            'languages' => Submission::TEXT_LANGUAGES,
            'max' => Submission::DESCRIPTION_MAX,
        ]);
    }

    public function saveWhat(Request $request): RedirectResponse
    {
        if (! isset(self::draft($request)['mode'])) {
            return redirect()->route('citizen.filing.how');
        }

        /** @var array{description: string, description_language: string, is_urgent?: ?string} $input */
        $input = $request->validate([
            'description' => ['required', 'string', 'max:'.Submission::DESCRIPTION_MAX],
            'description_language' => ['required', Rule::in(Submission::TEXT_LANGUAGES)],
            'is_urgent' => ['nullable', 'in:1'],
        ]);

        self::put($request, [
            'description' => $input['description'],
            'description_language' => $input['description_language'],
            'is_urgent' => ($input['is_urgent'] ?? null) === '1',
        ] + self::draft($request));

        return redirect()->route('citizen.filing.review');
    }

    public function review(Request $request): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (! isset($draft['mode'])) {
            return redirect()->route('citizen.filing.how');
        }
        if (! isset($draft['description'])) {
            return redirect()->route('citizen.filing.what');
        }

        return response()->view('citizen.filing.review', [
            'draft' => $draft,
            'checkNeeded' => (bool) $request->session()->get(self::CHECK, false),
        ]);
    }

    public function send(Request $request, RegisterCase $register, ProofOfWork $proofOfWork): RedirectResponse
    {
        $draft = self::draft($request);
        if (! isset($draft['mode'], $draft['description'], $draft['description_language'])) {
            return redirect()->route('citizen.filing.how');
        }

        /** @var array{pin: string} $input */
        $input = $request->validate([
            'consent' => ['accepted'],
            'pin' => ['required', 'string', 'max:'.ReceiptPin::MAX, 'confirmed', self::acceptablePin(...)],
        ], [
            'consent.accepted' => __('filing.review.consent_needed'),
            'pin.confirmed' => __('filing.review.pin_mismatch'),
        ]);

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('filing', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return redirect()->route('citizen.filing.review')->withErrors(['pin' => __('filing.review.check_needed')])->with(self::CHECK, true);
        }

        $confidential = $draft['mode'] === 'confidential'
            ? new ConfidentialIdentity(
                name: (string) ($draft['name'] ?? ''),
                representedPerson: $draft['represented'] ?? null,
                contactChannel: $draft['contact_channel'] ?? null,
                contact: $draft['contact'] ?? null,
            )
            : null;

        try {
            $case = $register->handle(new Submission(
                channel: 'web',
                locale: app()->getLocale(),
                description: $draft['description'],
                descriptionLanguage: $draft['description_language'],
                categoryId: null,
                questionnaireVersionId: null,
                incidentDate: null,
                woredaId: null,
                kebeleId: null,
                isUrgent: (bool) ($draft['is_urgent'] ?? false),
                answers: [],
            ), $input['pin'], $confidential);
        } catch (InvalidArgumentException|QueryException) {
            return redirect()->route('citizen.filing.review')->withErrors(['pin' => __('filing.review.failed')]);
        }

        $request->session()->regenerate();
        $request->session()->forget(self::DRAFT);
        $request->session()->put(self::FILED, [
            'receipt' => $case->receipt->display(),
            'reference' => $case->reference,
            'notice_tag' => $case->noticeTag,
            'until' => now()->addMinutes(self::RECEIPT_MINUTES)->getTimestamp(),
        ]);
        $request->session()->put(OpenTrackedReceipt::SESSION, [
            'proofs' => [$case->caseId => $case->proof],
            'expires_at' => $case->proofExpiresAt->getTimestamp(),
            'failed_since_open' => 0,
        ]);

        return redirect()->route('citizen.filing.receipt');
    }

    public function receipt(Request $request): Response|RedirectResponse
    {
        $filed = self::filed($request);
        if ($filed === null) {
            return redirect()->route('citizen.filing.how');
        }

        return response()->view('citizen.filing.receipt', ['filed' => $filed]);
    }

    /** The receipt and its notice tag as a PDF, from the session: the receipt never travels in a form. */
    public function sheet(Request $request, ReceiptSheet $sheet): SymfonyResponse
    {
        $filed = self::filed($request);
        $receipt = $filed === null ? null : ReceiptCode::fromInput($filed['receipt']);
        if ($filed === null || $receipt === null) {
            return redirect()->route('citizen.filing.how');
        }

        return response($sheet->pdf($receipt, $filed['notice_tag'], app()->getLocale()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="receipt.pdf"',
        ]);
    }

    /** The filer has saved the receipt, or starts again: forget the draft and the receipt. */
    public function done(Request $request): RedirectResponse
    {
        $request->session()->forget([self::DRAFT, self::FILED]);

        return redirect()->route('citizen.home');
    }

    /**
     * @return array{mode?: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string, description?: string, description_language?: string, is_urgent?: bool}
     */
    public static function draft(Request $request): array
    {
        /** @var array{mode?: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string, description?: string, description_language?: string, is_urgent?: bool}|null $draft */
        $draft = $request->session()->get(self::DRAFT);

        return is_array($draft) ? $draft : [];
    }

    /** @param array<string, mixed> $draft */
    private static function put(Request $request, array $draft): void
    {
        $request->session()->put(self::DRAFT, $draft);
    }

    /** @return array{receipt: string, reference: string, notice_tag: string, until: int}|null */
    private static function filed(Request $request): ?array
    {
        /** @var array{receipt: string, reference: string, notice_tag: string, until: int}|null $filed */
        $filed = $request->session()->get(self::FILED);
        if ($filed === null || $filed['until'] <= now()->getTimestamp()) {
            $request->session()->forget(self::FILED);

            return null;
        }

        return $filed;
    }

    private static function acceptablePin(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ReceiptPin::isAcceptable($value)) {
            $fail(__('api.filing.pin'));
        }
    }
}
