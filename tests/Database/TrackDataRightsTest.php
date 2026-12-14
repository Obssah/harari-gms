<?php

use App\Actions\Audit\SubjectRequests;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The filer's data-rights requests about the case, on the citizen site
| (screen A27b; issue #874; Q123, Q252), with the proof the session holds.
| The rules are the API's; the page never shows the summary back or the
| DPO's note. Synthetic data only.
*/

const TDR_PIN = '492107';

const TDR_SUMMARY = 'Synthetic: please send me a copy of what is held on my case.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TDR_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->proof = (string) $filed->json('proof');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TDR_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tdrAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Sends the form; the redirect lands on the page, whose HTML is returned. */
function tdrAsk(array $data): string
{
    test()->post('/en/track/case/'.test()->case.'/data-rights', $data)
        ->assertRedirect(url('/en/track/case').'#rights-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

/** The case's requests, read as the owner. */
function tdrStored(): array
{
    return tdrAsOwner(fn (): array => DB::select(
        'SELECT array_to_json(rights)::text AS rights, summary, channel, requester_kind, closed_at FROM audit.data_subject_requests WHERE case_id = ? ORDER BY received_at',
        [test()->case],
    ));
}

/** The DPO closes the case's open request with $outcome, as gms_staff. */
function tdrClose(string $outcome): void
{
    tdrAsOwner(function () use ($outcome): void {
        $granter = test()->staff('Granter Tdr');
        $approver = test()->staff('Approver Tdr');
        $id = test()->staff('Dpo Tdr');
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'dpo', 'region', ?, ?)",
            [$id, $granter, $approver],
        );
        $request = (string) DB::scalar('SELECT id FROM audit.data_subject_requests WHERE case_id = ? AND closed_at IS NULL', [test()->case]);

        DB::statement('SET LOCAL ROLE gms_staff');
        app(SubjectRequests::class)->close(StaffUser::query()->findOrFail($id), $request, $outcome, 'Synthetic: a note only the DPO sees.');
    });
}

it('offers the form with every right while no request is open', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<div class="rights" id="rights-'.$this->case.'" data-case="rights">')
        ->and($html)->toContain('data-rights="form"')
        ->and($html)->toContain('action="'.route('citizen.track.data-rights', ['case' => $this->case]).'"')
        ->and($html)->not->toContain('data-rights="request"');
    foreach (SubjectRequests::RIGHTS as $right) {
        expect($html)->toContain('<input type="checkbox" name="rights[]" value="'.$right.'" >');
    }
});

it('sends a request for the DPO, then shows its rights and due day and hides the form', function () {
    $html = tdrAsk(['rights' => ['access', 'erasure'], 'summary' => '  '.TDR_SUMMARY.'  ']);

    $stored = tdrStored();
    expect($stored)->toHaveCount(1)
        ->and($stored[0])->rights->toBe('["access","erasure"]')
        ->summary->toBe(TDR_SUMMARY)->channel->toBe('site')->requester_kind->toBe('case_filer')
        ->and($html)->toContain('data-rights="sent"')
        ->and($html)->toContain(e(__('track.rights.right.access', [], 'en')).', '.e(__('track.rights.right.erasure', [], 'en')))
        ->and($html)->toContain('data-rights="due"')
        ->and($html)->toContain('data-rights="waiting"')
        ->and($html)->not->toContain('data-rights="form"')
        ->and($html)->not->toContain(TDR_SUMMARY);
});

it('shows the outcome once the DPO answers, never the note, and offers the form again', function () {
    tdrAsk(['rights' => ['access'], 'summary' => TDR_SUMMARY]);
    tdrClose('partly_fulfilled');

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('data-rights="closed"')
        ->and($html)->toContain(e(__('track.rights.outcome.partly_fulfilled', [], 'en')))
        ->and($html)->not->toContain('a note only the DPO sees')
        ->and($html)->not->toContain('data-rights="due"')
        ->and($html)->toContain('data-rights="form"');

    tdrAsk(['rights' => ['rectification'], 'summary' => TDR_SUMMARY]);
    expect(tdrStored())->toHaveCount(2);
});

it('asks for a right and a summary of the right length, keeping what was written', function (array $data, string $key) {
    $html = tdrAsk($data);

    expect($html)->toContain('<p class="error" id="rights-'.$this->case.'-error" role="alert">'.e(__($key, ['min' => 10, 'max' => 2000], 'en')).'</p>')
        ->and(tdrStored())->toBe([]);
    if (($data['summary'] ?? '') !== '') {
        expect($html)->toContain('>'.e(trim($data['summary'])).'</textarea>');
    }
})->with([
    'no right' => [['summary' => TDR_SUMMARY], 'track.rights.choose'],
    'only unknown rights' => [['rights' => ['anything', ['x']], 'summary' => TDR_SUMMARY], 'track.rights.choose'],
    'too short' => [['rights' => ['access'], 'summary' => ' too short '], 'track.rights.length'],
    'too long' => [['rights' => ['access'], 'summary' => str_repeat('a', 2001)], 'track.rights.length'],
]);

it('keeps the rights the filer ticked when the summary is refused', function () {
    $html = tdrAsk(['rights' => ['access', 'portability'], 'summary' => 'short']);

    expect($html)->toContain('value="access" checked')
        ->and($html)->toContain('value="portability" checked')
        ->and($html)->toContain('<input type="checkbox" name="rights[]" value="erasure" >');
});

it('drops unknown rights and asks for the known ones', function () {
    tdrAsk(['rights' => ['access', 'telepathy', 'access'], 'summary' => TDR_SUMMARY]);

    expect(tdrStored()[0]->rights)->toBe('["access"]');
});

it('says a request is still open when a second one comes in', function () {
    tdrAsk(['rights' => ['access'], 'summary' => TDR_SUMMARY]);

    $html = tdrAsk(['rights' => ['erasure'], 'summary' => TDR_SUMMARY]);

    expect($html)->toContain(e(__('track.rights.open', [], 'en')))
        ->and(tdrStored())->toHaveCount(1);
});

it('takes nothing for a case this session has not opened', function () {
    $this->post('/en/track/case/00000000-0000-7000-8000-00000000f0f2/data-rights', ['rights' => ['access'], 'summary' => TDR_SUMMARY])
        ->assertRedirect(url('/en/track/case'));

    expect(tdrStored())->toBe([]);
});
