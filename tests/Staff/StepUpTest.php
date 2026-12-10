<?php

use App\Actions\Access\GrantStepUp;
use App\Models\StaffUser;
use App\Support\Auth\StepUp;
use App\Support\Auth\StepUpRequired;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| Step-up (ADR-0023; data-model.md §3.7, §11 rule 5; staff-console-map.md
| C01b). Fixtures by the test superuser; everything else as gms_staff with
| the person's own app.staff_id, as on the staff site. Synthetic data only.
*/

const STEPUP_PASSWORD = 'synthetic-password-3';
const STEPUP_CASE = '00000000-0000-7000-8000-0000000000c1';
const STEPUP_OTHER_CASE = '00000000-0000-7000-8000-0000000000c2';
const STEPUP_IP = '10.30.0.5';

function stepUpStaff(string $email, string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = STEPUP_PASSWORD;
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/**
 * Run $callback as gms_staff signed in as $user, in a savepoint. SET LOCAL
 * lasts until the test's own transaction ends, not the savepoint, so the
 * role is set back by hand.
 */
function stepUpAs(StaffUser $user, Closure $callback): mixed
{
    return DB::transaction(function () use ($user, $callback) {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);

        try {
            return $callback();
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

/**
 * @return list<array{action: string, case_id: string|null, data: array<string, mixed>, source_ip: string|null}>
 */
function stepUpEvents(string $staffId): array
{
    return array_map(fn (object $row): array => [
        'action' => $row->action,
        'case_id' => $row->case_id,
        'data' => json_decode($row->data, true),
        'source_ip' => $row->source_ip,
    ], DB::select('SELECT action, case_id, data::text AS data, host(source_ip) AS source_ip FROM audit.events WHERE actor_ref = ? ORDER BY id', [$staffId]));
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = stepUpStaff('step1@gms.invalid', $this->secret);
    $this->code = fn (): string => (new Google2FA)->getCurrentOtp($this->secret);
});

it('grants one action on one case for a fresh code, audited with the staff IP', function () {
    $granted = stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle(
        $this->user, 'evidence.download_original', STEPUP_CASE, ($this->code)(), STEPUP_IP,
    ));

    $grant = DB::selectOne('SELECT action, case_id, used_at, expires_at - granted_at AS lasts FROM access.step_up_grants WHERE staff_user_id = ?', [$this->user->id]);

    expect($granted)->toBeTrue()
        ->and($grant->action)->toBe('evidence.download_original')
        ->and($grant->case_id)->toBe(STEPUP_CASE)
        ->and($grant->used_at)->toBeNull()
        ->and($grant->lasts)->toBe('00:05:00')
        ->and(stepUpEvents($this->user->id))->toBe([[
            'action' => 'auth.step_up',
            'case_id' => STEPUP_CASE,
            'data' => ['for' => 'evidence.download_original'],
            'source_ip' => STEPUP_IP,
        ]]);
});

it('lets the grant be spent once, for that action and case only', function () {
    stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'evidence.download_original', STEPUP_CASE, ($this->code)(), STEPUP_IP));

    $spend = fn (string $action, ?string $case) => stepUpAs($this->user, fn () => StepUp::consume($action, $case));

    expect(fn () => $spend('evidence.download_original', STEPUP_OTHER_CASE))->toThrow(StepUpRequired::class)
        ->and(fn () => $spend('identity.unseal_approve', STEPUP_CASE))->toThrow(StepUpRequired::class)
        ->and(fn () => $spend('evidence.download_original', null))->toThrow(StepUpRequired::class)
        ->and($spend('evidence.download_original', STEPUP_CASE))->toBeString()
        ->and(fn () => $spend('evidence.download_original', STEPUP_CASE))->toThrow(StepUpRequired::class);
});

it('refuses an expired grant', function () {
    stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, ($this->code)(), STEPUP_IP));
    DB::update("UPDATE access.step_up_grants SET granted_at = granted_at - interval '6 minutes', expires_at = expires_at - interval '6 minutes'");

    expect(fn () => stepUpAs($this->user, fn () => StepUp::consume('export.bulk')))->toThrow(StepUpRequired::class);
});

it('refuses a wrong code, counts it towards the lock, and audits it', function () {
    $granted = stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, '000000', STEPUP_IP));

    expect($granted)->toBeFalse()
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants'))->toBe(0)
        ->and(DB::scalar('SELECT failed_sign_ins FROM access.staff_users WHERE id = ?', [$this->user->id]))->toBe(1)
        ->and(stepUpEvents($this->user->id))->toBe([[
            'action' => 'auth.step_up_failed',
            'case_id' => null,
            'data' => ['for' => 'export.bulk'],
            'source_ip' => STEPUP_IP,
        ]]);
});

it('refuses a code that was already accepted', function () {
    $code = ($this->code)();

    expect(stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, $code, STEPUP_IP)))->toBeTrue()
        ->and(stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, $code, STEPUP_IP)))->toBeFalse();
});

it('never spends another person\'s grant', function () {
    $other = stepUpStaff('step2@gms.invalid', (new Google2FA)->generateSecretKey());
    stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, ($this->code)(), STEPUP_IP));

    expect(fn () => stepUpAs($other, fn () => StepUp::consume('export.bulk')))->toThrow(StepUpRequired::class)
        ->and(stepUpAs($other, fn () => DB::scalar('SELECT count(*) FROM access.step_up_grants')))->toBe(0)
        ->and(stepUpAs($this->user, fn () => DB::scalar('SELECT count(*) FROM access.step_up_grants')))->toBe(1);
});

it('gives staff no direct way to write or revive a grant', function (string $sql) {
    stepUpAs($this->user, fn () => app(GrantStepUp::class)->handle($this->user, 'export.bulk', null, ($this->code)(), STEPUP_IP));

    expect(stepUpAs($this->user, fn () => $this->isDenied(fn () => DB::statement($sql, [$this->user->id]))))->toBeTrue();
})->with([
    'insert' => ["INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'export.bulk', now(), now() + interval '5 minutes')"],
    'extend' => ["UPDATE access.step_up_grants SET expires_at = expires_at + interval '1 hour' WHERE staff_user_id = ?"],
    'reuse' => ['UPDATE access.step_up_grants SET used_at = NULL WHERE staff_user_id = ?'],
    'delete' => ['DELETE FROM access.step_up_grants WHERE staff_user_id = ?'],
]);

it('records no grant without a signed-in staff member', function () {
    $denied = DB::transaction(function () {
        DB::statement('SET LOCAL ROLE gms_staff');

        try {
            return $this->isDenied(fn () => DB::scalar("SELECT access.record_step_up('export.bulk', NULL)"));
        } finally {
            DB::statement('RESET ROLE');
        }
    });

    expect($denied)->toBeTrue();
});
