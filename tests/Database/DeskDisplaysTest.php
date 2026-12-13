<?php

use App\Actions\Intake\DeskDisplays;
use App\Actions\Intake\RegisterAssistedCase;
use App\Domain\Intake\AssistedRegistration;
use App\Domain\Intake\Submission;
use App\Models\StaffUser;
use App\Support\Crypto\DisplaySeal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The citizen display paired with a desk, part a (screen C14; ADR-0030,
| proposed; issue #623; Q174; Q184). The display's key pair is made here
| with OpenSSL, as its browser would make it; the receipt is opened here
| with that private key, as the display would open it. Synthetic offices,
| staff, displays and complaints only.
*/

function ddpStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function ddpPoint(string $office): string
{
    return (string) DB::scalar("INSERT INTO directory.walk_in_points (office_id, days, opens, closes) VALUES (?, '{1,2,3,4,5}', '08:30', '17:00') RETURNING id", [$office]);
}

function ddpFile(?StaffUser $clerk = null): AssistedRegistration
{
    return app(RegisterAssistedCase::class)->handle(
        $clerk ?? test()->clerk,
        new Submission(channel: 'assisted', locale: 'am', description: 'Synthetic complaint taken at the desk: the display shows the receipt.',
            descriptionLanguage: 'am', atDesk: true),
        '492107', test()->office, true, null, '192.0.2.121', null,
    );
}

/** Runs $sql as $role (gms_staff for $user); the SQLSTATE, or '' when it passes. */
function ddpState(string $role, ?StaffUser $user, string $sql, array $bindings = []): string
{
    try {
        test()->asRole($role, $user?->id, fn () => DB::select($sql, $bindings));

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

/**
 * Runs $callback as $role (with app.staff_id $staffId) in a savepoint that is kept, so what it records stays.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function ddpKeep(string $role, ?string $staffId, Closure $callback): mixed
{
    return DB::transaction(function () use ($role, $staffId, $callback): mixed {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");

        return $result;
    });
}

/** Registers a display as the administrator, with a fresh step-up. Returns [id, code]. */
function ddpRegister(string $point, string $name = 'Desk 1 display'): array
{
    test()->stepUp(test()->admin->id, 'intake.display_register', null);
    $code = 'CODE-'.bin2hex(random_bytes(6));
    $id = ddpKeep('gms_staff', test()->admin->id, fn () => DB::scalar(
        "SELECT intake.register_desk_display(?::uuid, ?, decode(?, 'hex'), '192.0.2.10')", [$point, $name, hash('sha256', $code)],
    ));

    return [(string) $id, $code];
}

/**
 * Enrols a display as its browser would: a fresh P-256 key pair and token.
 *
 * @return array{id: string, key: OpenSSLAsymmetricKey, token: string}
 */
function ddpEnrol(string $code): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) {
        throw new RuntimeException('No key pair.');
    }
    $token = bin2hex(random_bytes(32));
    $id = ddpKeep('gms_citizen', null, fn () => DB::scalar(
        "SELECT citizen.enrol_desk_display(decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'))",
        [hash('sha256', $code), bin2hex(DisplaySeal::point($key)), hash('sha256', $token)],
    ));

    return ['id' => (string) $id, 'key' => $key, 'token' => $token];
}

/** @return list<object> the display's waiting receipt, taken once, as hex */
function ddpTake(string $token): array
{
    return ddpKeep('gms_citizen', null, fn () => DB::select(
        "SELECT id, display_id, encode(ephemeral_key, 'hex') AS ephemeral_key, encode(nonce, 'hex') AS nonce, encode(ciphertext, 'hex') AS ciphertext, locale
         FROM citizen.take_display_receipt(decode(?, 'hex'))",
        [hash('sha256', $token)],
    ));
}

/** Opens a taken receipt with the display's private key, as the display's browser does. */
function ddpOpen(object $taken, OpenSSLAsymmetricKey $key): string|false
{
    $ephemeral = (string) hex2bin($taken->ephemeral_key);
    $peer = openssl_pkey_get_public(DisplaySeal::pem($ephemeral));
    $secret = openssl_pkey_derive($peer, $key, 32);
    $aes = hash_hkdf('sha256', (string) $secret, 32, DisplaySeal::info($taken->display_id, $taken->id), $ephemeral);
    $sealed = (string) hex2bin($taken->ciphertext);

    return openssl_decrypt(substr($sealed, 0, -16), 'aes-256-gcm', $aes, OPENSSL_RAW_DATA, (string) hex2bin($taken->nonce), substr($sealed, -16), $taken->id);
}

/** Moves the sealed receipt of $case back by $interval, past its guard. */
function ddpBackdate(string $table, string $column, string $where, array $bindings, string $interval): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE {$table} SET {$column} = {$column} - ?::interval".($table === 'intake.display_receipts' ? ', expires_at = expires_at - ?::interval' : '')." WHERE {$where}",
        $table === 'intake.display_receipts' ? [$interval, $interval, ...$bindings] : [$interval, ...$bindings]);
    DB::statement('SET LOCAL session_replication_role = origin');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ddp');
    $this->approver = $this->staff('Approver Ddp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DDP-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DDP-B', 'Synthetic office B') RETURNING id");
    $this->point = ddpPoint($this->office);
    $this->otherPoint = ddpPoint($this->otherOffice);
    $this->admin = ddpStaff('Admin Ddp', 'administrator', null);
    $this->clerk = ddpStaff('Clerk Ddp', 'intake_clerk', $this->office);
    $this->otherClerk = ddpStaff('Other Clerk Ddp', 'intake_clerk', $this->office);
});

it('lets only an administrator, with step-up, register a display, and audits it', function () {
    $register = "SELECT intake.register_desk_display(?::uuid, 'Desk 1 display', decode(repeat('ab', 32), 'hex'), NULL)";

    $this->stepUp($this->clerk->id, 'intake.display_register', null);

    expect(ddpState('gms_staff', $this->clerk, $register, [$this->point]))->toBe('42501')
        ->and(ddpState('gms_staff', $this->admin, $register, [$this->point]))->not->toBe('');

    [$id] = ddpRegister($this->point);
    $listed = $this->asRole('gms_staff', $this->admin->id, fn () => DB::select('SELECT id, name, state FROM intake.list_desk_displays()'));

    expect($listed)->toEqual([(object) ['id' => $id, 'name' => 'Desk 1 display', 'state' => 'waiting_for_enrolment']])
        ->and(ddpState('gms_staff', $this->clerk, 'SELECT * FROM intake.list_desk_displays()'))->toBe('42501')
        ->and(ddpState('gms_staff', $this->admin, 'SELECT * FROM intake.desk_displays'))->toBe('42501')
        ->and(DB::selectOne("SELECT actor_ref, actor_role, subject, data->>'walk_in_point_id' AS point FROM audit.events WHERE action = 'desk_display.registered'"))
        ->toEqual((object) ['actor_ref' => $this->admin->id, 'actor_role' => 'administrator', 'subject' => 'intake.desk_displays:'.$id, 'point' => $this->point]);
});

it('enrols a display once with its code, within 10 minutes, and keeps only its public key and token hash', function () {
    [$id, $code] = ddpRegister($this->point);
    $enrol = "SELECT citizen.enrol_desk_display(decode(?, 'hex'), decode('04' || repeat('11', 64), 'hex'), decode(repeat('22', 32), 'hex'))";

    expect(ddpState('gms_citizen', null, $enrol, [hash('sha256', 'not-the-code')]))->toBe('P0002');

    $display = ddpEnrol($code);
    $row = DB::selectOne("SELECT code_sha256, encode(public_key, 'hex') AS public_key, encode(token_sha256, 'hex') AS token, enrolled_at IS NOT NULL AS enrolled FROM intake.desk_displays WHERE id = ?", [$id]);

    expect($display['id'])->toBe($id)
        ->and($row)->toEqual((object) ['code_sha256' => null, 'public_key' => bin2hex(DisplaySeal::point($display['key'])),
            'token' => hash('sha256', $display['token']), 'enrolled' => true])
        ->and(ddpState('gms_citizen', null, $enrol, [hash('sha256', $code)]))->toBe('P0002')
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'desk_display.enrolled' AND actor_kind = 'system' AND source_ip IS NULL"))->toBe(1)
        ->and($this->asRole('gms_citizen', null, fn () => DB::select("SELECT id, name FROM citizen.desk_display(decode(?, 'hex'))", [hash('sha256', $display['token'])])))
        ->toEqual([(object) ['id' => $id, 'name' => 'Desk 1 display']]);

    [$late, $lateCode] = ddpRegister($this->point, 'Desk 2 display');
    ddpBackdate('intake.desk_displays', 'code_expires_at', 'id = ?', [$late], '11 minutes');
    expect(ddpState('gms_citizen', null, $enrol, [hash('sha256', $lateCode)]))->toBe('P0002');
});

it('seals the receipt to the display the clerk picks, hands it to that display once, and it opens there', function () {
    [, $code] = ddpRegister($this->point);
    $display = ddpEnrol($code);
    [, $otherCode] = ddpRegister($this->otherPoint, 'Other office display');
    $other = ddpEnrol($otherCode);
    $filed = ddpFile();
    $receipt = $filed->receipt->normalised();
    $desk = app(DeskDisplays::class);

    expect($desk->forCase($this->clerk, $filed->caseId))->toBe([$display['id'] => 'Desk 1 display'])
        ->and($desk->forCase($this->otherClerk, $filed->caseId))->toBe([])
        ->and($desk->state($this->clerk, $filed->caseId))->toBeNull()
        ->and(fn () => $desk->seal($this->clerk, $filed->caseId, $other['id'], $receipt, null))->toThrow(RuntimeException::class)
        ->and(fn () => $desk->seal($this->otherClerk, $filed->caseId, $display['id'], $receipt, null))->toThrow(RuntimeException::class);

    $id = $desk->seal($this->clerk, $filed->caseId, $display['id'], $receipt, '192.0.2.121');
    $stored = DB::selectOne("SELECT encode(ciphertext, 'hex') AS c FROM intake.display_receipts WHERE id = ?", [$id]);

    expect($desk->state($this->clerk, $filed->caseId))->toBe('waiting')
        ->and($desk->state($this->otherClerk, $filed->caseId))->toBeNull()
        ->and($stored->c)->not->toContain(bin2hex($receipt))
        ->and(ddpTake($other['token']))->toBe([])
        ->and(fn () => $desk->seal($this->clerk, $filed->caseId, $display['id'], $receipt, null))->toThrow(QueryException::class);

    $taken = ddpTake($display['token']);

    expect($taken)->toHaveCount(1)
        ->and($taken[0]->id)->toBe($id)
        ->and($taken[0]->locale)->toBe('am')
        ->and(ddpOpen($taken[0], $display['key']))->toBe($receipt)
        ->and(ddpOpen($taken[0], $other['key']))->toBeFalse()
        ->and(ddpTake($display['token']))->toBe([])
        ->and($desk->state($this->clerk, $filed->caseId))->toBe('shown')
        ->and(DB::selectOne('SELECT ciphertext, ephemeral_key, nonce, taken_at = wiped_at AS once FROM intake.display_receipts WHERE id = ?', [$id]))
        ->toEqual((object) ['ciphertext' => null, 'ephemeral_key' => null, 'nonce' => null, 'once' => true])
        ->and(DB::selectOne("SELECT actor_ref, actor_role, case_id, subject, data FROM audit.events WHERE action = 'receipt_display.sealed'"))
        ->toEqual((object) ['actor_ref' => $this->clerk->id, 'actor_role' => 'intake_clerk', 'case_id' => $filed->caseId,
            'subject' => 'intake.desk_displays:'.$display['id'], 'data' => '{"at": "desk"}'])
        ->and(DB::scalar('SELECT count(*) FROM audit.events WHERE data::text LIKE ? OR subject LIKE ?', ['%'.$receipt.'%', '%'.$receipt.'%']))->toBe(0);
});

it('lets only the filing clerk seal, within 10 minutes', function () {
    [, $code] = ddpRegister($this->point);
    $display = ddpEnrol($code);
    $filed = ddpFile();
    $seal = "SELECT intake.seal_display_receipt(gen_random_uuid(), ?::uuid, ?::uuid, decode('04' || repeat('11', 64), 'hex'), decode(repeat('00', 12), 'hex'), decode(repeat('aa', 32), 'hex'), NULL)";

    expect(ddpState('gms_staff', $this->otherClerk, $seal, [$filed->caseId, $display['id']]))->toBe('42501')
        ->and(ddpState('gms_staff', $this->admin, $seal, [$filed->caseId, $display['id']]))->toBe('42501')
        ->and(ddpState('gms_citizen', null, $seal, [$filed->caseId, $display['id']]))->toBe('42501');

    ddpBackdate('intake.assisted_intakes', 'recorded_at', 'case_id = ?', [$filed->caseId], '11 minutes');

    expect(ddpState('gms_staff', $this->clerk, $seal, [$filed->caseId, $display['id']]))->toBe('42501')
        ->and(app(DeskDisplays::class)->forCase($this->clerk, $filed->caseId))->toBe([]);
});

it('wipes a receipt not taken in 10 minutes, deletes it after a day, and retires displays unused', function () {
    [, $code] = ddpRegister($this->point);
    $display = ddpEnrol($code);
    [$never] = ddpRegister($this->point, 'Never enrolled');
    $filed = ddpFile();
    $desk = app(DeskDisplays::class);
    $id = $desk->seal($this->clerk, $filed->caseId, $display['id'], $filed->receipt->normalised(), null);
    ddpBackdate('intake.display_receipts', 'sealed_at', 'id = ?', [$id], '11 minutes');

    expect($desk->state($this->clerk, $filed->caseId))->toBe('expired')
        ->and(ddpTake($display['token']))->toBe([])
        ->and(ddpKeep('gms_worker', null, fn () => DB::scalar('SELECT intake.tidy_desk_displays()')))->toBe(1)
        ->and(DB::scalar('SELECT ciphertext IS NULL AND taken_at IS NULL FROM intake.display_receipts WHERE id = ?', [$id]))->toBeTrue()
        ->and($desk->state($this->clerk, $filed->caseId))->toBe('expired');

    ddpBackdate('intake.display_receipts', 'sealed_at', 'id = ?', [$id], '1 day');
    ddpBackdate('intake.desk_displays', 'code_expires_at', 'id = ?', [$never], '2 days');
    DB::update('UPDATE intake.desk_displays SET last_seen_on = last_seen_on - 31 WHERE id = ?', [$display['id']]);

    expect(ddpKeep('gms_worker', null, fn () => DB::scalar('SELECT intake.tidy_desk_displays()')))->toBe(3)
        ->and(DB::scalar('SELECT count(*) FROM intake.display_receipts'))->toBe(0)
        ->and(DB::select('SELECT id, token_sha256, retired_at IS NOT NULL AS retired FROM intake.desk_displays ORDER BY registered_at'))
        ->toEqual([(object) ['id' => $display['id'], 'token_sha256' => null, 'retired' => true], (object) ['id' => $never, 'token_sha256' => null, 'retired' => true]])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'desk_display.retired' AND actor_kind = 'system'"))->toBe(2);
});

it('lets an administrator retire a display, which wipes its waiting receipt and stops its token', function () {
    [, $code] = ddpRegister($this->point);
    $display = ddpEnrol($code);
    $filed = ddpFile();
    app(DeskDisplays::class)->seal($this->clerk, $filed->caseId, $display['id'], $filed->receipt->normalised(), null);
    $retire = "SELECT intake.retire_desk_display(?::uuid, '192.0.2.10')";

    expect(ddpState('gms_staff', $this->admin, $retire, [$display['id']]))->not->toBe('')
        ->and(ddpState('gms_staff', $this->clerk, $retire, [$display['id']]))->toBe('42501');

    $this->stepUp($this->admin->id, 'intake.display_retire', null);

    ddpKeep('gms_staff', $this->admin->id, fn () => DB::select($retire, [$display['id']]));

    expect(app(DeskDisplays::class)->state($this->clerk, $filed->caseId))->toBe('expired')
        ->and(fn () => ddpTake($display['token']))->toThrow(QueryException::class)
        ->and($this->asRole('gms_citizen', null, fn () => DB::select("SELECT * FROM citizen.desk_display(decode(?, 'hex'))", [hash('sha256', $display['token'])])))->toBe([])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'desk_display.retired' AND actor_role = 'administrator'"))->toBe(1)
        ->and(ddpState('gms_staff', $this->admin, $retire, [$display['id']]))->not->toBe('');
});

it('never deletes a display, and changes it only by enrolling, being seen or retiring', function () {
    [$id] = ddpRegister($this->point);

    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM intake.desk_displays WHERE id = ?', [$id])))->toThrow(QueryException::class, 'never deleted')
        ->and(fn () => DB::transaction(fn () => DB::update("UPDATE intake.desk_displays SET name = 'Renamed' WHERE id = ?", [$id])))->toThrow(QueryException::class, 'enrolled once');
});

it('runs the tidy from the scheduler as a command', function () {
    $this->artisan('gms:desk-displays-tidy')->expectsOutput('Tidied 0 desk receipt(s) and display(s).')->assertSuccessful();
});
