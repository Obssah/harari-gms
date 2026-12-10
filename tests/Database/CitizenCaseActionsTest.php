<?php

use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Intake\RegisterCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\Submission;
use Illuminate\Support\Facades\DB;

/*
| The citizen's own actions (issue #68; domain-model.md §1.3 T14, T15,
| T16, T19; Q44). Synthetic data only.
*/

function caForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = {$columns[$c]}", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [$caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function caCase(string $caseId): object
{
    return DB::selectOne('SELECT state, closure_reason, appeal_count FROM cases.cases WHERE id = ?', [$caseId]);
}

/** @return list<string> */
function caEvents(string $caseId): array
{
    return array_map(
        fn (object $e): string => $e->actor_kind.' '.$e->action.' '.(json_decode($e->data, true)['transition'] ?? json_decode($e->data, true)['score'] ?? ''),
        DB::select('SELECT actor_kind, action, data FROM audit.events WHERE case_id = ? ORDER BY id', [$caseId]),
    );
}

beforeEach(function () {
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
    $this->actions = new CitizenCaseActions;
});

it('withdraws an open case (T19)', function () {
    $this->actions->withdraw($this->case, $this->proof);

    expect(caCase($this->case))
        ->state->toBe('closed')
        ->closure_reason->toBe('withdrawn')
        ->and(caEvents($this->case))->toBe(['citizen case.state_changed t1', 'citizen case.state_changed t19'])
        ->and(fn () => $this->actions->withdraw($this->case, $this->proof))->toThrow(TransitionNotAllowed::class);
});

it('needs the proof of this very case', function () {
    $other = app(RegisterCase::class)->handle(new Submission(
        channel: 'app', locale: 'am', description: 'Another synthetic complaint.', descriptionLanguage: 'am',
    ), '777123');

    expect(fn () => $this->actions->withdraw($this->case, $other->proof))->toThrow(CaseNotFound::class)
        ->and(fn () => $this->actions->withdraw($this->case, 'r.1.x'))->toThrow(CaseNotFound::class)
        ->and(caCase($this->case)->state)->toBe('registered');
});

it('closes the case at once on a rating above Poor (T15)', function () {
    caForce($this->case, ['state' => "'resolved'"]);

    expect($this->actions->rate($this->case, $this->proof, 4, 'Thank you.', 'en'))->toBeFalse()
        ->and(caCase($this->case))->state->toBe('closed')->closure_reason->toBe('resolved')
        ->and(caEvents($this->case))->toBe(['citizen case.state_changed t1', 'citizen case.rated 4', 'system case.state_changed t15'])
        ->and(DB::selectOne('SELECT score, comment, comment_language FROM cases.ratings WHERE case_id = ?', [$this->case]))
        ->score->toBe(4)->comment->toBe('Thank you.')->comment_language->toBe('en');
});

it('unlocks one appeal on a Poor rating (T14, Q44)', function (int $score) {
    caForce($this->case, ['state' => "'resolved'"]);

    expect($this->actions->rate($this->case, $this->proof, $score))->toBeTrue()
        ->and(caCase($this->case)->state)->toBe('resolved');

    $this->actions->appeal($this->case, $this->proof, 'unfair', 'Synthetic: the decision ignored the permit dates.', 'en');

    expect(caCase($this->case))->state->toBe('appeal')->appeal_count->toBe(1)
        ->and(DB::selectOne('SELECT grounds_code, grounds_language FROM cases.appeals WHERE case_id = ?', [$this->case]))
        ->grounds_code->toBe('unfair')->grounds_language->toBe('en')
        ->and(fn () => $this->actions->appeal($this->case, $this->proof, 'unfair'))->toThrow(TransitionNotAllowed::class);
})->with([1, 2]);

it('takes one rating, only on a decided case, within the window', function () {
    expect(fn () => $this->actions->rate($this->case, $this->proof, 4))->toThrow(TransitionNotAllowed::class);

    caForce($this->case, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '15 days'"]);
    expect(fn () => $this->actions->rate($this->case, $this->proof, 2))->toThrow(TransitionNotAllowed::class);

    caForce($this->case, ['state_changed_at' => "now() - interval '13 days'"]);
    expect($this->actions->rate($this->case, $this->proof, 2))->toBeTrue()
        ->and(fn () => $this->actions->rate($this->case, $this->proof, 1))->toThrow(TransitionRefused::class)
        ->and(fn () => $this->actions->rate($this->case, $this->proof, 6))->toThrow(InvalidArgumentException::class);
});

it('refuses an appeal after a decision without a Poor rating, or after the window', function () {
    caForce($this->case, ['state' => "'resolved'"]);
    expect(fn () => $this->actions->appeal($this->case, $this->proof, 'unfair'))->toThrow(TransitionNotAllowed::class);

    $this->actions->rate($this->case, $this->proof, 1);
    caForce($this->case, ['state_changed_at' => "now() - interval '15 days'"]);
    expect(fn () => $this->actions->appeal($this->case, $this->proof, 'unfair'))->toThrow(TransitionNotAllowed::class)
        ->and(caCase($this->case)->state)->toBe('resolved');
});

it('appeals a redirected or not-accepted closure within 30 days (T16)', function (string $closure, string $closedAgo, bool $allowed) {
    caForce($this->case, ['state' => "'closed'", 'closure_reason' => "'{$closure}'", 'closed_at' => "now() - interval '{$closedAgo}'"]);
    $appeal = fn () => $this->actions->appeal($this->case, $this->proof, 'wrongly_closed');

    if ($allowed) {
        $appeal();
        expect(caCase($this->case)->state)->toBe('appeal');
    } else {
        expect($appeal)->toThrow(TransitionNotAllowed::class);
    }
})->with([
    ['redirected', '29 days', true],
    ['not_accepted', '1 day', true],
    ['not_accepted', '31 days', false],
    ['withdrawn', '1 day', false],
    ['no_response', '1 day', false],
    ['resolved', '1 day', false],
]);

it('checks the grounds code before calling the database', function () {
    expect(fn () => $this->actions->appeal($this->case, $this->proof, 'because'))->toThrow(InvalidArgumentException::class);
});

it('lets the citizen role act only through these functions, and staff not at all', function () {
    expect($this->asRole('gms_citizen', null, fn () => $this->isDenied(
        fn () => DB::insert('INSERT INTO cases.ratings (case_id, score) VALUES (?, 5)', [$this->case])
    )))->toBeTrue()
        ->and($this->asRole('gms_citizen', null, fn () => $this->isDenied(
            fn () => DB::select("SELECT cases.apply_transition(?::uuid, 'withdraw_case', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL)", [$this->case])
        )))->toBeTrue()
        ->and($this->asRole('gms_staff', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT citizen.withdraw(?::uuid, ?)', [$this->case, $this->proof])
        )))->toBeTrue()
        ->and($this->asRole('gms_citizen', null, function () {
            DB::select('SELECT citizen.withdraw(?::uuid, ?)', [$this->case, $this->proof]);

            return true;
        }))->toBeTrue();
});
