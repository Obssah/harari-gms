<?php

use App\Actions\Citizen\CitizenCaseActions;
use App\Actions\Intake\RegisterCase;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Intake\Submission;
use Illuminate\Support\Facades\DB;

/*
| The case's own transfer cap, rating window and appeal window (issue
| #131; A28; sla-escalation.md §2.4, rule 10). Synthetic data only.
*/

/** Publish a new version of the default standard policy, as test set-up. */
function scpPublish(int $transferCap, int $ratingDays, int $appealDays): string
{
    return (string) DB::scalar(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count)
         SELECT v.policy_id, v.version + 1, v.ack_paper_working_days, v.first_response_working_days, v.resolution_days,
            ?, ?, ?, v.no_reply_days_with_channel, v.no_reply_days_without_channel, v.reopen_days,
            v.at_risk_pct, v.extension_max_days, v.extension_max_count
         FROM sla.sla_policy_versions v JOIN sla.sla_policies p ON p.id = v.policy_id
         WHERE p.category_id IS NULL AND p.priority = 'standard'
         ORDER BY v.version DESC LIMIT 1
         RETURNING id",
        [$appealDays, $ratingDays, $transferCap],
    );
}

/** @return array{0: string, 1: string} case id and proof */
function scpRegister(string $pin): array
{
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), $pin);

    return [$registered->caseId, $registered->proof];
}

function scpForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = {$columns[$c]}", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [$caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return array{0: int, 1: string, 2: string} */
function scpNumbers(string $caseId): array
{
    $row = DB::selectOne(
        'SELECT cases.transfer_cap(c) AS cap, cases.rating_window(c)::text AS rating, cases.appeal_window(c)::text AS appeal FROM cases.cases c WHERE c.id = ?',
        [$caseId],
    );

    return [(int) $row->cap, $row->rating, $row->appeal];
}

beforeEach(function () {
    [$this->old, $this->oldProof] = scpRegister('492107');
    $this->version = scpPublish(1, 7, 20);
    [$this->new, $this->newProof] = scpRegister('777123');
    $this->actions = new CitizenCaseActions;
});

it('reads the numbers of the version the case was registered with', function () {
    expect(scpNumbers($this->old))->toBe([2, '14 days', '30 days'])
        ->and(scpNumbers($this->new))->toBe([1, '7 days', '20 days'])
        ->and(DB::scalar('SELECT sla_policy_version_id FROM cases.cases WHERE id = ?', [$this->new]))->toBe($this->version);
});

it('gives an urgent case the urgent policy appeal window', function () {
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $urgent = (string) DB::scalar("INSERT INTO cases.cases (reference, is_urgent) VALUES ('GMS-2019-000931', true) RETURNING id");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(scpNumbers($urgent))->toBe([2, '14 days', '10 days']);
});

it('falls back to the constants for a case with no version', function () {
    $row = DB::selectOne(
        "SELECT cases.transfer_cap(c) AS cap, cases.rating_window(c)::text AS rating, cases.appeal_window(c)::text AS appeal
         FROM jsonb_populate_record(NULL::cases.cases, '{\"reference\": \"GMS-2019-000932\"}') c",
    );

    expect([(int) $row->cap, $row->rating, $row->appeal])->toBe([2, '14 days', '30 days']);
});

it('closes the rating window by the case version', function () {
    scpForce($this->old, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '8 days'"]);
    scpForce($this->new, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '8 days'"]);

    expect($this->actions->rate($this->old, $this->oldProof, 1))->toBeTrue()
        ->and(fn () => $this->actions->rate($this->new, $this->newProof, 1))->toThrow(TransitionNotAllowed::class);
});

it('closes the appeal window after a Poor rating by the case version', function () {
    scpForce($this->new, ['state' => "'resolved'", 'state_changed_at' => "now() - interval '6 days'"]);
    $this->actions->rate($this->new, $this->newProof, 1);
    scpForce($this->new, ['state_changed_at' => "now() - interval '8 days'"]);

    expect(fn () => $this->actions->appeal($this->new, $this->newProof, 'unfair'))->toThrow(TransitionNotAllowed::class);
});

it('closes the appeal window after a not-accepted closure by the case version', function () {
    foreach ([$this->old, $this->new] as $case) {
        scpForce($case, ['state' => "'closed'", 'closure_reason' => "'not_accepted'", 'closed_at' => "now() - interval '25 days'"]);
    }

    $this->actions->appeal($this->old, $this->oldProof, 'wrongly_closed');

    expect(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->old]))->toBe('appeal')
        ->and(fn () => $this->actions->appeal($this->new, $this->newProof, 'wrongly_closed'))->toThrow(TransitionNotAllowed::class);
});

it('escalates at the transfer cap of the case version', function () {
    scpForce($this->old, ['transfer_count' => '1']);
    scpForce($this->new, ['transfer_count' => '1']);

    expect((int) DB::scalar('SELECT sla.escalate_at(?::uuid, now())', [$this->old]))->toBe(0)
        ->and((int) DB::scalar('SELECT sla.escalate_at(?::uuid, now())', [$this->new]))->toBe(3)
        ->and(DB::scalar('SELECT reason FROM sla.escalation_events WHERE case_id = ?', [$this->new]))->toBe('transfer_cap');
});

it('lets no runtime role call the helpers directly', function () {
    expect(DB::select(
        "SELECT p.oid::regprocedure::text AS fn, r FROM pg_proc p CROSS JOIN unnest(ARRAY['gms_staff', 'gms_worker', 'gms_citizen']) r
         WHERE p.pronamespace = 'cases'::regnamespace AND p.proname IN ('transfer_cap', 'rating_window', 'appeal_window')
           AND p.pronargs = 1 AND has_function_privilege(r, p.oid, 'EXECUTE')",
    ))->toBe([]);
});
