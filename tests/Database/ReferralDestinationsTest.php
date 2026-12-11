<?php

use App\Actions\Directory\ReferralDestinations;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The referral directory actions (D09; issue #289). Synthetic destinations;
| the Amharic and Oromo names are samples, not approved translations.
*/

function rfdStaff(string $name, string $role, string $scope = 'region', ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $scope, $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** What $callback throws, or null. */
function rfdThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** Translate and approve a field, by two different people. */
function rfdApproved(string $id, string $field, string $locale, string $text): void
{
    $m = app(ManageReferenceTranslations::class);
    $m->edit(test()->translator[$locale], 'directory.referral_destinations', $id, $field, $locale, $text, null);
    $m->approve(test()->reviewer[$locale], 'directory.referral_destinations', $id, $field, $locale, null);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rfd');
    $this->approver = $this->staff('Approver Rfd');
    $this->owner = rfdStaff('Owner Rfd', 'content_owner');
    $this->officer = rfdStaff('Officer Rfd', 'case_officer');
    $this->translator = [];
    $this->reviewer = [];
    foreach (['om', 'am'] as $locale) {
        $this->translator[$locale] = rfdStaff("Translator {$locale} Rfd", 'translator', 'locale', $locale);
        $this->reviewer[$locale] = rfdStaff("Reviewer {$locale} Rfd", 'language_reviewer', 'locale', $locale);
    }
    $this->referrals = new ReferralDestinations;
});

it('adds a destination, trimmed, with an audit event, and lists it for any staff member', function () {
    $id = $this->referrals->add($this->owner, ' R-POL ', 'police', ' Synthetic police ', ' Call 991 ', ' Every day ');

    expect($this->referrals->list($this->officer))->toBe([[
        'id' => $id, 'code' => 'R-POL', 'kind' => 'police', 'name' => 'Synthetic police', 'contact' => 'Call 991', 'hours' => 'Every day', 'active' => true,
        'translated' => ['har' => ['name' => false, 'hours' => false], 'om' => ['name' => false, 'hours' => false], 'am' => ['name' => false, 'hours' => false]],
    ]])
        ->and(DB::scalar("SELECT actor_ref FROM audit.events WHERE action = 'directory.created' AND subject = ?", ['directory.referral_destinations:'.$id]))
        ->toBe($this->owner->id);
});

it('lists active destinations first, then by code, inactive ones included', function () {
    $c = $this->referrals->add($this->owner, 'R-C', 'court', 'Synthetic court', 'Desk 3');
    $b = $this->referrals->add($this->owner, 'R-B', 'ombudsman', 'Synthetic ombudsman', 'Desk 2');
    $a = $this->referrals->add($this->owner, 'R-A', 'other', 'Synthetic office', 'Desk 1');
    $this->referrals->change($this->owner, $a, ['active' => false]);

    expect(array_column($this->referrals->list($this->officer), 'active', 'code'))->toBe(['R-B' => true, 'R-C' => true, 'R-A' => false])
        ->and(array_column($this->referrals->list($this->officer), 'id'))->toBe([$b, $c, $a]);
});

it('shows a translation only while it is approved and made from the current English', function () {
    $id = $this->referrals->add($this->owner, 'R-HR', 'human_rights', 'Synthetic commission', 'Desk 4', 'Weekdays');
    rfdApproved($id, 'name', 'am', 'ናሙና ኮሚሽን');
    rfdApproved($id, 'hours', 'om', 'Guyyoota hojii');
    app(ManageReferenceTranslations::class)->edit($this->translator['om'], 'directory.referral_destinations', $id, 'name', 'om', 'Komishinii', null);

    $translated = fn (): array => $this->referrals->list($this->officer)[0]['translated'];
    expect($translated())->toBe([
        'har' => ['name' => false, 'hours' => false],
        'om' => ['name' => false, 'hours' => true],
        'am' => ['name' => true, 'hours' => false],
    ]);

    $this->referrals->change($this->owner, $id, ['name' => 'Synthetic rights commission']);
    expect($translated()['am'])->toBe(['name' => false, 'hours' => false])
        ->and($translated()['om'])->toBe(['name' => false, 'hours' => true]);

    $this->referrals->change($this->owner, $id, ['hours' => null]);
    expect($translated()['om'])->toBe(['name' => false, 'hours' => false]);
});

it('changes the kind, name, contact, hours and active state, never the code, with an audit event', function () {
    $id = $this->referrals->add($this->owner, 'R-X', 'other', 'Synthetic office', 'Desk 1', 'Mornings');
    $this->referrals->change($this->owner, $id, ['kind' => 'anti_corruption', 'name' => ' Synthetic commission ', 'contact' => 'Desk 9', 'hours' => null, 'active' => false]);

    $row = $this->referrals->list($this->officer)[0];
    expect([$row['code'], $row['kind'], $row['name'], $row['contact'], $row['hours'], $row['active']])
        ->toBe(['R-X', 'anti_corruption', 'Synthetic commission', 'Desk 9', null, false])
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'directory.updated' AND subject = ?", ['directory.referral_destinations:'.$id]), true)['changes']['name'])
        ->toBe(['Synthetic office', 'Synthetic commission'])
        ->and(rfdThrown(fn () => $this->referrals->change($this->owner, $id, ['code' => 'R-Y'])))->toBeInstanceOf(InvalidArgumentException::class);
});

it('says which field must be text or true or false', function () {
    $id = $this->referrals->add($this->owner, 'R-T', 'police', 'Synthetic police', 'Call 991');

    expect(rfdThrown(fn () => $this->referrals->change($this->owner, $id, ['name' => true]))?->getMessage())->toBe('The name is text.')
        ->and(rfdThrown(fn () => $this->referrals->change($this->owner, $id, ['active' => 'no']))?->getMessage())->toBe('Active is true or false.');
});

it('lets only a content owner add or change a destination', function () {
    $id = $this->referrals->add($this->owner, 'R-Z', 'police', 'Synthetic police', 'Call 991');

    $add = rfdThrown(fn () => $this->referrals->add($this->officer, 'R-W', 'police', 'Synthetic police', 'Call 991'));
    $change = rfdThrown(fn () => $this->referrals->change($this->officer, $id, ['name' => 'Renamed']));

    expect($add)->toBeInstanceOf(DirectoryChangeRefused::class)
        ->and($add?->getMessage())->toBe('Only a content owner keeps the referral directory.')
        ->and($change)->toBeInstanceOf(DirectoryChangeRefused::class)
        ->and($this->referrals->list($this->officer)[0]['name'])->toBe('Synthetic police')
        ->and(array_column($this->referrals->list($this->officer), 'code'))->toBe(['R-Z']);
});

it('refuses what the directory cannot hold', function (Closure $call, string $class) {
    $id = $this->referrals->add($this->owner, 'R-OK', 'police', 'Synthetic police', 'Call 991');

    expect(rfdThrown(fn () => $call($this->referrals, $this->owner, $id)))->toBeInstanceOf($class);
})->with([
    'a code taken' => [fn ($r, $o) => $r->add($o, 'R-OK', 'court', 'Synthetic court', 'Desk 1'), DirectoryCodeTaken::class],
    'a lowercase code' => [fn ($r, $o) => $r->add($o, 'r-low', 'court', 'Synthetic court', 'Desk 1'), InvalidArgumentException::class],
    'an unknown kind' => [fn ($r, $o) => $r->add($o, 'R-K', 'embassy', 'Synthetic embassy', 'Desk 1'), InvalidArgumentException::class],
    'a name of one letter' => [fn ($r, $o) => $r->add($o, 'R-N', 'court', 'C', 'Desk 1'), InvalidArgumentException::class],
    'empty hours' => [fn ($r, $o) => $r->add($o, 'R-H', 'court', 'Synthetic court', 'Desk 1', ' '), InvalidArgumentException::class],
    'no contact' => [fn ($r, $o, $id) => $r->change($o, $id, ['contact' => null]), InvalidArgumentException::class],
    'a kind changed to an unknown one' => [fn ($r, $o, $id) => $r->change($o, $id, ['kind' => 'embassy']), InvalidArgumentException::class],
    'active as text' => [fn ($r, $o, $id) => $r->change($o, $id, ['active' => 'no']), InvalidArgumentException::class],
    'a name as true' => [fn ($r, $o, $id) => $r->change($o, $id, ['name' => true]), InvalidArgumentException::class],
    'nothing to change' => [fn ($r, $o, $id) => $r->change($o, $id, []), InvalidArgumentException::class],
    'an unknown id' => [fn ($r, $o) => $r->change($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'an id that is not one' => [fn ($r, $o) => $r->change($o, 'R-OK', ['active' => false]), DirectoryEntryNotFound::class],
]);
