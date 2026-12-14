<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Retaliation check-ins on the citizen site (screen A24; issue #870; Q124,
| Q250), with the proof the session holds: the offer after closure, then
| each check-in on its day. Synthetic cases and texts only.
*/

const TCK_PIN = '492107';

const TCK_REPORT = 'Synthetic: after the case closed, the office refused me a permit without reason.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TCK_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->receipt = (string) $filed->json('receipt');
    $this->post('/en/track', ['receipt' => $this->receipt, 'pin' => TCK_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tckAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Closes the case $days days ago, as the state machine would. */
function tckClose(int $days, string $reason = 'resolved', ?string $primary = null): void
{
    tckAsOwner(function () use ($days, $reason, $primary): void {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update(
            "UPDATE cases.cases SET state = 'closed', closure_reason = ?, primary_case_id = ?, closed_at = now() - make_interval(days => ?), state_changed_at = now() - make_interval(days => ?) WHERE id = ?",
            [$reason, $primary, $days, $days, test()->case],
        );
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });
}

/** The page, once a form's redirect lands on it. */
function tckPage(TestResponse $sent): string
{
    $sent->assertRedirect(url('/en/track/case').'#checkins-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('shows nothing about check-ins while the case is open', function () {
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->not->toContain('data-case="checkins"');
});

it('offers check-ins after closure, until the 30th day', function () {
    tckClose(2);
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<div class="checkins" id="checkins-'.$this->case.'" data-case="checkins">')
        ->and($html)->toContain('action="'.url('/en/track/case/'.$this->case.'/checkins').'" data-checkins="offer"')
        ->and($html)->toContain(e(__('track.checkins.offer', [], 'en')));
});

it('no longer offers them after the 30th day, or after a merge', function (int $days, string $reason) {
    $primary = $reason !== 'merged' ? null : (string) $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint the other was merged into.',
        'description_language' => 'en',
        'pin' => TCK_PIN,
    ])->json('case_id');
    tckClose($days, $reason, $primary);

    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->not->toContain('data-checkins="offer"');
})->with([
    'day 32' => [32, 'resolved'],
    'merged' => [1, 'merged'],
]);

it('chooses the check-ins once and lists them, none open yet', function () {
    tckClose(2);
    $html = tckPage($this->post('/en/track/case/'.$this->case.'/checkins'));

    expect($html)->toContain('data-checkins="chosen"')
        ->and($html)->not->toContain('data-checkins="offer"')
        ->and(substr_count($html, 'data-checkin="not-yet"'))->toBe(3)
        ->and($html)->toContain('<li data-checkin="30">')
        ->and($html)->toContain('<li data-checkin="180">');

    // A second choice, from an older page, is refused and said.
    DB::beginTransaction();
    $html = tckPage($this->post('/en/track/case/'.$this->case.'/checkins'));
    DB::rollBack();
    expect($html)->toContain('<p class="notice notice-warn" role="alert" data-checkins="error">'.e(__('track.checkins.not_now', [], 'en')).'</p>');
});

it('takes a no to a due check-in once', function () {
    // Closed 30 days ago, the last day to choose, so the first check-in is due today.
    tckClose(30);
    $this->post('/en/track/case/'.$this->case.'/checkins');

    $html = (string) $this->get('/en/track/case')->getContent();
    expect($html)->toContain('data-checkin-form="30"')
        ->and($html)->toContain('data-checkin="safety"')
        ->and($html)->toContain('<a href="'.url('/en/emergency').'">');

    $html = tckPage($this->post('/en/track/case/'.$this->case.'/checkins/30', ['answer' => 'no', 'description' => 'ignored']));
    expect($html)->toContain('data-checkins="answered"')
        ->and($html)->toContain('data-checkin-answer="no"')
        ->and($html)->not->toContain('data-checkin-form="30"')
        ->and(tckAsOwner(fn () => DB::selectOne('SELECT answer, follow_up_case_id FROM cases.retaliation_checkins WHERE case_id = ? AND after_days = 30', [$this->case])))
        ->answer->toBe('no')
        ->follow_up_case_id->toBeNull();
});

it('opens a follow-up case on a yes, in the page\'s language, and says how to see it', function () {
    // Closed 30 days ago, the last day to choose, so the first check-in is due today.
    tckClose(30);
    $this->post('/en/track/case/'.$this->case.'/checkins');

    $html = tckPage($this->post('/en/track/case/'.$this->case.'/checkins/30', ['answer' => 'yes', 'description' => TCK_REPORT]));
    $followUp = tckAsOwner(fn () => DB::selectOne(
        'SELECT f.reference, f.description_language FROM cases.retaliation_checkins r JOIN cases.cases f ON f.id = r.follow_up_case_id WHERE r.case_id = ? AND r.after_days = 30',
        [$this->case],
    ));

    expect($html)->toContain('data-checkins="reported"')
        ->and($html)->toContain('data-checkin-answer="yes"')
        ->and($html)->toContain(e(__('track.checkins.follow_up', ['reference' => $followUp->reference], 'en')))
        ->and($followUp->description_language)->toBe('en');

    // The same receipt and PIN open the follow-up too.
    $this->post('/en/track/leave');
    $this->post('/en/track', ['receipt' => $this->receipt, 'pin' => TCK_PIN])->assertRedirect('/en/track/case');
    expect((string) $this->get('/en/track/case')->getContent())->toContain(e($followUp->reference));
});

it('refuses an answer it cannot take, keeping what was written', function (array $data, string $key) {
    // Closed 30 days ago, the last day to choose, so the first check-in is due today.
    tckClose(30);
    $this->post('/en/track/case/'.$this->case.'/checkins');

    $html = tckPage($this->post('/en/track/case/'.$this->case.'/checkins/30', $data));

    expect($html)->toContain('<p class="error" id="checkin-'.$this->case.'-30-error" role="alert">'.e(__($key, [], 'en')).'</p>')
        ->and($html)->toContain('data-checkin-form="30"');
    if (isset($data['description'])) {
        expect($html)->toContain('>'.e($data['description']).'</textarea>');
    }
})->with([
    'no answer' => [['description' => 'Synthetic words'], 'track.checkins.choose_answer'],
    'yes with too little' => [['answer' => 'yes', 'description' => 'short'], 'track.checkins.say_more'],
]);

it('takes no answer to a check-in that is not due', function () {
    tckClose(2);
    $this->post('/en/track/case/'.$this->case.'/checkins');

    DB::beginTransaction();
    $this->post('/en/track/case/'.$this->case.'/checkins/90', ['answer' => 'no'])
        ->assertRedirect(url('/en/track/case').'#checkins-'.$this->case);
    DB::rollBack();

    expect(tckAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.retaliation_checkins WHERE case_id = ? AND answered_at IS NOT NULL', [$this->case])))->toBe(0);
});

it('knows only the 30, 90 and 180 day check-ins', function () {
    $this->post('/en/track/case/'.$this->case.'/checkins/45', ['answer' => 'no'])->assertNotFound();
});

it('takes nothing for a case this session has not opened', function () {
    $other = '00000000-0000-7000-8000-00000000f0f1';

    $this->post('/en/track/case/'.$other.'/checkins')->assertRedirect(url('/en/track/case'));
    $this->post('/en/track/case/'.$other.'/checkins/30', ['answer' => 'no'])->assertRedirect(url('/en/track/case'));
});

it('says until when only with the case\'s proof, and only the citizen role may ask', function () {
    expect(fn () => DB::transaction(fn () => DB::select('SELECT citizen.retaliation_checkins_until(?::uuid, ?)', [$this->case, 'not-the-proof'])))
        ->toThrow(QueryException::class, 'P0002');

    expect(tckAsOwner(fn (): array => array_map(
        fn (string $role): bool => (bool) DB::scalar("SELECT has_function_privilege(?, 'citizen.retaliation_checkins_until(uuid, text)', 'EXECUTE')", [$role]),
        ['public', 'gms_staff', 'gms_worker', 'gms_citizen'],
    )))->toBe([false, false, false, true]);
});
