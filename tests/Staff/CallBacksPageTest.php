<?php

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Intake\CallBacks;
use App\Actions\Sms\RequestCallBack;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Filament\Pages\CallBacksPage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The call-backs page (screen C14; ADR-0036 point 4; part c2; issue #1020;
| Q293). An intake clerk of a regional office reads the call-backs asked
| for by text, oldest first, never the number until they show it to call;
| each showing is audited, and closing wipes the number. A request not
| closed in 14 days is wiped. Fixtures by the test superuser; the site
| itself as gms_staff. Synthetic staff, offices and numbers only.
*/

/** A staff member who can sign in, with no role yet. */
function cbpStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cbp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** An intake clerk of $office. */
function cbpClerk(string $email, string $office): StaffUser
{
    $user = cbpStaff($email);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'intake_clerk', 'office', ?, ?, ?)",
        [$user->id, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function cbpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return array<string, mixed> the stored request */
function cbpRow(string $id): array
{
    return cbpOwner(fn (): array => (array) DB::selectOne(
        'SELECT number_enc, wrapped_dek, outcome, closed_by::text AS closed_by, shown_by::text AS shown_by FROM intake.call_backs WHERE id = ?', [$id],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cbp');
    $this->approver = $this->staff('Approver Cbp');
    $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-CBP1', 'Woreda cbp', 'urban') RETURNING id");
    $this->regional = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CBP-R', 'Synthetic Regional Office Cbp') RETURNING id");
    $this->local = (string) DB::scalar("INSERT INTO directory.offices (code, name, woreda_id) VALUES ('OFF-CBP-W', 'Synthetic Woreda Office Cbp', ?) RETURNING id", [$woreda]);
    $this->clerk = cbpClerk('clerk.cbp@gms.invalid', $this->regional);
    $this->clerk2 = cbpClerk('clerk2.cbp@gms.invalid', $this->regional);
    $this->woredaClerk = cbpClerk('woreda.cbp@gms.invalid', $this->local);
    $this->officer = cbpStaff('officer.cbp@gms.invalid');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$this->officer->id, $this->regional, $this->granter, $this->approver],
    );

    DB::update('UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = ?', [$this->granter, CitizenFlags::SMS_INBOUND]);
    $this->first = app(RequestCallBack::class)->handle('+251900000051', 'am');
    $this->second = app(RequestCallBack::class)->handle('+251900000052', 'om');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for intake clerks, and lists the requests only for a clerk of a regional office', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return CallBacksPage::canAccess();
    })->call($this);

    expect([$who($this->clerk), $who($this->woredaClerk), $who($this->officer)])->toBe([true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->clerk)->get('/call-backs')->assertOk()->assertSee('Call-backs')->assertSee('አማርኛ');

    $this->actingAs($this->woredaClerk);
    Livewire::test(CallBacksPage::class)
        ->assertSee(['Call-backs are taken by the intake clerks of a regional office.', 'No call-back waits'])
        ->assertDontSee('አማርኛ');
    expect(fn () => app(CallBacks::class)->show($this->woredaClerk, $this->first, null))->toThrow(TransitionRefused::class);
});

it('refuses the page over HTTP to a case officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/call-backs')->assertForbidden();
});

it('lists the open requests oldest first, with the language and never the number', function () {
    $asked = cbpOwner(fn (): string => MyWorkPage::time((string) DB::scalar('SELECT requested_at FROM intake.call_backs WHERE id = ?', [$this->first])));

    $this->actingAs($this->clerk);
    Livewire::test(CallBacksPage::class)
        ->assertSeeInOrder(['Citizens who sent CALL to the short code, oldest first.', 'አማርኛ', $asked, 'Not yet', 'Afaan Oromoo'])
        ->assertDontSee(['900000051', '900000052'])
        ->assertTableActionVisible('show', $this->first);
});

it('shows the number to call, and records each showing on the audit trail', function () {
    $this->actingAs($this->clerk);
    Livewire::test(CallBacksPage::class)
        ->callTableAction('show', $this->first)
        ->assertSee('+251900000051')
        ->assertDontSee('+251900000052');

    expect(cbpRow($this->first)['shown_by'])->toBe($this->clerk->id)
        ->and(cbpRow($this->first)['number_enc'])->toStartWith('v1.')
        ->and(cbpOwner(fn () => DB::scalar(
            "SELECT count(*) FROM audit.events WHERE action = 'call_back.number_shown' AND actor_ref = ? AND case_id IS NULL", [$this->clerk->id],
        )))->toBe(1);

    $this->actingAs($this->clerk2);
    Livewire::test(CallBacksPage::class)->assertDontSee('+251900000051');
});

it('closes a request as filed or not filed, wiping the number, once', function () {
    $this->actingAs($this->clerk);
    Livewire::test(CallBacksPage::class)
        ->callTableAction('filed', $this->first)
        ->assertNotified('Saved')
        ->assertDontSee('አማርኛ')
        ->callTableAction('not_filed', $this->second)
        ->assertSee('No call-back waits');

    expect(cbpRow($this->first))->toMatchArray(['number_enc' => null, 'wrapped_dek' => null, 'outcome' => 'filed', 'closed_by' => $this->clerk->id])
        ->and(cbpRow($this->second))->toMatchArray(['number_enc' => null, 'outcome' => 'not_filed'])
        ->and(cbpOwner(fn () => DB::select("SELECT data->>'outcome' AS outcome FROM audit.events WHERE action = 'call_back.closed' ORDER BY id")))
        ->toEqual([(object) ['outcome' => 'filed'], (object) ['outcome' => 'not_filed']]);

    expect(fn () => app(CallBacks::class)->close($this->clerk2, $this->first, CallBacks::NOT_FILED, null))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => app(CallBacks::class)->show($this->clerk2, $this->first, null))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => app(CallBacks::class)->close($this->clerk, $this->first, 'expired', null))->toThrow(InvalidArgumentException::class);
});

it('wipes a request not closed in 14 days', function () {
    cbpOwner(function () {
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::update("UPDATE intake.call_backs SET requested_at = clock_timestamp() - interval '14 days 1 minute' WHERE id = ?", [$this->first]);
        DB::statement('SET LOCAL session_replication_role = DEFAULT');
    });

    $this->actingAs($this->clerk);
    Livewire::test(CallBacksPage::class)->assertDontSee('አማርኛ')->assertSee('Afaan Oromoo');
    expect(fn () => app(CallBacks::class)->show($this->clerk, $this->first, null))->toThrow(TransitionNotAllowed::class);

    cbpOwner(function () {
        DB::statement('SET ROLE gms_worker');
        try {
            $this->artisan('gms:call-backs-expire')->expectsOutput('Expired 1 call-back(s).')->assertSuccessful();
        } finally {
            DB::statement('RESET ROLE');
        }
    });

    expect(cbpRow($this->first))->toMatchArray(['number_enc' => null, 'wrapped_dek' => null, 'outcome' => 'expired', 'closed_by' => null])
        ->and(cbpRow($this->second)['number_enc'])->toStartWith('v1.');
});
