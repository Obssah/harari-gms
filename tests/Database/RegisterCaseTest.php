<?php

use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| T1 from the citizen site (issue #66; data-model.md §5.3). Synthetic data
| only. The registrations run as gms_citizen, as on the citizen site.
*/

const REG_CATEGORY = '00000000-0000-7000-8000-0000000006c1';
const REG_WOREDA = '00000000-0000-7000-8000-0000000006d1';

function regSubmission(array $overrides = []): Submission
{
    return new Submission(...array_merge([
        'channel' => 'web',
        'locale' => 'am',
        'description' => 'Synthetic test complaint: the water office has not answered for three months.',
        'descriptionLanguage' => 'en',
        'categoryId' => REG_CATEGORY,
        'incidentDate' => new DateTimeImmutable('2026-11-30'),
        'woredaId' => REG_WOREDA,
        'answers' => ['service.kind' => 'water', 'service.months_waiting' => 3],
    ], $overrides));
}

/** Register as gms_citizen; the role is reset afterwards. */
function regAsCitizen(Submission $submission, string $pin = '492107')
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        $registered = app(RegisterCase::class)->handle($submission, $pin);
        DB::statement('RESET ROLE');
        DB::commit();

        return $registered;
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
}

/** citizen.register_case with a raw payload, as gms_citizen; the SQLSTATE, or '' on success. */
function regRaw(array $payload): string
{
    DB::beginTransaction();

    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        DB::select('SELECT * FROM citizen.register_case(?::jsonb, ?, ?)', [
            json_encode($payload), 'local:v1:'.bin2hex(random_bytes(32)), '$argon2id$v=19$m=1024,t=1,p=1$c29tZXNhbHQ$aGFzaA',
        ]);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    // Cases point at real woredas (issue #86).
    DB::insert("INSERT INTO directory.woredas (id, code, name, kind) VALUES (?, 'W-REG-TEST', 'Synthetic woreda', 'urban')", [REG_WOREDA]);
    // And at real categories (Q98).
    DB::insert("INSERT INTO config.categories (id, key, name) VALUES (?, 'reg_water', 'Synthetic category')", [REG_CATEGORY]);
});

function regValid(array $overrides = []): array
{
    return array_merge([
        'identity_mode' => 'anonymous', 'channel' => 'web', 'locale' => 'en',
        'description' => 'Synthetic test complaint.', 'description_language' => 'en',
    ], $overrides);
}

it('registers an anonymous case, and the receipt and PIN open it at once', function () {
    $registered = regAsCitizen(regSubmission());

    $case = DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$registered->caseId]);
    expect($case->state)->toBe('registered')
        ->and($case->reference)->toMatch('/^GMS-20[0-9]{2}-[0-9]{6}$/')
        ->and($case->notice_tag)->toBe($registered->noticeTag)
        ->and($case->notice_tag)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}$/')
        ->and($case->identity_mode)->toBe('anonymous')
        ->and($case->filer_ref)->toBeNull()
        ->and($case->channel)->toBe('web')
        ->and($case->category_id)->toBe(REG_CATEGORY)
        ->and($case->incident_date)->toBe('2026-11-30');

    $answers = DB::select('SELECT question_key, value FROM cases.case_answers WHERE case_id = ? ORDER BY question_key', [$registered->caseId]);
    expect(array_map(fn (object $a): array => [$a->question_key, json_decode($a->value)], $answers))
        ->toBe([['service.kind', 'water'], ['service.months_waiting', 3]]);

    $opened = app(OpenReceipt::class)->handle($registered->receipt->display(), '492107');
    expect($opened->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($opened->proofs))->toBe([$registered->caseId]);

    $view = DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$registered->caseId, $registered->proof]);
    expect($view->public_stage)->toBe('received')
        ->and($view->reference)->toBe($case->reference);
});

it('writes one T1 audit event, with no citizen identity or address', function () {
    $registered = regAsCitizen(regSubmission());

    $events = DB::select('SELECT actor_kind, actor_ref, actor_role, action, data, source_ip FROM audit.events WHERE case_id = ?', [$registered->caseId]);
    expect($events)->toHaveCount(1)
        ->and($events[0]->actor_kind)->toBe('citizen')
        ->and($events[0]->actor_ref)->toBeNull()
        ->and($events[0]->source_ip)->toBeNull()
        ->and($events[0]->action)->toBe('case.state_changed')
        ->and(json_decode($events[0]->data, true))->toBe([
            'to' => 'registered', 'action' => 'register_case', 'channel' => 'web',
            'filed_by' => 'self', 'transition' => 't1', 'identity_mode' => 'anonymous',
        ]);
});

it('stores the receipt only as its keyed hash', function () {
    $registered = regAsCitizen(regSubmission());
    $receipt = $registered->receipt->normalised();

    $found = DB::scalar(
        'SELECT count(*) FROM identity.receipts WHERE lookup_hash LIKE ? OR lookup_hash LIKE ? OR pin_hash LIKE ?',
        ['%'.$receipt.'%', '%'.hash('sha256', $receipt).'%', '%492107%'],
    );
    $inCases = DB::scalar('SELECT count(*) FROM cases.cases WHERE row_to_json(cases)::text LIKE ?', ['%'.$receipt.'%']);
    $inAudit = DB::scalar('SELECT count(*) FROM audit.events WHERE data::text LIKE ?', ['%'.$receipt.'%']);

    expect((int) $found)->toBe(0)->and((int) $inCases)->toBe(0)->and((int) $inAudit)->toBe(0);
});

it('numbers references per Ethiopian year without gaps', function () {
    $first = regAsCitizen(regSubmission());
    $second = regAsCitizen(regSubmission());

    [$year1, $n1] = array_slice(explode('-', $first->reference), 1);
    [$year2, $n2] = array_slice(explode('-', $second->reference), 1);

    expect($year2)->toBe($year1)
        ->and((int) $n2)->toBe((int) $n1 + 1)
        ->and((int) $year1)->toBe((int) DB::scalar('SELECT cases.ethiopian_year(now())'));
});

it('finds the Ethiopian year in the local day', function (string $instant, int $year) {
    expect((int) DB::scalar('SELECT cases.ethiopian_year(?::timestamptz)', [$instant]))->toBe($year);
})->with([
    ['2026-09-10T20:59:59Z', 2018],
    ['2026-09-10T21:00:00Z', 2019],
    ['2026-12-10T12:00:00Z', 2019],
    ['2023-09-11T12:00:00Z', 2015],
    ['2023-09-12T12:00:00Z', 2016],
    ['2024-09-11T12:00:00Z', 2017],
    ['2027-09-11T12:00:00Z', 2019],
    ['2027-09-12T12:00:00Z', 2020],
]);

it('refuses what an anonymous citizen filing may not hold', function (array $payload, string $state) {
    expect(regRaw($payload))->toBe($state);
})->with([
    'confidential without its sealed name (#74)' => [regValid(['identity_mode' => 'confidential']), '22023'],
    'identified' => [regValid(['identity_mode' => 'identified']), '0A000'],
    'no mode' => [regValid(['identity_mode' => null]), '22023'],
    'assisted channel' => [regValid(['channel' => 'assisted']), '22023'],
    'paper channel' => [regValid(['channel' => 'paper']), '22023'],
    'map point' => [regValid(['map_point' => '(9.31,42.12)']), '22023'],
    'no description' => [regValid(['description' => '']), '22023'],
    'no language' => [regValid(['description_language' => null]), '22023'],
    'future incident' => [regValid(['incident_date' => '2099-01-01']), '22023'],
    'too long' => [regValid(['description' => str_repeat('x', 20001)]), '23514'],
    'bad locale' => [regValid(['locale' => 'fr']), '23514'],
    'bad answer key' => [regValid(['answers' => [['key' => 'Bad Key', 'value' => 1]]]), '23514'],
    'not a list' => [regValid(['answers' => ['key' => 'a']]), '22023'],
]);

it('lets the citizen role register only through the function', function () {
    expect($this->asRole('gms_citizen', null, fn () => $this->isDenied(
        fn () => DB::insert("INSERT INTO cases.cases (reference) VALUES ('GMS-2019-999999')")
    )))->toBeTrue()
        ->and($this->asRole('gms_citizen', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT cases.next_reference(now())')
        )))->toBeTrue()
        ->and($this->asRole('gms_staff', null, fn () => $this->isDenied(
            fn () => DB::select("SELECT * FROM citizen.register_case('{}'::jsonb, 'x', 'y')")
        )))->toBeTrue();
});

it('hands the new case to triage under the staff rules', function () {
    $registered = regAsCitizen(regSubmission());
    $granter = $this->staff('Granter Reg');
    $approver = $this->staff('Approver Reg');
    $triage = $this->staff('Triage Reg');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'triage_officer', 'region', ?, ?)", [$triage, $granter, $approver]);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$triage]);

    $seen = $this->asRole('gms_staff', $triage, fn () => DB::select(
        'SELECT description, (SELECT count(*) FROM cases.case_answers a WHERE a.case_id = c.id) AS answers FROM cases.cases c WHERE id = ?',
        [$registered->caseId],
    ));
    expect($seen)->toHaveCount(1)
        ->and((int) $seen[0]->answers)->toBe(2)
        ->and($this->asRole('gms_staff', null, fn () => DB::select('SELECT 1 FROM cases.case_answers')))->toBe([]);
});

it('refuses a weak PIN before anything is written', function () {
    expect(fn () => app(RegisterCase::class)->handle(regSubmission(), '123456'))
        ->toThrow(InvalidArgumentException::class)
        ->and((int) DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

it('checks a submission before it leaves the site', function (array $overrides) {
    expect(fn () => regSubmission($overrides))->toThrow(InvalidArgumentException::class);
})->with([
    [['channel' => 'paper']],
    [['locale' => 'fr']],
    [['descriptionLanguage' => 'xx']],
    [['description' => '   ']],
    [['answers' => ['Bad Key' => 1]]],
]);
