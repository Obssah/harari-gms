<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\CitizenFlags;
use App\Actions\Citizen\FilingQuestions;
use App\Actions\Citizen\ProofOfWork;
use App\Actions\Citizen\ReceiptCopies;
use App\Actions\Directory\CitizenDirectory;
use App\Actions\Intake\FilingErrors;
use App\Actions\Intake\ReceiptSheet;
use App\Actions\Intake\RegisterCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Evidence\EvidenceLimits;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\ContactAddress;
use App\Domain\Intake\FilingParty;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Intake\Submission;
use App\Http\Support\KeptWords;
use App\Http\Support\SentOnce;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * File a grievance on the citizen site (screens A04, A06, A11, A13-A15;
 * issue #862; Q246), as POST /api/v1/cases does, with no script needed.
 * The order of the steps is the redesign's (ADR-0042; audit F4, F5): the
 * filer's story first, who they are after it.
 *
 * 1. what happened, in which language, and whether it is urgent (A11);
 * 1a. what kind of grievance, optional, and the questions its category
 *    asks (A07, A08; issue #866; Q248; FilingTopic);
 * 2. where and when, both optional: a woreda or one of its kebeles, and
 *    the day by the Ethiopian calendar (A10; issue #864; Q247); and the
 *    office the grievance is about, also optional (A09; ADR-0035);
 * 2a. with an office, which official: one an administrator listed for
 *    filers, or "I don't know the name" with an optional hint (A09;
 *    issue #950). The official and their line manager are kept out of
 *    the case from the moment it is filed;
 * 3. how to be known: anonymous, or confidential with a name, the person
 *    filed for and a contact for the receipt (A04, A06), or, when signed
 *    in, under the account's own name (A05, A25; issue #886; Q258);
 * 4. a check of the answers, with links back to each step (A13);
 * 5. the privacy notice and a PIN; sending it registers the case (A14);
 * 6. the receipt code, its notice tag and a PDF of both (A15).
 *
 * The draft is kept in the server-side session only, never in a cookie of
 * its own, and the PIN never: it is typed on the last step and sent at
 * once, which is why that step comes after the check and not before it.
 * The receipt is kept in the session for 30 minutes or until the filer
 * says it is saved, and the new case opens on the track pages with the
 * proof the filing gave. Sending counts towards the API's filing route
 * for the adaptive proof-of-work check, so the web is no way round it.
 */
final class FilingWizard
{
    /** The session key of the draft. */
    public const DRAFT = 'citizen_filing';

    /** The session key of the receipt just given. */
    public const FILED = 'citizen_filed';

    /** The flash key that tells the send form to load the proof-of-work script. */
    public const CHECK = 'citizen_filing_check';

    /** How long the receipt stays on its page, in minutes. */
    public const RECEIPT_MINUTES = 30;

    /** Where a sent form leaves its receipt for a repeat of it. */
    private const SENT = 'citizen-filing';

    public const MODES = ['anonymous', 'confidential'];

    /** The way of filing offered only while signed in (issue #886; Q258). */
    public const IDENTIFIED = 'identified';

    /** How many Ethiopian years back the date may go. */
    public const YEARS_BACK = 5;

    /** The steps before the check, in order, by route name. */
    public const STEPS = ['what', 'kind', 'questions', 'where', 'official', 'how'];

    /** The first step: where a filer with nothing to show is sent. */
    public const START = 'citizen.filing.what';

    /** The choice on the official step for "I don't know the name, or they are not in the list". */
    public const UNKNOWN_OFFICIAL = 'unknown';

    public function how(Request $request, AccountSessions $sessions): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::before($draft, 'how')) !== null) {
            return redirect()->route($before);
        }

        return response()->view('citizen.filing.how', [
            'draft' => $draft,
            'signedIn' => SignedInAccount::token($request, $sessions) !== null,
        ]);
    }

    public function saveHow(Request $request, AccountSessions $sessions): RedirectResponse
    {
        $modes = SignedInAccount::token($request, $sessions) === null ? self::MODES : [...self::MODES, self::IDENTIFIED];

        /** @var array{mode: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string} $input */
        $input = $request->validate([
            'mode' => ['required', Rule::in($modes)],
            'name' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX, 'required_if:mode,confidential'],
            'represented' => ['nullable', 'string', 'max:'.ConfidentialIdentity::NAME_MAX],
            'contact_channel' => ['nullable', Rule::in(['sms', 'email'])],
            'contact' => ['nullable', 'string', 'max:254'],
        ], [
            'name.required_if' => __('filing.how.name_needed'),
            'mode.in' => __('filing.how.signed_out'),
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

        self::put($request, $draft + array_diff_key(self::draft($request), array_flip(['mode', 'name', 'represented', 'contact_channel', 'contact'])));

        return redirect()->route(self::next(self::draft($request)));
    }

    public function what(Request $request, CitizenFlags $flags): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::before($draft, 'what')) !== null) {
            return redirect()->route($before);
        }

        return response()->view('citizen.filing.what', [
            'draft' => $draft,
            'languages' => Submission::TEXT_LANGUAGES,
            'max' => Submission::DESCRIPTION_MAX,
            // No sound is held before the case exists: a voice note goes on the case page (ADR-0038; Q286).
            'voiceNotes' => $flags->on(CitizenFlags::VOICE_NOTES),
            'voiceMinutes' => intdiv(EvidenceLimits::MAX_VOICE_NOTE_SECONDS, 60),
        ]);
    }

    public function saveWhat(Request $request): RedirectResponse
    {
        if (($before = self::before(self::draft($request), 'what')) !== null) {
            // The draft ended with the session: give back what was typed (Q266).
            KeptWords::flash($request);

            return redirect()->route($before);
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

        return redirect()->route(self::next(self::draft($request)));
    }

    public function where(Request $request, CitizenDirectory $directory, EthiopianCalendar $calendar, FilingQuestions $questions): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::before($draft, 'where')) !== null) {
            return redirect()->route($before);
        }

        $date = isset($draft['incident_date']) ? $calendar->toEthiopian(new DateTimeImmutable($draft['incident_date'])) : null;
        $today = $calendar->toEthiopian(CarbonImmutable::now(EthiopianCalendar::timezone()));

        return response()->view('citizen.filing.where', [
            'draft' => $draft,
            'woredas' => self::woredas($directory),
            'place' => isset($draft['kebele_id']) ? 'K:'.$draft['kebele_id'] : (isset($draft['woreda_id']) ? 'W:'.$draft['woreda_id'] : ''),
            'day' => $date?->day,
            'month' => $date?->month,
            'year' => $date?->year,
            'years' => range($today->year, $today->year - self::YEARS_BACK),
            'offices' => $questions->offices(app()->getLocale()),
            'office' => $draft['party_office_id'] ?? '',
        ]);
    }

    public function saveWhere(Request $request, CitizenDirectory $directory, EthiopianCalendar $calendar, FilingQuestions $questions): RedirectResponse
    {
        if (($before = self::before(self::draft($request), 'where')) !== null) {
            KeptWords::flash($request);

            return redirect()->route($before);
        }

        /** @var array{place?: ?string, office?: ?string, day?: ?string, month?: ?string, year?: ?string} $input */
        $input = $request->validate([
            'place' => ['nullable', 'string', 'max:80'],
            'office' => ['nullable', 'string', 'max:80'],
            'day' => ['nullable', 'integer', 'between:1,30'],
            'month' => ['nullable', 'integer', 'between:1,13'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
        ]);

        // A place is a woreda (W:id) or a kebele (K:id) from the list, or nothing.
        [$woredaId, $kebeleId] = [null, null];
        $place = (string) ($input['place'] ?? '');
        foreach (self::woredas($directory) as $woreda) {
            if ($place === 'W:'.$woreda['id']) {
                $woredaId = $woreda['id'];
            }
            foreach ($woreda['kebeles'] as $kebele) {
                if ($place === 'K:'.$kebele['id']) {
                    [$woredaId, $kebeleId] = [$woreda['id'], $kebele['id']];
                }
            }
        }
        if ($place !== '' && $woredaId === null) {
            return redirect()->route('citizen.filing.where')->withErrors(['place' => __('api.filing.place')])->withInput();
        }

        // The office it is about: one from the list, or none (A09).
        $office = (string) ($input['office'] ?? '');
        if ($office !== '' && self::officeName($questions->offices(app()->getLocale()), $office) === null) {
            return redirect()->route('citizen.filing.where')->withErrors(['office' => __('filing.who.office_unknown')])->withInput();
        }

        // A day is all three parts, or none; a real Ethiopian date, not after today in Addis Ababa.
        $parts = [$input['day'] ?? null, $input['month'] ?? null, $input['year'] ?? null];
        $given = count(array_filter($parts, fn (mixed $part): bool => $part !== null && $part !== ''));
        $incidentDate = null;
        if ($given > 0) {
            try {
                if ($given < 3 || (int) $parts[0] > EthiopianCalendar::daysInMonth((int) $parts[2], (int) $parts[1])) {
                    throw new InvalidArgumentException('Not a whole Ethiopian date.');
                }
                $gregorian = $calendar->toGregorian((int) $parts[2], (int) $parts[1], (int) $parts[0]);
            } catch (InvalidArgumentException) {
                return redirect()->route('citizen.filing.where')->withErrors(['day' => __('filing.where.date_invalid')])->withInput();
            }
            if ($gregorian->format('Y-m-d') > CarbonImmutable::now(EthiopianCalendar::timezone())->format('Y-m-d')) {
                return redirect()->route('citizen.filing.where')->withErrors(['day' => __('filing.where.date_future')])->withInput();
            }
            $incidentDate = $gregorian->format('Y-m-d');
        }

        // Another office, or none, needs the official chosen again.
        $draft = self::draft($request);
        if (($draft['party_office_id'] ?? '') !== $office) {
            unset($draft['party_official_id'], $draft['party_hint'], $draft['official_done']);
        }

        self::put($request, [
            'woreda_id' => $woredaId,
            'kebele_id' => $kebeleId,
            'incident_date' => $incidentDate,
            'party_office_id' => $office === '' ? null : $office,
            'where_done' => true,
        ] + $draft);

        return redirect()->route(self::next(self::draft($request)));
    }

    /** Which official at the chosen office, or "I don't know the name" (A09; issue #950). */
    public function official(Request $request, CitizenDirectory $directory, FilingQuestions $questions): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::before($draft, 'official')) !== null) {
            return redirect()->route($before);
        }
        $locale = app()->getLocale();
        $office = isset($draft['party_office_id']) ? self::officeName($questions->offices($locale), $draft['party_office_id']) : null;
        if ($office === null) {
            return redirect()->route('citizen.filing.where');
        }

        return response()->view('citizen.filing.official', [
            'draft' => $draft,
            'office' => $office,
            'officials' => self::officialsAt($directory, $draft['party_office_id'] ?? '', $locale),
            'chosen' => $draft['party_official_id'] ?? (isset($draft['official_done']) ? self::UNKNOWN_OFFICIAL : ''),
            'hintMax' => FilingParty::HINT_MAX,
        ]);
    }

    public function saveOfficial(Request $request, CitizenDirectory $directory): RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::before($draft, 'official')) !== null) {
            KeptWords::flash($request);

            return redirect()->route($before);
        }
        if (! isset($draft['party_office_id'])) {
            return redirect()->route('citizen.filing.where');
        }

        $request->validate([
            'official' => ['required', 'string', 'max:80'],
            'hint' => ['nullable', 'string', 'max:'.FilingParty::HINT_MAX],
        ], [
            'official.required' => __('filing.official.choose'),
            'hint.max' => __('api.filing.party_hint'),
        ]);

        $official = $request->string('official')->toString();
        $hint = trim($request->string('hint')->toString());
        if ($official !== self::UNKNOWN_OFFICIAL) {
            $listed = array_column(self::officialsAt($directory, $draft['party_office_id'], app()->getLocale()), 'id');
            if (! in_array($official, $listed, true)) {
                return redirect()->route('citizen.filing.official')->withErrors(['official' => __('api.filing.party')])->withInput();
            }
            if ($hint !== '') {
                return redirect()->route('citizen.filing.official')->withErrors(['hint' => __('api.filing.party_hint')])->withInput();
            }
        }

        self::put($request, [
            'party_official_id' => $official === self::UNKNOWN_OFFICIAL ? null : $official,
            'party_hint' => $hint === '' ? null : $hint,
            'official_done' => true,
        ] + self::draft($request));

        return redirect()->route(self::next(self::draft($request)));
    }

    public function review(Request $request, CitizenDirectory $directory, FilingQuestions $questions, LetterComposer $composer): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::next($draft)) !== 'citizen.filing.review') {
            return redirect()->route($before);
        }
        $locale = app()->getLocale();
        if (! isset($draft['send_key'])) {
            $draft['send_key'] = SentOnce::key();
            self::put($request, $draft);
        }

        return response()->view('citizen.filing.review', [
            'draft' => $draft,
            'sendKey' => $draft['send_key'],
            'category' => isset($draft['category_id']) ? $questions->categoryName($draft['category_id'], $locale) : null,
            'answers' => FilingTopic::describe($draft, $questions, $composer, $locale),
            'place' => self::placeName(self::woredas($directory), $draft['woreda_id'] ?? null, $draft['kebele_id'] ?? null),
            'day' => isset($draft['incident_date']) ? $composer->day($draft['incident_date'], app()->getLocale()) : null,
            'office' => isset($draft['party_office_id']) ? self::officeName($questions->offices($locale), $draft['party_office_id']) : null,
            'official' => self::officialName($directory, $draft, $locale),
        ]);
    }

    /** The last step (A14): the privacy notice, the PIN typed twice, and the one button that sends. */
    public function pin(Request $request): Response|RedirectResponse
    {
        $draft = self::draft($request);
        if (($before = self::next($draft)) !== 'citizen.filing.review') {
            return redirect()->route($before);
        }
        if (! isset($draft['send_key'])) {
            $draft['send_key'] = SentOnce::key();
            self::put($request, $draft);
        }

        return response()->view('citizen.filing.pin', [
            'sendKey' => $draft['send_key'],
            'checkNeeded' => (bool) $request->session()->get(self::CHECK, false),
        ]);
    }

    public function send(Request $request, RegisterCase $register, ProofOfWork $proofOfWork, ReceiptCopies $copies, AccountSessions $sessions): RedirectResponse
    {
        // The same form again, because the answer to the first one was lost: the same receipt, not a second case (A14; Q270).
        $key = $request->input('send_key');
        $pin = $request->input('pin');
        if (SentOnce::valid($key) && is_string($pin) && ($earlier = SentOnce::earlier(self::SENT, $key)) !== null) {
            return self::again($request, $earlier, $key, $pin);
        }

        $draft = self::draft($request);
        if (($before = self::next($draft)) !== 'citizen.filing.review' || ! isset($draft['mode'], $draft['description'], $draft['description_language'])) {
            return redirect()->route($before);
        }
        if (! SentOnce::valid($key) || ! isset($draft['send_key']) || ! hash_equals($draft['send_key'], $key)) {
            return redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.page_old')]);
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
            return redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.check_needed')])->with(self::CHECK, true);
        }

        $confidential = $draft['mode'] === 'confidential'
            ? new ConfidentialIdentity(
                name: (string) ($draft['name'] ?? ''),
                representedPerson: $draft['represented'] ?? null,
                contactChannel: $draft['contact_channel'] ?? null,
                contact: $draft['contact'] ?? null,
            )
            : null;

        // Under the account's name only while the sign-in lasts; otherwise back to that step.
        $token = null;
        if ($draft['mode'] === self::IDENTIFIED && ($token = SignedInAccount::token($request, $sessions)) === null) {
            return redirect()->route('citizen.filing.how')->withErrors(['mode' => __('filing.how.signed_out')]);
        }

        $submission = new Submission(
            channel: 'web',
            locale: app()->getLocale(),
            description: $draft['description'],
            descriptionLanguage: $draft['description_language'],
            categoryId: $draft['category_id'] ?? null,
            questionnaireVersionId: $draft['version_id'] ?? null,
            incidentDate: isset($draft['incident_date']) ? new DateTimeImmutable($draft['incident_date']) : null,
            woredaId: $draft['woreda_id'] ?? null,
            kebeleId: $draft['kebele_id'] ?? null,
            isUrgent: (bool) ($draft['is_urgent'] ?? false),
            answers: $draft['answers'] ?? [],
            party: isset($draft['party_office_id'])
                ? new FilingParty($draft['party_office_id'], $draft['party_official_id'] ?? null, $draft['party_hint'] ?? null)
                : null,
        );

        return SentOnce::run(
            self::SENT,
            $key,
            self::RECEIPT_MINUTES * 60,
            config()->integer('gms.sent_once_wait_seconds', 20),
            fn (): array => $this->file($request, $register, $copies, $submission, $input['pin'], $confidential, $token, $key),
            fn (array $earlier): RedirectResponse => self::again($request, $earlier, $key, $input['pin']),
            fn (): RedirectResponse => redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.still_sending')]),
        );
    }

    /**
     * Files the grievance, and returns the answer and what a repeat of the same form gets back.
     *
     * @return array{0: RedirectResponse, 1: array<string, mixed>|null}
     */
    private function file(Request $request, RegisterCase $register, ReceiptCopies $copies, Submission $submission, string $pin, ?ConfidentialIdentity $confidential, ?string $token, string $key): array
    {
        try {
            $case = $token !== null
                ? $register->handleIdentified($submission, $pin, $token)
                : $register->handle($submission, $pin, $confidential);
        } catch (NotSignedIn) {
            return [redirect()->route('citizen.filing.how')->withErrors(['mode' => __('filing.how.signed_out')]), null];
        } catch (QueryException $e) {
            // The category was closed, or its questions changed, since the filer chose: back to that step.
            if (FilingErrors::category($e) !== null) {
                return [redirect()->route('citizen.filing.kind')->withErrors(['category' => __('filing.kind.changed')]), null];
            }
            if (FilingErrors::answers($e) !== null) {
                return [redirect()->route('citizen.filing.questions')->withErrors(['answers' => __('filing.questions.changed')]), null];
            }
            // The office or official was taken off the list since the filer chose (Q276).
            if (FilingErrors::party($e) !== null) {
                return [redirect()->route('citizen.filing.where')->withErrors(['office' => __('filing.who.changed')]), null];
            }

            return [redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.failed')]), null];
        } catch (InvalidArgumentException) {
            return [redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.failed')]), null];
        }

        // A confidential filer who gave a phone or email asked for the receipt there (A04; Q256): one copy.
        $copied = null;
        if ($confidential !== null && $confidential->contactChannel !== null && $confidential->contact !== null) {
            try {
                $copies->request($case->caseId, $case->proof, $case->receipt->display(), $confidential->contactChannel, $confidential->contact);
                $copied = $confidential->contactChannel;
            } catch (CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException) {
                // The receipt screen offers the copy again.
            }
        }

        $sent = [
            'filed' => [
                'case_id' => $case->caseId,
                'receipt' => $case->receipt->display(),
                'reference' => $case->reference,
                'notice_tag' => $case->noticeTag,
                'until' => now()->addMinutes(self::RECEIPT_MINUTES)->getTimestamp(),
            ] + ($copied === null ? [] : ['copied' => $copied]) + ($submission->party?->officialId === null ? [] : ['excluded' => true]) + ($token === null ? [] : ['account' => true]),
            'tracked' => [
                'proofs' => [$case->caseId => $case->proof],
                'expires_at' => $case->proofExpiresAt->getTimestamp(),
                'failed_since_open' => 0,
            ],
        ];

        return [self::land($request, $sent), $sent + ['pin' => self::pinHash($key, $pin)]];
    }

    /**
     * A repeat of a form already sent: the same receipt, if the PIN is the same one.
     *
     * @param  array<string, mixed>  $earlier
     */
    private static function again(Request $request, array $earlier, string $key, string $pin): RedirectResponse
    {
        if (! is_string($earlier['pin'] ?? null) || ! hash_equals($earlier['pin'], self::pinHash($key, $pin))) {
            return redirect()->route('citizen.filing.pin')->withErrors(['pin' => __('filing.review.page_old')]);
        }

        return self::land($request, $earlier);
    }

    /**
     * Shows the receipt: a fresh session that holds it, and the case open to follow.
     *
     * @param  array<string, mixed>  $sent
     */
    private static function land(Request $request, array $sent): RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->forget(self::DRAFT);
        $request->session()->put(self::FILED, $sent['filed'] ?? null);
        $request->session()->put(OpenTrackedReceipt::SESSION, $sent['tracked'] ?? null);

        return redirect()->route('citizen.filing.receipt');
    }

    private static function pinHash(string $key, string $pin): string
    {
        return hash('sha256', $key."\0".$pin);
    }

    public function receipt(Request $request): Response|RedirectResponse
    {
        $filed = self::filed($request);
        if ($filed === null) {
            return redirect()->route(self::START);
        }

        return response()->view('citizen.filing.receipt', ['filed' => $filed, 'copyChannels' => ContactAddress::CHANNELS]);
    }

    /** The receipt and its notice tag as a PDF, from the session: the receipt never travels in a form. */
    public function sheet(Request $request, ReceiptSheet $sheet): SymfonyResponse
    {
        $filed = self::filed($request);
        $receipt = $filed === null ? null : ReceiptCode::fromInput($filed['receipt']);
        if ($filed === null || $receipt === null) {
            return redirect()->route(self::START);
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
     * @return array{mode?: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string, description?: string, description_language?: string, is_urgent?: bool, category_id?: ?string, version_id?: ?string, answers?: array<string, string|bool>, kind_done?: bool, questions_done?: bool, woreda_id?: ?string, kebele_id?: ?string, incident_date?: ?string, where_done?: bool, party_office_id?: ?string, party_official_id?: ?string, party_hint?: ?string, official_done?: bool, send_key?: string}
     */
    public static function draft(Request $request): array
    {
        /** @var array{mode?: string, name?: ?string, represented?: ?string, contact_channel?: ?string, contact?: ?string, description?: string, description_language?: string, is_urgent?: bool, category_id?: ?string, version_id?: ?string, answers?: array<string, string|bool>, kind_done?: bool, questions_done?: bool, woreda_id?: ?string, kebele_id?: ?string, incident_date?: ?string, where_done?: bool, party_office_id?: ?string, party_official_id?: ?string, party_hint?: ?string, official_done?: bool, send_key?: string}|null $draft */
        $draft = $request->session()->get(self::DRAFT);

        return is_array($draft) ? $draft : [];
    }

    /**
     * The active woredas with their kebeles, in the page's language.
     *
     * @return list<array{id: string, name: string, lang: string, kebeles: list<array{id: string, name: string, lang: string}>}>
     */
    private static function woredas(CitizenDirectory $directory): array
    {
        $woredas = [];
        foreach ($directory->geography(app()->getLocale()) as $row) {
            $woredas[$row->woreda_id] ??= ['id' => $row->woreda_id, 'name' => $row->woreda_name, 'lang' => $row->woreda_name_lang, 'kebeles' => []];
            if ($row->kebele_id !== null && $row->kebele_name !== null) {
                $woredas[$row->woreda_id]['kebeles'][] = ['id' => $row->kebele_id, 'name' => $row->kebele_name, 'lang' => $row->kebele_name_lang ?? $row->woreda_name_lang];
            }
        }

        return array_values($woredas);
    }

    /**
     * The chosen place as the review names it, with its language.
     *
     * @param  list<array{id: string, name: string, lang: string, kebeles: list<array{id: string, name: string, lang: string}>}>  $woredas
     * @return array{name: string, lang: string}|null
     */
    private static function placeName(array $woredas, ?string $woredaId, ?string $kebeleId): ?array
    {
        foreach ($woredas as $woreda) {
            if ($woreda['id'] !== $woredaId) {
                continue;
            }
            foreach ($woreda['kebeles'] as $kebele) {
                if ($kebele['id'] === $kebeleId) {
                    return ['name' => $kebele['name'].', '.$woreda['name'], 'lang' => $kebele['lang']];
                }
            }

            return ['name' => $woreda['name'], 'lang' => $woreda['lang']];
        }

        return null;
    }

    /**
     * The office's name with its language, if it is one a filer may name.
     *
     * @param  list<array{name: ?string, lang: ?string, offices: list<array{id: string, name: string, lang: string}>}>  $groups
     * @return array{name: string, lang: string}|null
     */
    private static function officeName(array $groups, string $officeId): ?array
    {
        foreach ($groups as $group) {
            foreach ($group['offices'] as $office) {
                if ($office['id'] === $officeId) {
                    return ['name' => $office['name'], 'lang' => $office['lang']];
                }
            }
        }

        return null;
    }

    /**
     * The officials listed for filers at one office, the most senior first.
     *
     * @return list<array{id: string, name: string, title: string, title_lang: string}>
     */
    private static function officialsAt(CitizenDirectory $directory, string $officeId, string $locale): array
    {
        $officials = [];
        foreach ($directory->listedOfficials($locale) as $row) {
            if ($row->office_id === $officeId) {
                $officials[] = ['id' => $row->id, 'name' => $row->display_name, 'title' => $row->position_title, 'title_lang' => $row->position_title_lang];
            }
        }

        return $officials;
    }

    /**
     * The official chosen, as the review names them; null when none was.
     *
     * @param  array<string, mixed>  $draft
     * @return array{name: string, title: string, title_lang: string}|null
     */
    private static function officialName(CitizenDirectory $directory, array $draft, string $locale): ?array
    {
        $officeId = $draft['party_office_id'] ?? null;
        $officialId = $draft['party_official_id'] ?? null;
        if (! is_string($officeId) || ! is_string($officialId)) {
            return null;
        }
        foreach (self::officialsAt($directory, $officeId, $locale) as $official) {
            if ($official['id'] === $officialId) {
                return ['name' => $official['name'], 'title' => $official['title'], 'title_lang' => $official['title_lang']];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $draft */
    public static function put(Request $request, array $draft): void
    {
        $request->session()->put(self::DRAFT, $draft);
    }

    /**
     * The route of the first step the draft has not done, or the check.
     *
     * @param  array<string, mixed>  $draft
     */
    public static function next(array $draft): string
    {
        return self::before($draft, null) ?? 'citizen.filing.review';
    }

    /**
     * The route of the first step before $step that the draft has not
     * done, or null when they are all done.
     *
     * @param  array<string, mixed>  $draft
     */
    public static function before(array $draft, ?string $step): ?string
    {
        foreach (self::STEPS as $earlier) {
            if ($earlier === $step) {
                return null;
            }
            $done = match ($earlier) {
                'how' => isset($draft['mode']),
                'what' => isset($draft['description']),
                'kind' => isset($draft['kind_done']),
                'questions' => ! isset($draft['version_id']) || isset($draft['questions_done']),
                'official' => ! isset($draft['party_office_id']) || isset($draft['official_done']),
                default => isset($draft['where_done']),
            };
            if (! $done) {
                return 'citizen.filing.'.$earlier;
            }
        }

        return null;
    }

    /**
     * The receipt in this session while it is shown, the channel of a copy
     * asked for (ReceiptCopyRequest), and whether it was filed under the
     * signed-in account.
     *
     * @return array{case_id: string, receipt: string, reference: string, notice_tag: string, until: int, copied?: string, excluded?: true, account?: true}|null
     */
    public static function filed(Request $request): ?array
    {
        /** @var array{case_id: string, receipt: string, reference: string, notice_tag: string, until: int, copied?: string, excluded?: true, account?: true}|null $filed */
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
