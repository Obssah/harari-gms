<?php

use App\Actions\Cases\CloseEarly;
use App\Actions\Letters\IssueLetters;
use App\Actions\Messaging\LintNoticeTemplates;
use App\Domain\Cases\ClosureReason;
use App\Domain\Messaging\TemplateProblem;
use App\Models\StaffUser;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use App\Support\Messaging\TemplateLinter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Letters, part b: the worker composes the due letters from the D08
| templates in force and issues them (C15, E04; issue #274; Q103).
| Synthetic staff, cases, referrals and texts only; the Amharic texts are
| drafts for review, and no Harari text is made up here.
*/

const LTI_EXPLANATION = 'Synthetic placeholder: ቅሬታዎ ወደ ሌላ ተቋም ተልኳል።';

function ltiStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A case in $locale, moved to $state as a transition would. */
function ltiCase(string $reference, ?string $locale, string $state = 'registered', ?string $closure = null): string
{
    $case = test()->case($reference, null);
    DB::update('UPDATE cases.cases SET locale = ? WHERE id = ?', [$locale, $case]);
    if ($state !== 'registered') {
        ltiForce($case, $state, $closure);
    }

    return $case;
}

function ltiForce(string $case, string $state, ?string $closure = null): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, closure_reason = ?, closed_at = CASE WHEN ? = 'closed' THEN clock_timestamp() END, state_changed_at = clock_timestamp() WHERE id = ?",
        [$state, $closure, $state, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/**
 * Runs the worker's issue run as gms_worker, then reads, as the owner, what
 * it left: [the run's counts, the case's letters with their content].
 *
 * @return array{0: array{claimed: int, issued: int, failed: int}, 1: list<object>}
 */
function ltiRun(string $case): array
{
    return test()->asRole('gms_worker', null, function () use ($case): array {
        $result = app(IssueLetters::class)->handle();
        DB::statement('RESET ROLE');

        return [$result, DB::select(
            'SELECT status, locale, content::text AS content, content_sha256 FROM cases.letters WHERE case_id = ? ORDER BY occasion_at, id',
            [$case],
        )];
    });
}

/** @return array<string, mixed> */
function ltiContent(object $letter): array
{
    return json_decode((string) $letter->content, true);
}

/** How a letter writes a local day: the Ethiopian date, the Gregorian beside it. */
function ltiDay(string $day, string $locale): string
{
    $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, EthiopianCalendar::timezone());
    $calendar = app(EthiopianCalendar::class);

    return __('calendar.dual', ['primary' => $calendar->formatEthiopian($date, $locale), 'secondary' => $calendar->formatGregorian($date, $locale)], $locale);
}

/** A fixed letter text from the language file, filled in. */
function ltiText(string $key, string $locale, array $values = []): string
{
    $line = app('translator')->get($key, [], $locale, false);

    return strtr($line, array_combine(array_map(fn (string $k): string => ":{$k}", array_keys($values)), $values));
}

/** Empties a Harari text of the language file for this test, so that its fallback shows (i18n.md §2). */
function ltiNoHarari(string $key): void
{
    $translator = app('translator');
    $translator->load('*', '*', 'har');
    $loaded = (fn () => $this->loaded)->call($translator);
    $loaded['*']['*']['har'][$key] = '';
    $translator->setLoaded($loaded);
}

function ltiDayOf(string $case, string $sql = 'state_changed_at'): string
{
    return (string) DB::scalar("SELECT sla.local_day({$sql})::text FROM cases.cases c WHERE c.id = ?", [$case]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lti');
    $this->approver = $this->staff('Approver Lti');
    $this->triage = ltiStaff('Triage Lti', 'triage_officer');
    $this->supervisor = ltiStaff('Supervisor Lti', 'supervisor');
});

it('issues a due letter as the worker, from the texts in force, frozen with its hash', function () {
    $case = ltiCase('HR-2026-LTI01', 'en', 'awaiting_citizen');
    ltiForce($case, 'closed', 'no_response');
    $day = ltiDayOf($case);

    [$result, $letters] = ltiRun($case);

    expect($result)->toBe(['claimed' => 1, 'issued' => 1, 'failed' => 0])
        ->and(count($letters))->toBe(1)
        ->and($letters[0]->status)->toBe('issued')
        ->and($letters[0]->locale)->toBe('en')
        ->and($letters[0]->content_sha256)->toBe(hash('sha256', $letters[0]->content))
        ->and(ltiContent($letters[0]))->toEqual([
            'reference' => 'HR-2026-LTI01',
            'kind' => 't20',
            'locale' => 'en',
            'dated' => $day,
            'date_text' => ltiDay($day, 'en'),
            'paragraphs' => [
                ['text' => 'This letter is about your grievance HR-2026-LTI01. It was written on '.ltiDay($day, 'en').'.', 'lang' => 'en'],
                ['text' => 'Your case was closed because we did not hear back from you in time. If you still need help, you can file again.', 'lang' => 'en'],
                ['text' => 'Keep this letter. The code printed on it lets anyone check that it is genuine.', 'lang' => 'en'],
            ],
        ])
        ->and(ltiContent($letters[0])['paragraphs'][0]['text'])->toContain(' EC');
});

it('writes a Harari letter in the Harari texts in force, and says which paragraphs fall back to Amharic', function () {
    // The opening has no Harari here, so it falls back; the closing has only a draft template, so its language file text is used.
    ltiNoHarari('letter.opening');
    $case = ltiCase('HR-2026-LTI02', 'har', 'awaiting_citizen');
    ltiForce($case, 'closed', 'no_response');
    $day = ltiDayOf($case);
    DB::insert(
        "INSERT INTO config.message_templates (template, locale, version, text, status, saved_by, approved_by, approved_at)
         VALUES ('letter.t20', 'har', 1, 'Synthetic placeholder: Harari closing text.', 'approved', ?, ?, now()),
                ('letter.closing', 'har', 1, 'Synthetic placeholder: a Harari draft.', 'draft', ?, NULL, NULL),
                ('letter.closing', 'am', 1, 'Synthetic placeholder: an approved Amharic closing.', 'approved', ?, ?, now())",
        [$this->granter, $this->approver, $this->granter, $this->granter, $this->approver],
    );

    [, $letters] = ltiRun($case);

    expect($letters[0]->locale)->toBe('har')
        ->and(ltiContent($letters[0])['locale'])->toBe('har')
        ->and(ltiContent($letters[0])['paragraphs'])->toBe([
            ['lang' => 'am', 'text' => ltiText('letter.opening', 'am', ['reference' => 'HR-2026-LTI02', 'date' => ltiDay($day, 'har')])],
            ['lang' => 'har', 'text' => 'Synthetic placeholder: Harari closing text.'],
            ['lang' => 'har', 'text' => ltiText('letter.closing', 'har')],
        ]);
});

it('writes a T4 letter: the referral in the letter language, what the office wrote as written, and the last day to appeal', function () {
    $referral = (string) DB::scalar("INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-LTI1', 'ombudsman', 'Synthetic ombudsman', 'Synthetic: call 0000', 'Synthetic: weekdays') RETURNING id");
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.referral_destinations', ?, 'name', 'am', 'Synthetic placeholder: እንባ ጠባቂ', 'Synthetic ombudsman', 'approved', ?, ?, now()),
                ('directory.referral_destinations', ?, 'hours', 'am', 'Synthetic placeholder: ከሰኞ እስከ ዓርብ', 'Synthetic: weekdays', 'approved', ?, ?, now())",
        [$referral, $this->granter, $this->approver, $referral, $this->granter, $this->approver],
    );
    $redirected = ltiCase('HR-2026-LTI03', 'am');
    app(CloseEarly::class)->handle($this->triage, $redirected, 'triage_officer', ClosureReason::Redirected, 'outside_mandate', 'R-LTI1', LTI_EXPLANATION);
    $refused = ltiCase('HR-2026-LTI04', 'am');
    app(CloseEarly::class)->handle($this->triage, $refused, 'triage_officer', ClosureReason::NotAccepted, 'not_a_grievance', null, LTI_EXPLANATION);
    // A referral with no opening hours, and no explanation.
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact) VALUES ('R-LTI2', 'court', 'Synthetic court', 'Synthetic: write to the registry')");
    $quiet = ltiCase('HR-2026-LTI05', 'am');
    app(CloseEarly::class)->handle($this->triage, $quiet, 'triage_officer', ClosureReason::Redirected, 'outside_mandate', 'R-LTI2', null);

    [$result] = ltiRun($redirected);
    expect($result)->toBe(['claimed' => 3, 'issued' => 3, 'failed' => 0]);
    // As the owner, now issued for keeps: the run above rolled back.
    app(IssueLetters::class)->handle();
    $paragraphs = fn (string $case): array => json_decode((string) DB::scalar('SELECT content::text FROM cases.letters WHERE case_id = ?', [$case]), true)['paragraphs'];
    $day = fn (string $case): string => ltiDay(ltiDayOf($case), 'am');
    $appealBy = fn (string $case): string => ltiDay(ltiDayOf($case, 'c.closed_at + cases.appeal_window(c)'), 'am');

    expect($paragraphs($redirected))->toBe([
        ['lang' => 'am', 'text' => ltiText('letter.opening', 'am', ['reference' => 'HR-2026-LTI03', 'date' => $day($redirected)])],
        ['lang' => 'am', 'text' => ltiText('letter.t4.redirected', 'am', ['referral' => 'Synthetic placeholder: እንባ ጠባቂ', 'contact' => 'Synthetic: call 0000'])],
        ['lang' => 'am', 'text' => ltiText('letter.t4.referral_hours', 'am', ['hours' => 'Synthetic placeholder: ከሰኞ እስከ ዓርብ'])],
        ['lang' => 'am', 'text' => ltiText('letter.reasons', 'am')],
        ['lang' => 'am', 'text' => LTI_EXPLANATION],
        ['lang' => 'am', 'text' => ltiText('letter.appeal_by', 'am', ['date' => $appealBy($redirected)])],
        ['lang' => 'am', 'text' => ltiText('letter.closing', 'am')],
    ])
        ->and(array_column($paragraphs($refused), 'text'))->toBe([
            ltiText('letter.opening', 'am', ['reference' => 'HR-2026-LTI04', 'date' => $day($refused)]),
            ltiText('letter.t4.not_accepted', 'am'),
            ltiText('letter.reasons', 'am'),
            LTI_EXPLANATION,
            ltiText('letter.appeal_by', 'am', ['date' => $appealBy($refused)]),
            ltiText('letter.closing', 'am'),
        ])
        ->and(array_column($paragraphs($quiet), 'text'))->toBe([
            ltiText('letter.opening', 'am', ['reference' => 'HR-2026-LTI05', 'date' => $day($quiet)]),
            ltiText('letter.t4.redirected', 'am', ['referral' => 'Synthetic court', 'contact' => 'Synthetic: write to the registry']),
            ltiText('letter.appeal_by', 'am', ['date' => $appealBy($quiet)]),
            ltiText('letter.closing', 'am'),
        ]);
});

it('writes a T12 letter with what the office found, what will be done and the last day to rate', function () {
    $proposer = ltiStaff('Officer Lti', 'case_officer');
    $grant = (string) DB::scalar(
        "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'case.approve_resolution', now(), now() + interval '5 minutes') RETURNING id",
        [$this->supervisor->id],
    );
    $case = ltiCase('HR-2026-LTI06', 'en', 'pending_approval');
    DB::insert(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, decision, decided_by, decided_at, step_up_grant_id, citizen_explanation, explanation_locale, corrective_action, root_cause_code)
         VALUES (?, 'remedied', ?, 'approved', ?, now(), ?, 'Synthetic: the permit was late; it is now issued.', 'en', 'Synthetic: permits are checked weekly.', 'late_service')",
        [$case, $proposer->id, $this->supervisor->id, $grant],
    );
    ltiForce($case, 'resolved');
    $rateBy = ltiDay(ltiDayOf($case, 'c.state_changed_at + cases.rating_window(c)'), 'en');

    [, $letters] = ltiRun($case);

    expect(array_column(ltiContent($letters[0])['paragraphs'], 'text'))->toBe([
        ltiText('letter.opening', 'en', ['reference' => 'HR-2026-LTI06', 'date' => ltiDay(ltiDayOf($case), 'en')]),
        'A decision has been made on your grievance. What the office found:',
        'Synthetic: the permit was late; it is now issued.',
        'What will be done:',
        'Synthetic: permits are checked weekly.',
        "Please tell us how satisfied you are with how your grievance was handled, until {$rateBy}. If you are not satisfied, you can then appeal.",
        ltiText('letter.closing', 'en'),
    ]);
});

it('writes the appeal outcome with its reasons in the language they were written in', function (string $decision, string $to, ?string $closure, string $kind) {
    $case = ltiCase('HR-2026-LTI07', 'am', 'appeal');
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decision_reasons, decision_language, decided_at) VALUES (?, 'unfair', ?, ?, 'Synthetic: the facts were weighed again.', 'en', now())",
        [$case, $this->supervisor->id, $decision],
    );
    ltiForce($case, $to, $closure);

    [, $letters] = ltiRun($case);

    expect(array_slice(ltiContent($letters[0])['paragraphs'], 1))->toBe([
        ['lang' => 'am', 'text' => ltiText("letter.{$kind}", 'am')],
        ['lang' => 'am', 'text' => ltiText('letter.reasons', 'am')],
        ['lang' => 'en', 'text' => 'Synthetic: the facts were weighed again.'],
        ['lang' => 'am', 'text' => ltiText('letter.closing', 'am')],
    ]);
})->with([
    'T17 upheld' => ['upheld', 'assigned', null, 't17'],
    'T18 dismissed' => ['dismissed', 'closed', 'appeal_dismissed', 't18'],
]);

it('leaves out reasons that are only spaces', function () {
    $case = ltiCase('HR-2026-LTI11', 'en', 'appeal');
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decision_reasons, decision_language, decided_at) VALUES (?, 'unfair', ?, 'dismissed', '   ', 'en', now())",
        [$case, $this->supervisor->id],
    );
    ltiForce($case, 'closed', 'appeal_dismissed');

    [, $letters] = ltiRun($case);

    expect(array_column(ltiContent($letters[0])['paragraphs'], 'text'))->toBe([
        ltiText('letter.opening', 'en', ['reference' => 'HR-2026-LTI11', 'date' => ltiDay(ltiDayOf($case), 'en')]),
        'Your appeal was not upheld. The earlier decision stands.',
        ltiText('letter.closing', 'en'),
    ]);
});

it('leaves a letter that cannot be composed claimed, to be tried again, and the command says so', function () {
    $case = ltiCase('HR-2026-LTI08', 'en', 'awaiting_citizen');
    ltiForce($case, 'closed', 'no_response');
    app('translator')->addLines(['*.letter.t20' => ''], 'en');

    [$result, $letters] = ltiRun($case);
    expect($result)->toBe(['claimed' => 1, 'issued' => 0, 'failed' => 1])
        ->and($letters[0]->status)->toBe('composing')
        ->and($letters[0]->content)->toBeNull();

    $this->artisan('gms:letters-issue')
        ->expectsOutput('Letters: claimed 1, issued 0, failed 1.')
        ->assertFailed();
});

it('runs from the command', function () {
    $case = ltiCase('HR-2026-LTI09', 'en', 'awaiting_citizen');
    ltiForce($case, 'closed', 'no_response');

    $this->artisan('gms:letters-issue')
        ->expectsOutput('Letters: claimed 1, issued 1, failed 0.')
        ->assertSuccessful();
    expect(DB::scalar('SELECT status FROM cases.letters WHERE case_id = ?', [$case]))->toBe('issued');
    $this->artisan('gms:letters-issue')
        ->expectsOutput('Letters: claimed 0, issued 0, failed 0.')
        ->assertSuccessful();
});

it('lints a letter text for its variables only, since a letter is content and never an SMS', function () {
    $linter = new TemplateLinter(['Synthetic ombudsman'], []);
    $english = (string) app('translator')->get('letter.t12', [], 'en', false);
    $long = str_repeat('A decision on your appeal about the Synthetic ombudsman. ', 6);

    expect($linter->lint('letter.t12', 'en', $long, $english))->toBe([])
        ->and($linter->lint('letter.t12', 'am', 'ውሳኔ ተሰጥቷል። '.str_repeat('ቅሬታ ', 40), $english))->toBe([])
        ->and(array_column($linter->lint('letter.t12', 'en', 'A decision for :tag.', $english), 'problem'))
        ->toBe([TemplateProblem::UnknownVariable, TemplateProblem::PlaceholdersDiffer])
        ->and(array_column($linter->lint('letter.opening', 'en', 'Your grievance :reference.', ltiText('letter.opening', 'en')), 'problem'))
        ->toBe([TemplateProblem::PlaceholdersDiffer])
        ->and(TemplateLinter::isLetter('letter.closing'))->toBeTrue()
        ->and(TemplateLinter::isLetter('citizen.notice.generic'))->toBeFalse()
        ->and(array_filter(app(LintNoticeTemplates::class)->handle(), fn (array $p): bool => str_starts_with($p['template'], 'letter.')))->toBe([]);

    // gms:notices-lint reads the letter texts of the language files too.
    $dir = sys_get_temp_dir().'/gms-lti-lang-'.bin2hex(random_bytes(4));
    mkdir($dir);
    foreach (['en', 'am', 'har', 'om'] as $locale) {
        $strings = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
        if ($locale === 'am') {
            $strings['letter.opening'] = 'Synthetic placeholder: ስለ ቅሬታዎ።';
        }
        file_put_contents("{$dir}/{$locale}.json", json_encode($strings));
    }
    $found = array_values(array_filter(app(LintNoticeTemplates::class)->handle($dir), fn (array $p): bool => str_starts_with($p['template'], 'letter.')));
    array_map('unlink', glob("{$dir}/*.json") ?: []);
    rmdir($dir);
    expect($found)->toBe([['template' => 'letter.opening', 'locale' => 'am', 'source' => 'lang', 'problem' => TemplateProblem::PlaceholdersDiffer, 'detail' => '']]);
});

it('composes no letter of an unknown kind, or from facts without their reference', function () {
    $composer = app(LetterComposer::class);

    expect(fn () => $composer->compose(['kind' => 't5', 'locale' => 'en', 'reference' => 'HR-2026-LTI10', 'dated' => '2026-12-11']))
        ->toThrow(InvalidArgumentException::class, 'No letter of kind t5')
        ->and(fn () => $composer->compose(['kind' => 't20', 'locale' => 'en', 'dated' => '2026-12-11']))
        ->toThrow(InvalidArgumentException::class, 'no reference');
});
