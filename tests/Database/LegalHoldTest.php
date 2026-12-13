<?php

use App\Actions\Audit\LegalHolds;
use App\Actions\Intake\RegisterCase;
use App\Domain\Audit\LegalHoldAlreadyReleased;
use App\Domain\Audit\LegalHoldNotFound;
use App\Domain\Audit\LegalHoldReason;
use App\Domain\Audit\LegalHoldRefused;
use App\Domain\Audit\LegalHoldScope;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Legal holds (issue #82; data-model.md §9; Q47). Synthetic cases only.
*/

const LH_REASON = 'Synthetic: a court has asked for the file to be kept.';

/** @param  list<string>  $roles */
function lhStaff(string $name, array $roles): StaffUser
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function lhStepUp(StaffUser $user, string $action, ?string $caseId = null): void
{
    StaffContext::run($user->id, fn () => DB::select('SELECT access.record_step_up(?, ?::uuid)', [$action, $caseId]));
}

function lhCase(?string $office = null): string
{
    $id = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'en', description: 'Synthetic complaint for a hold.', descriptionLanguage: 'en',
    ), '492107')->caseId;

    if ($office !== null) {
        // Routing to an office comes with the directory (Lane 2); set it directly.
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::update('UPDATE cases.cases SET lead_office_id = ? WHERE id = ?', [$office, $id]);
        DB::statement('SET LOCAL session_replication_role = origin');
    }

    return $id;
}

/** Places a hold as $user, with a fresh step-up. */
function lhPlace(StaffUser $user, LegalHoldScope $scope, ?string $target): string
{
    lhStepUp($user, LegalHolds::PLACE_ACTION, $scope === LegalHoldScope::Case ? $target : null);

    return app(LegalHolds::class)->place($user, $scope, $target, LegalHoldReason::Litigation, LH_REASON, '192.0.2.10');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lh');
    $this->approver = $this->staff('Approver Lh');
    $this->dpo = lhStaff('Dpo Lh', ['dpo']);
    $this->dpo2 = lhStaff('Dpo Two Lh', ['dpo']);
    $this->auditor = lhStaff('Auditor Lh', ['auditor']);
    $this->officer = lhStaff('Officer Lh', ['case_officer']);
    $this->holds = app(LegalHolds::class);
});

it('holds one case, audited, and nothing else', function () {
    $case = lhCase();
    $other = lhCase();
    $hold = lhPlace($this->dpo, LegalHoldScope::Case, $case);

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'legal_hold.placed'");

    expect($this->holds->caseOnHold($case))->toBeTrue()
        ->and($this->holds->caseOnHold($other))->toBeFalse()
        ->and($event)->actor_kind->toBe('staff')->actor_ref->toBe($this->dpo->id)->actor_role->toBe('dpo')
        ->case_id->toBe($case)->subject->toBe("audit.legal_holds:{$hold}")->ip->toBe('192.0.2.10')
        ->and(json_decode($event->data, true))->toMatchArray(['scope' => 'case', 'reason_code' => 'litigation'])
        ->and(json_decode($event->data, true))->not->toHaveKey('office_id')
        ->and($event->data)->not->toContain('court');
});

it('holds every case of one lead office, or every case', function () {
    $office = '00000000-0000-4000-8000-0000000000a1';
    $inOffice = lhCase($office);
    $elsewhere = lhCase('00000000-0000-4000-8000-0000000000b2');
    $officeHold = lhPlace($this->dpo, LegalHoldScope::Office, $office);

    expect($this->holds->caseOnHold($inOffice))->toBeTrue()
        ->and($this->holds->caseOnHold($elsewhere))->toBeFalse();

    lhStepUp($this->auditor, LegalHolds::RELEASE_ACTION);
    $this->holds->release($this->auditor, $officeHold, null, 'Synthetic: the matter is settled.');
    $allHold = lhPlace($this->dpo, LegalHoldScope::All, null);

    expect($this->holds->caseOnHold($inOffice))->toBeTrue()
        ->and($this->holds->caseOnHold($elsewhere))->toBeTrue()
        ->and($this->holds->caseOnHold('00000000-0000-4000-8000-000000000000'))->toBeTrue()
        ->and($allHold)->not->toBe($officeHold);
});

it('is lifted by another DPO or an auditor, with step-up, once', function () {
    $case = lhCase();
    $hold = lhPlace($this->dpo, LegalHoldScope::Case, $case);

    lhStepUp($this->dpo, LegalHolds::RELEASE_ACTION, $case);
    expect(fn () => $this->holds->release($this->dpo, $hold, $case, 'Synthetic: I placed it myself.'))->toThrow(LegalHoldRefused::class)
        ->and(fn () => $this->holds->release($this->officer, $hold, $case, 'Synthetic: not my role at all.'))->toThrow(LegalHoldRefused::class)
        ->and(fn () => $this->holds->release($this->dpo2, $hold, $case, 'Synthetic: no step-up given.'))->toThrow(StepUpRequired::class)
        ->and($this->holds->caseOnHold($case))->toBeTrue();

    lhStepUp($this->dpo2, LegalHolds::RELEASE_ACTION, $case);
    $this->holds->release($this->dpo2, $hold, $case, 'Synthetic: the court released the file.', '192.0.2.11');

    $row = DB::selectOne('SELECT released_by, release_reason, release_step_up_grant_id FROM audit.legal_holds WHERE id = ?', [$hold]);
    lhStepUp($this->auditor, LegalHolds::RELEASE_ACTION, $case);

    expect($this->holds->caseOnHold($case))->toBeFalse()
        ->and($row)->released_by->toBe($this->dpo2->id)->release_reason->toBe('Synthetic: the court released the file.')
        ->and($row->release_step_up_grant_id)->not->toBeNull()
        ->and(DB::selectOne("SELECT actor_ref, actor_role FROM audit.events WHERE action = 'legal_hold.released'"))
        ->actor_ref->toBe($this->dpo2->id)->actor_role->toBe('dpo')
        ->and(fn () => $this->holds->release($this->auditor, $hold, $case, 'Synthetic: a second time.'))->toThrow(LegalHoldAlreadyReleased::class)
        ->and(fn () => $this->holds->release($this->auditor, '00000000-0000-4000-8000-000000000000', null, 'Synthetic: no such hold.'))->toThrow(LegalHoldNotFound::class);
});

it('is placed only by a DPO, with step-up, on a case they can see', function () {
    $case = lhCase();
    lhStepUp($this->auditor, LegalHolds::PLACE_ACTION, $case);
    lhStepUp($this->officer, LegalHolds::PLACE_ACTION, $case);

    expect(fn () => $this->holds->place($this->auditor, LegalHoldScope::Case, $case, LegalHoldReason::Audit, LH_REASON))->toThrow(LegalHoldRefused::class)
        ->and(fn () => $this->holds->place($this->officer, LegalHoldScope::Case, $case, LegalHoldReason::Audit, LH_REASON))->toThrow(LegalHoldRefused::class)
        ->and(fn () => $this->holds->place($this->dpo, LegalHoldScope::Case, $case, LegalHoldReason::Audit, LH_REASON))->toThrow(StepUpRequired::class)
        ->and(fn () => lhPlace($this->dpo, LegalHoldScope::Case, '00000000-0000-4000-8000-000000000000'))->toThrow(LegalHoldNotFound::class);

    // A grant for the wrong case, or a wider hold, does not do.
    lhStepUp($this->dpo, LegalHolds::PLACE_ACTION, lhCase());
    expect(fn () => $this->holds->place($this->dpo, LegalHoldScope::Case, $case, LegalHoldReason::Audit, LH_REASON))->toThrow(StepUpRequired::class)
        ->and(fn () => $this->holds->place($this->dpo, LegalHoldScope::All, null, LegalHoldReason::Audit, LH_REASON))->toThrow(StepUpRequired::class)
        ->and(DB::scalar('SELECT count(*) FROM audit.legal_holds'))->toBe(0);

    // A DPO excluded from the case cannot hold it either.
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$case, $this->dpo->id]);
    expect(fn () => lhPlace($this->dpo, LegalHoldScope::Case, $case))->toThrow(LegalHoldNotFound::class);
});

it('refuses an incomplete hold', function (LegalHoldScope $scope, ?string $target, string $reason) {
    lhStepUp($this->dpo, LegalHolds::PLACE_ACTION, $scope === LegalHoldScope::Case ? $target : null);

    expect(fn () => $this->holds->place($this->dpo, $scope, $target, LegalHoldReason::Other, $reason))->toThrow(InvalidArgumentException::class);
})->with([
    'a case hold without a case' => [LegalHoldScope::Case, null, LH_REASON],
    'an all hold with a target' => [LegalHoldScope::All, '00000000-0000-4000-8000-0000000000a1', LH_REASON],
    'a short reason' => [LegalHoldScope::All, null, 'Too short'],
    'a blank reason' => [LegalHoldScope::All, null, str_repeat(' ', 20)],
]);

it('is changed only by its release, and never deleted', function () {
    $hold = lhPlace($this->dpo, LegalHoldScope::All, null);
    $change = fn (string $sql) => fn () => DB::transaction(fn () => DB::statement($sql, [$hold]));

    expect($change("UPDATE audit.legal_holds SET reason = 'Synthetic: rewritten reason.' WHERE id = ?"))->toThrow(QueryException::class, 'only ever released')
        ->and($change('DELETE FROM audit.legal_holds WHERE id = ?'))->toThrow(QueryException::class, 'only ever released')
        ->and(fn () => DB::transaction(fn () => DB::statement('TRUNCATE audit.legal_holds')))->toThrow(QueryException::class)
        ->and($change("UPDATE audit.legal_holds SET released_by = placed_by, released_at = now(), release_reason = 'Synthetic: by the placer.', release_step_up_grant_id = gen_random_uuid() WHERE id = ?"))
        ->toThrow(QueryException::class, 'legal_holds_four_eyes')
        ->and($change('UPDATE audit.legal_holds SET released_at = now() WHERE id = ?'))->toThrow(QueryException::class, 'legal_holds_release_whole');

    lhStepUp($this->dpo2, LegalHolds::RELEASE_ACTION);
    $this->holds->release($this->dpo2, $hold, null, 'Synthetic: the matter is settled.');

    expect($change("UPDATE audit.legal_holds SET release_reason = 'Synthetic: rewritten release.' WHERE id = ?"))->toThrow(QueryException::class, 'only ever released');
});

it('shows holds to auditors and the DPO only, and changes them through the functions only', function () {
    lhPlace($this->dpo, LegalHoldScope::All, null);
    $count = fn (StaffUser $u) => $this->asRole('gms_staff', $u->id, fn () => DB::scalar('SELECT count(*) FROM audit.legal_holds'));

    expect($count($this->dpo))->toBe(1)
        ->and($count($this->auditor))->toBe(1)
        ->and($count($this->officer))->toBe(0)
        ->and($this->asRole('gms_worker', null, fn () => DB::scalar("SELECT audit.case_on_hold('00000000-0000-4000-8000-000000000000')")))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->dpo->id, fn () => DB::insert(
            "INSERT INTO audit.legal_holds (scope_kind, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('all', 'other', ?, ?, gen_random_uuid())",
            [LH_REASON, $this->dpo->id],
        ))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->dpo->id, fn () => DB::update('UPDATE audit.legal_holds SET released_at = now()'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select("SELECT audit.case_on_hold('00000000-0000-4000-8000-000000000000')"))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::select("SELECT audit.place_legal_hold('all', NULL, NULL, 'other', 'x', NULL)"))))->toBeTrue();
});

it('lists the holds, open ones first and newest first, with who placed and lifted them (#562)', function () {
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-LH', 'Synthetic held office') RETURNING id");
    $case = lhCase();
    $caseHold = lhPlace($this->dpo, LegalHoldScope::Case, $case);
    $officeHold = lhPlace($this->dpo, LegalHoldScope::Office, $office);
    $allHold = lhPlace($this->dpo, LegalHoldScope::All, null);
    lhStepUp($this->auditor, LegalHolds::RELEASE_ACTION);
    $this->holds->release($this->auditor, $allHold, null, 'Synthetic: the matter is settled.');

    // An auditor with no case scope sees every hold, but not the held case's reference.
    $blind = StaffUser::query()->findOrFail($this->staff('Blind Auditor Lh'));
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'auditor', 'region', ?, ?)",
        [$blind->id, $this->granter, $this->approver],
    );
    $list = fn (StaffUser $u): array => $this->asRole('gms_staff', $u->id, fn (): array => $this->holds->list($u));
    $reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$case]);

    $seen = $list($this->dpo);
    expect(array_column($seen, 'id'))->toBe([$officeHold, $caseHold, $allHold])
        ->and($seen[0])->toMatchArray([
            'scope_kind' => 'office', 'case_id' => null, 'case_reference' => null, 'office_id' => $office, 'office_code' => 'OFF-LH',
            'office_name' => 'Synthetic held office', 'reason_code' => 'litigation', 'reason' => LH_REASON,
            'placed_by' => $this->dpo->id, 'placed_by_name' => 'Dpo Lh', 'released_by' => null, 'released_by_name' => null,
            'released_at' => null, 'release_reason' => null,
        ])
        ->and($seen[1])->toMatchArray(['scope_kind' => 'case', 'case_id' => $case, 'case_reference' => $reference, 'office_name' => null])
        ->and($seen[2])->toMatchArray([
            'scope_kind' => 'all', 'released_by' => $this->auditor->id, 'released_by_name' => 'Auditor Lh',
            'release_reason' => 'Synthetic: the matter is settled.',
        ])
        ->and($seen[2]['released_at'])->not->toBeNull()
        ->and(array_column($list($blind), 'case_reference', 'id'))->toBe([$officeHold => null, $caseHold => null, $allHold => null])
        ->and(array_column($list($blind), 'case_id'))->toBe([null, $case, null])
        ->and($list($this->officer))->toBe([]);
});
