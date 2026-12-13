<?php

use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The staff search limit (Q204) that refuses a search leaves
| abuse.rate_limited in the audit chain, as the staff member's event with
| their IP (ASVS V16.3.3; Q233; issue #824): the first refusal of each
| person in a minute. Synthetic staff and office.
*/

/** A case officer of $office who can sign in. */
function sraOfficer(string $email, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-sra';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$user->id, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/**
 * The abuse.rate_limited events of $user, oldest first.
 *
 * @return list<array{data: array<string, mixed>, ip: ?string, kind: string}>
 */
function sraEvents(StaffUser $user): array
{
    DB::statement('RESET ROLE');
    $rows = DB::select(
        "SELECT actor_kind, host(source_ip) AS ip, data::text AS data FROM audit.events WHERE actor_ref = ? AND action = 'abuse.rate_limited' ORDER BY id",
        [$user->id],
    );
    DB::statement('SET ROLE gms_staff');

    return array_map(fn (object $row): array => [
        'data' => json_decode($row->data, true, flags: JSON_THROW_ON_ERROR),
        'ip' => $row->ip,
        'kind' => $row->actor_kind,
    ], $rows);
}

beforeEach(function () {
    Cache::flush();
    $this->granter = $this->staff('Granter Sra');
    $this->approver = $this->staff('Approver Sra');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SRA-A', 'Synthetic Office Sra') RETURNING id");
    $this->officer = sraOfficer('officer.sra@gms.invalid', $this->office);
    $this->other = sraOfficer('other.sra@gms.invalid', $this->office);
    config(['gms.rate_limits.staff_search_per_minute' => 1]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('writes the first refused search of a person in a minute, as theirs, with their IP', function () {
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->searchTable('pipes')
        ->assertSee('You have searched many times this minute. Wait a moment, then search again.')
        ->searchTable('power');

    $events = sraEvents($this->officer);
    expect($events)->toHaveCount(1)
        ->and($events[0]['kind'])->toBe('staff')
        ->and($events[0]['ip'])->toBe('127.0.0.1')
        ->and($events[0]['data'])->toEqual(['limiter' => 'staff-search', 'route' => null]);
});

it('counts each person on their own, and writes nothing for searches within the limit', function () {
    $this->actingAs($this->officer);
    Livewire::test(SearchPage::class)->searchTable('water')->searchTable('pipes');

    $this->actingAs($this->other);
    Livewire::test(SearchPage::class)->searchTable('water');
    expect(sraEvents($this->other))->toBe([]);

    Livewire::test(SearchPage::class)->searchTable('pipes');

    expect(sraEvents($this->officer))->toHaveCount(1)
        ->and(sraEvents($this->other))->toHaveCount(1)
        ->and(RateLimiter::attempts(SearchPage::rateKey($this->other)))->toBe(1);
});
