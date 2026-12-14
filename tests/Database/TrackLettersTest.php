<?php

use App\Actions\Letters\IssueLetters;
use Illuminate\Support\Facades\DB;

/*
| The case's letters on the citizen site (screen A17; issue #880; Q102,
| Q104, Q255): what each is about, when and in which language it was
| issued, whether a newer copy replaced it, and its PDF, with the proof
| the session holds. The rules are the API's. Synthetic data only.
*/

const TLT_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off', 'gms.citizen_host' => 'gms.example.et']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TLT_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TLT_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tltAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Closes the case for want of an answer (T20) in $locale and issues its letter; the letter's id and code. */
function tltIssue(string $locale = 'am'): object
{
    return tltAsOwner(function () use ($locale): object {
        DB::update('UPDATE cases.cases SET locale = ? WHERE id = ?', [$locale, test()->case]);
        foreach (["state = 'awaiting_citizen'", "state = 'closed', closure_reason = 'no_response', closed_at = clock_timestamp()"] as $set) {
            DB::select("SELECT set_config('app.in_transition', 'on', true)");
            DB::update("UPDATE cases.cases SET {$set}, state_changed_at = clock_timestamp() WHERE id = ?", [test()->case]);
            DB::select("SELECT set_config('app.in_transition', 'off', true)");
        }
        app(IssueLetters::class)->handle();

        /** @var object{id: string, verify_code: string} $letter */
        $letter = DB::selectOne('SELECT id, verify_code FROM cases.letters WHERE case_id = ? ORDER BY issued_at DESC LIMIT 1', [test()->case]);

        return $letter;
    });
}

function tltPage(): string
{
    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('shows no letters block while no letter was issued', function () {
    expect(tltPage())->not->toContain('data-case="letters"');
});

it('lists an issued letter with what it is about, its day, its language and its check code', function () {
    $letter = tltIssue('am');

    $page = tltPage();

    expect($page)->toContain('data-case="letters"')
        ->and($page)->toContain(e(__('track.letters.title')))
        ->and($page)->toContain('data-letter="current"')
        ->and($page)->toContain(e(__('track.letters.kind.t20')))
        ->and($page)->toContain(e(__('track.letters.code', ['code' => $letter->verify_code])))
        ->and($page)->toContain('አማርኛ')
        ->and($page)->toContain('href="'.e(route('citizen.track.letter', ['case' => $this->case, 'letter' => $letter->id])).'"')
        ->and($page)->toContain('hreflang="am"')
        ->and($page)->not->toContain('data-letter="replaced-note"')
        ->and($page)->not->toContain('data-letter="cleared"');
});

it('gives the letter as a PDF that no cache keeps', function () {
    $letter = tltIssue('en');

    $response = $this->get('/en/track/case/'.$this->case.'/letters/'.$letter->id)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'attachment; filename="letter-'.$letter->verify_code.'.pdf"');

    // The web session adds max-age=0 to what the controller sets.
    expect(explode(', ', (string) $response->headers->get('Cache-Control')))->toContain('no-store', 'private')
        ->and((string) $response->getContent())->toStartWith('%PDF-');
});

it('gives no letter that is not the case\'s', function () {
    tltIssue('en');

    $this->get('/en/track/case/'.$this->case.'/letters/'.DB::scalar('SELECT uuidv7()'))->assertNotFound();
});

it('sends a session without the case\'s proof back to the case page, and gives no PDF', function () {
    $letter = tltIssue('en');
    $other = (string) DB::scalar('SELECT uuidv7()');

    $this->get('/en/track/case/'.$other.'/letters/'.$letter->id)->assertRedirect(route('citizen.track.case'));

    $this->flushSession();
    $this->get('/en/track/case/'.$this->case.'/letters/'.$letter->id)->assertRedirect(route('citizen.track.case'));
});

it('marks the older copy replaced once a letter is issued again, newest first', function () {
    $old = tltIssue('en');
    $new = tltAsOwner(function () use ($old): object {
        $supervisor = test()->staff('Supervisor Tlt');
        DB::insert(
            "INSERT INTO cases.letters (case_id, kind, occasion_at, reissue_of, reissue_reason, requested_by)
             SELECT case_id, kind, occasion_at, id, 'Synthetic: the filer lost the letter.', ? FROM cases.letters WHERE id = ?",
            [$supervisor, $old->id],
        );
        app(IssueLetters::class)->handle();

        /** @var object{id: string, verify_code: string} $letter */
        $letter = DB::selectOne('SELECT id, verify_code FROM cases.letters WHERE reissue_of = ?', [$old->id]);

        return $letter;
    });

    $page = tltPage();

    expect(substr_count($page, 'data-letter="current"'))->toBe(1)
        ->and(substr_count($page, 'data-letter="replaced"'))->toBe(1)
        ->and($page)->toContain(e(__('track.letters.replaced')))
        ->and(strpos($page, $new->verify_code))->toBeLessThan(strpos($page, $old->verify_code));

    // The older copy still downloads: the filer may need what they were sent.
    $this->get('/en/track/case/'.$this->case.'/letters/'.$old->id)->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('shows no link once the letter\'s text is no longer kept, and gives no PDF', function () {
    $letter = tltIssue('en');
    tltAsOwner(fn () => DB::update(
        "UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
            woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?",
        [$this->case],
    ));

    $page = tltPage();

    expect($page)->toContain('data-letter="cleared"')
        ->and($page)->toContain(e(__('track.letters.cleared')))
        ->and($page)->not->toContain(e(route('citizen.track.letter', ['case' => $this->case, 'letter' => $letter->id])));
    $this->get('/en/track/case/'.$this->case.'/letters/'.$letter->id)->assertNotFound();
});

it('refuses a letter id that is not a UUID before asking the database', function () {
    $this->get('/en/track/case/'.$this->case.'/letters/not-a-uuid')->assertNotFound();
});
