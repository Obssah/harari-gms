<?php

use App\Actions\Citizen\CaseChoices;
use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Intake\RegisterCase;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Intake\Submission;
use Illuminate\Support\Facades\DB;

/*
| What the filer may do with their case now (issue #850; Q240):
| citizen.case_choices mirrors citizen.withdraw, citizen.rate and
| citizen.lodge_appeal, so the citizen site offers only what they take.
| Synthetic data only.
*/

function chcForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = {$columns[$c]}", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [$caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The choices with only the yes/no answers and the score. @return array{0: bool, 1: bool, 2: ?int, 3: bool} */
function chcFlags(string $caseId, string $proof): array
{
    $choices = app(CaseChoices::class)->handle($caseId, $proof);

    return [$choices['can_withdraw'], $choices['can_rate'], $choices['score'], $choices['can_appeal']];
}

beforeEach(function () {
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;
});

it('offers only withdrawing an open case', function () {
    expect(app(CaseChoices::class)->handle($this->case, $this->proof))->toBe([
        'can_withdraw' => true, 'can_rate' => false, 'score' => null, 'can_appeal' => false, 'rate_until' => null, 'appeal_until' => null,
    ]);
});

it('offers rating a decided case until its rating window ends, and appealing only after a Poor rating', function () {
    chcForce($this->case, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '1 day'"]);
    $choices = app(CaseChoices::class)->handle($this->case, $this->proof);
    $windowEnds = (string) DB::scalar('SELECT state_changed_at + cases.rating_window(c) FROM cases.cases c WHERE id = ?', [$this->case]);

    expect(chcFlags($this->case, $this->proof))->toBe([true, true, null, false])
        ->and($choices['rate_until'])->toBe($windowEnds)
        ->and($choices['appeal_until'])->toBeNull();

    app(CitizenCaseActions::class)->rate($this->case, $this->proof, 2);
    $choices = app(CaseChoices::class)->handle($this->case, $this->proof);

    expect(chcFlags($this->case, $this->proof))->toBe([true, false, 2, true])
        ->and($choices['appeal_until'])->toBe($windowEnds)
        ->and($choices['rate_until'])->toBe($windowEnds);

    app(CitizenCaseActions::class)->appeal($this->case, $this->proof, 'unfair');

    expect(chcFlags($this->case, $this->proof))->toBe([true, false, 2, false]);
});

it('offers nothing more once a good rating closes the case', function () {
    chcForce($this->case, ['state' => "'resolved'"]);
    app(CitizenCaseActions::class)->rate($this->case, $this->proof, 4);

    expect(chcFlags($this->case, $this->proof))->toBe([false, false, 4, false]);
});

it('offers neither rating nor appeal once the rating window has ended', function () {
    chcForce($this->case, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '15 days'"]);
    expect(chcFlags($this->case, $this->proof))->toBe([true, false, null, false]);
});

it('offers an appeal of a closure only when the closure takes one, within its window', function (string $reason, string $ago, bool $offered) {
    chcForce($this->case, ['state' => "'closed'", 'closure_reason' => "'{$reason}'", 'closed_at' => "now() - interval '{$ago}'"]);
    $choices = app(CaseChoices::class)->handle($this->case, $this->proof);

    expect(chcFlags($this->case, $this->proof))->toBe([false, false, null, $offered])
        ->and($choices['appeal_until'] !== null)->toBe($offered);

    if ($offered) {
        app(CitizenCaseActions::class)->appeal($this->case, $this->proof, 'wrongly_closed');
        expect(chcFlags($this->case, $this->proof)[3])->toBeFalse();
    }
})->with([
    ['redirected', '29 days', true],
    ['not_accepted', '1 day', true],
    ['not_accepted', '31 days', false],
    ['withdrawn', '1 day', false],
    ['no_response', '1 day', false],
    ['resolved', '1 day', false],
]);

it('offers no second appeal', function () {
    chcForce($this->case, ['state' => "'closed'", 'closure_reason' => "'redirected'", 'closed_at' => 'now()', 'appeal_count' => '1']);
    expect(chcFlags($this->case, $this->proof)[3])->toBeFalse();
});

it('needs the proof of this very case, and is the citizen role\'s only', function () {
    expect(fn () => app(CaseChoices::class)->handle($this->case, 'r.1.x'))->toThrow(CaseNotFound::class)
        ->and($this->asRole('gms_staff', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT * FROM citizen.case_choices(?::uuid, ?)', [$this->case, $this->proof])
        )))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT * FROM citizen.case_choices(?::uuid, ?)', [$this->case, $this->proof])
        )))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.case_choices(uuid, text)'::regprocedure, 'EXECUTE')"))->toBeFalse()
        ->and($this->asRole('gms_citizen', null, fn () => count(DB::select('SELECT * FROM citizen.case_choices(?::uuid, ?)', [$this->case, $this->proof]))))->toBe(1);
});
