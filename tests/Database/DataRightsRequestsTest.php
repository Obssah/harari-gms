<?php

use App\Actions\Audit\SubjectRequests;
use App\Actions\Citizen\DataRightsRequests;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| A filer's own data-rights requests on /api/v1 (screen A27b; issue #325;
| Q123), answered as the citizen database role with the proof as a bearer
| token, and handled by the DPO on C21. Synthetic data only.
*/

const DRQ_SUMMARY = 'Synthetic: please send me a copy of what is held on my case.';

const DRQ_NOTE = 'Synthetic: a copy of the case record was sent through the case messages.';

/** Runs $callback as $role, keeping what it writes in the test's transaction. */
function drqAs(string $role, Closure $callback): mixed
{
    DB::statement("SET ROLE {$role}");
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Files a synthetic case on the citizen site; returns [case id, proof]. */
function drqFile(): array
{
    $filed = drqAs('gms_citizen', fn (): TestResponse => test()->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated());

    return [(string) $filed->json('case_id'), (string) $filed->json('proof')];
}

/** A request to the case's data rights, as gms_citizen, with its proof or with $proof. */
function drqApi(string $method, array $data = [], ?string $proof = null, ?string $case = null): TestResponse
{
    $proof ??= test()->proof;
    $headers = $proof === '' ? [] : ['Authorization' => "Bearer {$proof}"];
    $case ??= test()->case;

    return drqAs('gms_citizen', fn (): TestResponse => test()->json($method, "/api/v1/cases/{$case}/data-rights", $data, $headers));
}

/** A member of staff holding $role across the region. */
function drqStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** The DPO's register entry for the case's only request. */
function drqEntry(): array
{
    $rows = array_values(array_filter(
        drqAs('gms_staff', fn (): array => app(SubjectRequests::class)->list(test()->dpo)),
        fn (array $r): bool => $r['case_id'] === test()->case,
    ));
    expect($rows)->toHaveCount(1);

    return $rows[0];
}

function drqCode(Closure $callback): string
{
    try {
        DB::transaction(fn () => $callback());
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return '';
}

beforeEach(function () {
    [$this->case, $this->proof] = drqFile();
    $this->granter = $this->staff('Granter Drq');
    $this->approver = $this->staff('Approver Drq');
    $this->dpo = drqStaff('Dpo Drq', 'dpo');
});

it('takes a request from the filer, due 30 days after its Addis Ababa date, for the DPO with no recorder', function () {
    $response = drqApi('POST', ['rights' => ['portability', 'access'], 'summary' => '  '.DRQ_SUMMARY.'  '])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $row = DB::selectOne(
        "SELECT channel, requester_kind, summary, rights::text AS rights, recorded_by, received_at = recorded_at AS same,
                ((received_at AT TIME ZONE 'Africa/Addis_Ababa')::date + 30)::text AS due, due_on::text AS due_on
           FROM audit.data_subject_requests WHERE case_id = ?",
        [$this->case],
    );
    expect($response->json())->toBe(['due_on' => $row->due])
        ->and($row->due_on)->toBe($row->due)
        ->and($row->due)->toBe(CarbonImmutable::now('Africa/Addis_Ababa')->addDays(30)->toDateString())
        ->and($row->channel)->toBe('site')
        ->and($row->requester_kind)->toBe('case_filer')
        ->and($row->summary)->toBe(DRQ_SUMMARY)
        ->and($row->rights)->toBe('{access,portability}')
        ->and($row->recorded_by)->toBeNull()
        ->and($row->same)->toBeTrue();

    expect(drqEntry())->toMatchArray([
        'channel' => 'site', 'requester_kind' => 'case_filer', 'rights' => ['access', 'portability'],
        'summary' => DRQ_SUMMARY, 'recorded_by_name' => null, 'outcome' => null, 'late' => false,
    ]);
});

it('counts the due date from the Addis Ababa date, whatever the session time zone', function () {
    // A zone whose date differs from Addis Ababa's right now: a day behind
    // before 14:00 there, a day ahead after.
    $addis = CarbonImmutable::now('Africa/Addis_Ababa');
    $zone = $addis->hour < 14 ? 'Etc/GMT+12' : 'Etc/GMT-14';
    expect(CarbonImmutable::now($zone)->toDateString())->not->toBe($addis->toDateString());
    DB::statement("SET LOCAL TIME ZONE '{$zone}'");

    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY])
        ->assertCreated()
        ->assertExactJson(['due_on' => $addis->addDays(30)->toDateString()]);
});

it('puts the request on the audit chain as the citizen, with no case, summary or address', function () {
    drqApi('POST', ['rights' => ['erasure'], 'summary' => DRQ_SUMMARY])->assertCreated();

    $id = (string) DB::scalar('SELECT id FROM audit.data_subject_requests WHERE case_id = ?', [$this->case]);
    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'subject_request.recorded'");
    expect($event->actor_kind)->toBe('citizen')
        ->and($event->actor_ref)->toBeNull()
        ->and($event->actor_role)->toBeNull()
        ->and($event->case_id)->toBeNull()
        ->and($event->source_ip)->toBeNull()
        ->and($event->subject)->toBe('audit.data_subject_requests:'.$id)
        ->and(json_decode($event->data, true))->toEqual([
            'channel' => 'site', 'requester_kind' => 'case_filer', 'rights' => ['erasure'],
            'due_on' => CarbonImmutable::now('Africa/Addis_Ababa')->addDays(30)->toDateString(),
        ])
        ->and($event->data)->not->toContain($this->case)
        ->and($event->data)->not->toContain('copy');
});

it('takes one open request per case, and another once the DPO has closed it', function () {
    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY])->assertCreated();
    drqApi('POST', ['rights' => ['erasure'], 'summary' => DRQ_SUMMARY])
        ->assertStatus(409)->assertJsonPath('message', __('api.case.not_now'));

    // Another case's request does not count.
    [$other, $otherProof] = drqFile();
    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY], $otherProof, $other)->assertCreated();

    $id = drqEntry()['id'];
    drqAs('gms_staff', fn () => app(SubjectRequests::class)->close($this->dpo, $id, 'fulfilled', DRQ_NOTE));

    drqApi('POST', ['rights' => ['erasure'], 'summary' => DRQ_SUMMARY])->assertCreated();
    expect(DB::scalar('SELECT count(*) FROM audit.data_subject_requests WHERE case_id = ?', [$this->case]))->toBe(2);
});

it('shows the filer their requests newest first, with the due date and the outcome, never the summary or note', function () {
    drqApi('GET')->assertOk()->assertExactJson(['requests' => []])
        ->assertHeader('Cache-Control', 'no-store, private');

    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY])->assertCreated();
    $first = drqEntry()['id'];
    drqAs('gms_staff', fn () => app(SubjectRequests::class)->close($this->dpo, $first, 'partly_fulfilled', DRQ_NOTE));

    drqApi('POST', ['rights' => ['rectification', 'erasure'], 'summary' => DRQ_SUMMARY])->assertCreated();
    $later = CarbonImmutable::now('Africa/Addis_Ababa')->addDays(50)->toDateString();
    $second = (string) DB::scalar('SELECT id FROM audit.data_subject_requests WHERE case_id = ? AND closed_at IS NULL', [$this->case]);
    drqAs('gms_staff', fn () => app(SubjectRequests::class)->extend($this->dpo, $second, CarbonImmutable::parse($later), 'Synthetic: the paper file is in the archive.'));

    $response = drqApi('GET')->assertOk();
    $requests = $response->json('requests');

    expect($requests)->toHaveCount(2)
        ->and(array_keys($requests[0]))->toBe(['received_at', 'rights', 'due_on', 'closed_at', 'outcome'])
        ->and($requests[0])->toMatchArray(['rights' => ['erasure', 'rectification'], 'due_on' => $later, 'closed_at' => null, 'outcome' => null])
        ->and($requests[1])->toMatchArray(['rights' => ['access'], 'outcome' => 'partly_fulfilled'])
        ->and($requests[1]['closed_at'])->not->toBeNull()
        ->and($response->getContent())->not->toContain('Synthetic')
        ->and($response->getContent())->not->toContain('archive');
});

it('shows requests the DPO recorded for the filer, but not other cases\' or people\'s', function () {
    [$other] = drqFile();
    $record = fn (string $requester, ?string $case, ?string $staff) => drqAs('gms_staff', fn () => app(SubjectRequests::class)->record(
        $this->dpo, CarbonImmutable::now()->subHour(), 'letter', $requester, $case, $staff, ['information'], DRQ_SUMMARY,
    ));
    $record('case_filer', $this->case, null);
    $record('case_filer', $other, null);
    $record('staff_member', null, $this->staff('Staff Member Drq'));

    expect(drqApi('GET')->assertOk()->json('requests'))->toHaveCount(1)
        ->and(drqApi('GET')->json('requests.0.rights'))->toBe(['information']);

    // A request the DPO recorded by letter does not stop one from the site.
    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY])->assertCreated();
});

it('answers 404 alike for a wrong proof, another case\'s proof and an unknown case', function () {
    [$other, $otherProof] = drqFile();

    drqApi('GET', proof: 'wrong-proof')->assertNotFound()->assertJsonPath('message', __('api.case.not_found'));
    drqApi('GET', proof: $otherProof)->assertNotFound();
    drqApi('GET', proof: '')->assertNotFound();
    drqApi('POST', ['rights' => ['access'], 'summary' => DRQ_SUMMARY], $otherProof)->assertNotFound();
    drqApi('GET', case: '019a0000-0000-7000-8000-000000000000')->assertNotFound();

    expect(DB::scalar('SELECT count(*) FROM audit.data_subject_requests'))->toBe(0)
        ->and(fn () => app(DataRightsRequests::class)->list($this->case, $otherProof))->toThrow(CaseNotFound::class);
});

it('refuses odd rights and summaries', function (array $body, string $field) {
    drqApi('POST', $body)->assertStatus(422)->assertJsonValidationErrors($field);

    expect(DB::scalar('SELECT count(*) FROM audit.data_subject_requests'))->toBe(0);
})->with([
    'no rights' => [['rights' => [], 'summary' => DRQ_SUMMARY], 'rights'],
    'an unknown right' => [['rights' => ['deletion'], 'summary' => DRQ_SUMMARY], 'rights.0'],
    'a right twice' => [['rights' => ['access', 'access'], 'summary' => DRQ_SUMMARY], 'rights.0'],
    'rights as text' => [['rights' => 'access', 'summary' => DRQ_SUMMARY], 'rights'],
    'rights as an object' => [['rights' => ['first' => 'access'], 'summary' => DRQ_SUMMARY], 'rights'],
    'a short summary' => [['rights' => ['access'], 'summary' => 'Too short'], 'summary'],
    'a long summary' => [['rights' => ['access'], 'summary' => str_repeat('a', 2001)], 'summary'],
    'no summary' => [['rights' => ['access']], 'summary'],
]);

it('checks the request in the action and in the database too', function () {
    $requests = app(DataRightsRequests::class);
    $direct = fn (string $rights, string $summary = DRQ_SUMMARY): string => drqAs('gms_citizen', fn () => drqCode(fn () => DB::select(
        'SELECT citizen.request_data_rights(?::uuid, ?, ?::text[], ?)', [$this->case, $this->proof, $rights, $summary],
    )));

    // The action refuses before the database is asked, with its own words.
    $refused = 'A request names one or more known rights and says what is asked in 10 to 2000 characters.';
    expect(fn () => drqAs('gms_citizen', fn () => $requests->request($this->case, $this->proof, ['access'], '  Too short  ')))
        ->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => drqAs('gms_citizen', fn () => $requests->request($this->case, $this->proof, ['access'], str_repeat('a', 2001))))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => drqAs('gms_citizen', fn () => $requests->request($this->case, $this->proof, [], DRQ_SUMMARY)))->toThrow(InvalidArgumentException::class, $refused)
        ->and(fn () => drqAs('gms_citizen', fn () => $requests->request($this->case, $this->proof, ['access', 'deletion'], DRQ_SUMMARY)))->toThrow(InvalidArgumentException::class, $refused);

    expect($direct('{}'))->toBe('22023')
        ->and($direct('{access,NULL}'))->toBe('22023')
        ->and($direct('{access,deletion}'))->toBe('22023')
        ->and($direct('{access}', '   Too short   '))->toBe('22023')
        ->and($direct('{access}', str_repeat('a', 2001)))->toBe('22023')
        ->and($direct('{access}', str_repeat('a', 10)))->toBe('');

    expect(fn () => drqAs('gms_citizen', fn () => $requests->request($this->case, $this->proof, ['access'], DRQ_SUMMARY)))
        ->toThrow(TransitionNotAllowed::class)
        ->and(drqAs('gms_citizen', fn () => $requests->list($this->case, $this->proof)))->toHaveCount(1);
});

it('keeps the citizen role out of the register itself and every staff request named', function () {
    expect(drqAs('gms_citizen', fn () => drqCode(fn () => DB::select('SELECT 1 FROM audit.data_subject_requests'))))->toBe('42501')
        ->and(drqCode(fn () => DB::insert(
            "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, case_id, rights, summary, due_on, recorded_at)
             VALUES (now(), 'letter', 'case_filer', ?, '{access}', ?, current_date + 30, now())",
            [$this->case, DRQ_SUMMARY],
        )))->toBe('23514')
        ->and(drqCode(fn () => DB::insert(
            "INSERT INTO audit.data_subject_requests (received_at, channel, requester_kind, rights, summary, due_on, recorded_at)
             VALUES (now(), 'site', 'other', '{access}', ?, current_date + 30, now())",
            [DRQ_SUMMARY],
        )))->toBe('23514');
});
