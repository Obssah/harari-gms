<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Withdraw, rate and appeal on the citizen site (screens A17, A21, A22;
| issue #850; Q240), with the proof the session holds. The page offers only
| what citizen.case_choices allows. Synthetic cases and texts only.
*/

const TCS_PIN = '492107';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => TCS_PIN,
    ])->assertCreated();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TCS_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Sets the case's columns as the owner, then back to gms_citizen. */
function tcsForce(array $columns): void
{
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = {$columns[$c]}", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [test()->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET LOCAL ROLE gms_citizen');
}

/** The case's state, closure reason, rating and appeal, read as the owner. @return array<string, mixed> */
function tcsCase(): array
{
    DB::statement('RESET ROLE');
    $row = (array) DB::selectOne(
        'SELECT c.state, c.closure_reason, c.appeal_count, r.score, r.comment, r.comment_language, a.grounds_code, a.grounds, a.grounds_language
         FROM cases.cases c LEFT JOIN cases.ratings r ON r.case_id = c.id LEFT JOIN cases.appeals a ON a.case_id = c.id WHERE c.id = ?',
        [test()->case],
    );
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $row;
}

/** Posts to one of the case's choice forms. */
function tcsPost(string $choice, array $data = [], string $locale = 'en'): TestResponse
{
    return test()->post('/'.$locale.'/track/case/'.test()->case.'/'.$choice, $data);
}

/** The case page; the redirect back from a form lands here. */
function tcsPage(TestResponse $sent): string
{
    $sent->assertRedirect(url('/en/track/case').'#case-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('offers only withdrawing an open case, behind a confirmation', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('<details class="withdraw" data-choice="withdraw">')
        ->and($html)->toContain('<input type="checkbox" name="confirm" value="1" required>')
        ->and($html)->toContain('data-choice="pressure"')
        ->and($html)->toContain('<a href="'.url('/en/emergency').'">')
        ->and($html)->not->toContain('data-choice="rate"')
        ->and($html)->not->toContain('data-choice="appeal"');
});

it('withdraws only once the filer confirms, then offers nothing more', function () {
    $html = tcsPage(tcsPost('withdraw'));
    expect($html)->toContain('<details class="withdraw" data-choice="withdraw" open>')
        ->and($html)->toContain('<p class="error" id="withdraw-'.$this->case.'-error" role="alert">'.e(__('track.withdraw.confirm_needed', [], 'en')).'</p>')
        ->and(tcsCase()['state'])->toBe('registered');

    $html = tcsPage(tcsPost('withdraw', ['confirm' => '1']));
    expect($html)->toContain(e(__('track.withdraw.done', [], 'en')))
        ->and($html)->toContain('data-stage="closed"')
        ->and($html)->not->toContain('data-choice="withdraw"')
        ->and(tcsCase())->state->toBe('closed')->closure_reason->toBe('withdrawn');

    // A second try is refused by the database too.
    expect(tcsPage(tcsPost('withdraw', ['confirm' => '1'])))->toContain('data-choice="error"')
        ->and(tcsCase()['closure_reason'])->toBe('withdrawn');
});

it('rates a decision with a comment in the page language, which closes it', function () {
    tcsForce(['state' => "'resolved'"]);

    $html = (string) $this->get('/am/track/case')->assertOk()->getContent();
    expect($html)->toContain('data-choice="rate"')
        ->and($html)->toContain('<input type="radio" name="score" value="5" required >')
        ->and($html)->not->toContain('data-choice="appeal"');

    tcsPost('rate', ['score' => '4', 'comment' => '  Synthetic: thank you.  '], 'am')->assertRedirect();

    expect(tcsCase())->state->toBe('closed')->score->toBe(4)->comment->toBe('Synthetic: thank you.')->comment_language->toBe('am');

    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();
    expect($html)->toContain(e(__('track.rate.done', [], 'en')))
        ->and($html)->toContain(e(__('track.rate.given', ['score' => 4], 'en')))
        ->and($html)->not->toContain('data-choice="rate"');
});

it('asks for a score, and keeps the comment', function () {
    tcsForce(['state' => "'resolved'"]);

    $html = tcsPage(tcsPost('rate', ['comment' => 'Synthetic: unclear decision.']));

    expect($html)->toContain('<p class="error" id="rate-'.$this->case.'-error" role="alert">'.e(__('track.rate.choose', [], 'en')).'</p>')
        ->and($html)->toContain('>Synthetic: unclear decision.</textarea>')
        ->and(tcsCase()['score'])->toBeNull();
});

it('opens the appeal after a Poor rating, and lodges it once', function () {
    tcsForce(['state' => "'resolved'"]);

    $html = tcsPage(tcsPost('rate', ['score' => '2']));
    expect($html)->toContain(e(__('track.rate.done_poor', [], 'en')))
        ->and($html)->toContain('data-choice="appeal"')
        ->and($html)->toContain('<input type="radio" name="grounds_code" value="facts_ignored" required >')
        ->and(tcsCase())->state->toBe('resolved')->score->toBe(2);

    // No grounds: refused, and the explanation stays in the form.
    $html = tcsPage(tcsPost('appeal', ['grounds' => 'Synthetic: the permit papers were not read.']));
    expect($html)->toContain('<p class="error" id="appeal-'.$this->case.'-error" role="alert">'.e(__('track.appeal.choose', [], 'en')).'</p>')
        ->and($html)->toContain('>Synthetic: the permit papers were not read.</textarea>');

    $html = tcsPage(tcsPost('appeal', ['grounds_code' => 'facts_ignored', 'grounds' => 'Synthetic: the permit papers were not read.']));
    expect($html)->toContain(e(__('track.appeal.done', [], 'en')))
        ->and($html)->toContain('data-stage="appeal"')
        ->and($html)->not->toContain('data-choice="appeal"')
        ->and(tcsCase())->state->toBe('appeal')->appeal_count->toBe(1)
        ->grounds_code->toBe('facts_ignored')->grounds_language->toBe('en');
});

it('offers the appeal of a redirected closure until its window ends', function () {
    tcsForce(['state' => "'closed'", 'closure_reason' => "'redirected'", 'closed_at' => "now() - interval '29 days'"]);
    expect((string) $this->get('/en/track/case')->getContent())->toContain('data-choice="appeal"');

    tcsForce(['closed_at' => "now() - interval '31 days'"]);
    expect((string) $this->get('/en/track/case')->getContent())->not->toContain('data-choice="appeal"');

    // Sent anyway, the database refuses it.
    $html = tcsPage(tcsPost('appeal', ['grounds_code' => 'wrongly_closed']));
    expect($html)->toContain('<p class="notice notice-warn" role="alert" data-choice="error">'.e(__('track.choice.not_now', [], 'en')).'</p>')
        ->and(tcsCase()['appeal_count'])->toBe(0);
});

it('acts on no case the session does not hold', function () {
    $other = (string) $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about another office.',
        'description_language' => 'en',
        'pin' => TCS_PIN,
    ])->assertCreated()->json('case_id');

    $this->post('/en/track/case/'.$other.'/withdraw', ['confirm' => '1'])->assertRedirect('/en/track/case');

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$other]))->toBe('registered');
    DB::statement('SET LOCAL ROLE gms_citizen');
});
