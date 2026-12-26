<?php

use App\Actions\Directory\Geography;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The geography actions (D02; issue #291). Synthetic woredas and kebeles
| (A08); the Amharic name is a sample, not an approved translation.
*/

function geoStaff(string $name, string $role, string $scope = 'region', ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $scope, $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** What $callback throws, or null. */
function geoThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Geo');
    $this->approver = $this->staff('Approver Geo');
    $this->owner = geoStaff('Owner Geo', 'content_owner');
    $this->officer = geoStaff('Officer Geo', 'case_officer');
    $this->geo = new Geography;
});

it('adds woredas and kebeles, trimmed, with audit events, and lists them for any staff member', function () {
    $w = $this->geo->addWoreda($this->owner, ' W-01 ', ' Synthetic woreda ', 'urban');
    $k1 = $this->geo->addKebele($this->owner, $w, 'K-02', ' Kebele two ');
    $k2 = $this->geo->addKebele($this->owner, $w, 'K-01', 'Kebele one');
    $other = $this->geo->addWoreda($this->owner, 'W-02', 'Other woreda', 'rural');
    $this->geo->addKebele($this->owner, $other, 'K-03', 'Kebele three');
    $this->geo->changeKebele($this->owner, $k2, ['active' => false]);
    $none = ['har' => ['name' => false], 'om' => ['name' => false], 'am' => ['name' => false]];

    expect($this->geo->woredas($this->officer)[0])->toBe([
        'id' => $w, 'code' => 'W-01', 'name' => 'Synthetic woreda', 'kind' => 'urban', 'active' => true,
        'kebeles' => 2, 'active_kebeles' => 1, 'translated' => $none, 'names' => [],
    ])
        ->and($this->geo->kebeles($this->officer, $w))->toBe([
            ['id' => $k1, 'code' => 'K-02', 'name' => 'Kebele two', 'active' => true, 'translated' => $none, 'names' => []],
            ['id' => $k2, 'code' => 'K-01', 'name' => 'Kebele one', 'active' => false, 'translated' => $none, 'names' => []],
        ])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'directory.created' AND actor_ref = ? AND subject IN (?, ?, ?)", [
            $this->owner->id, 'directory.woredas:'.$w, 'directory.kebeles:'.$k1, 'directory.kebeles:'.$k2,
        ]))->toBe(3)
        ->and(array_column($this->geo->kebeles($this->officer, $other), 'code'))->toBe(['K-03']);
});

it('lists active woredas first, then by code', function () {
    $c = $this->geo->addWoreda($this->owner, 'W-C', 'Woreda C', 'rural');
    $a = $this->geo->addWoreda($this->owner, 'W-A', 'Woreda A', 'urban');
    $b = $this->geo->addWoreda($this->owner, 'W-B', 'Woreda B', 'urban');
    $this->geo->changeWoreda($this->owner, $a, ['active' => false]);

    expect(array_column($this->geo->woredas($this->officer), 'id'))->toBe([$b, $c, $a]);

    $this->geo->changeWoreda($this->owner, $a, ['active' => true]);
    expect(array_column($this->geo->woredas($this->officer), 'id'))->toBe([$a, $b, $c]);
});

it('shows a name translation only while it is approved and made from the current English', function () {
    $translator = geoStaff('Translator Geo', 'translator', 'locale', 'am');
    $reviewer = geoStaff('Reviewer Geo', 'language_reviewer', 'locale', 'am');
    $w = $this->geo->addWoreda($this->owner, 'W-T', 'Synthetic woreda', 'urban');
    $k = $this->geo->addKebele($this->owner, $w, 'K-T', 'Synthetic kebele');
    $m = app(ManageReferenceTranslations::class);
    $m->edit($translator, 'directory.kebeles', $k, 'name', 'am', 'ናሙና ቀበሌ', null);
    $m->approve($reviewer, 'directory.kebeles', $k, 'name', 'am', null);
    $m->edit($translator, 'directory.woredas', $w, 'name', 'am', 'ናሙና ወረዳ', null);

    $kebele = fn (): array => $this->geo->kebeles($this->officer, $w)[0]['translated'];
    expect($kebele())->toBe(['har' => ['name' => false], 'om' => ['name' => false], 'am' => ['name' => true]])
        ->and($this->geo->woredas($this->officer)[0]['translated']['am'])->toBe(['name' => false]);

    $this->geo->changeKebele($this->owner, $k, ['name' => 'Renamed kebele']);
    expect($kebele()['am'])->toBe(['name' => false]);
});

it('changes a woreda\'s name, kind and active state, and a kebele\'s name, never a code', function () {
    $w = $this->geo->addWoreda($this->owner, 'W-X', 'Woreda X', 'rural');
    $k = $this->geo->addKebele($this->owner, $w, 'K-X', 'Kebele X');
    $this->geo->changeWoreda($this->owner, $w, ['name' => ' Woreda Y ', 'kind' => 'urban', 'active' => false]);
    $this->geo->changeKebele($this->owner, $k, ['name' => 'Kebele Y']);

    $woreda = $this->geo->woredas($this->officer)[0];
    expect([$woreda['code'], $woreda['name'], $woreda['kind'], $woreda['active']])->toBe(['W-X', 'Woreda Y', 'urban', false])
        ->and($this->geo->kebeles($this->officer, $w)[0]['name'])->toBe('Kebele Y')
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'directory.updated' AND subject = ?", ['directory.woredas:'.$w]), true)['changes']['kind'])
        ->toBe(['rural', 'urban'])
        ->and(geoThrown(fn () => $this->geo->changeWoreda($this->owner, $w, ['code' => 'W-Z'])))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(geoThrown(fn () => $this->geo->changeKebele($this->owner, $k, ['kind' => 'urban'])))->toBeInstanceOf(InvalidArgumentException::class);
});

it('stops offering a retired woreda on the citizen site', function () {
    $w = $this->geo->addWoreda($this->owner, 'W-R', 'Woreda R', 'urban');
    $this->geo->changeWoreda($this->owner, $w, ['active' => false]);

    expect(test()->asRole('gms_citizen', null, fn () => DB::select('SELECT woreda_code FROM citizen.geography() WHERE woreda_code = ?', ['W-R'])))->toBe([]);
});

it('lets only a content owner add or change a place', function () {
    $w = $this->geo->addWoreda($this->owner, 'W-O', 'Woreda O', 'urban');
    $k = $this->geo->addKebele($this->owner, $w, 'K-O', 'Kebele O');
    $refusals = [
        geoThrown(fn () => $this->geo->addWoreda($this->officer, 'W-P', 'Woreda P', 'urban')),
        geoThrown(fn () => $this->geo->changeWoreda($this->officer, $w, ['name' => 'Renamed'])),
        geoThrown(fn () => $this->geo->addKebele($this->officer, $w, 'K-P', 'Kebele P')),
        geoThrown(fn () => $this->geo->changeKebele($this->officer, $k, ['active' => false])),
    ];

    expect(array_map(fn (?Throwable $e): ?string => $e === null ? null : $e::class, $refusals))->toBe(array_fill(0, 4, DirectoryChangeRefused::class))
        ->and($refusals[0]?->getMessage())->toBe('Only a content owner keeps the geography.')
        ->and(array_column($this->geo->woredas($this->officer), 'name'))->toBe(['Woreda O'])
        ->and(array_column($this->geo->kebeles($this->officer, $w), 'active'))->toBe([true]);
});

it('refuses what the geography cannot hold', function (Closure $call, string $class) {
    $w = $this->geo->addWoreda($this->owner, 'W-OK', 'Woreda OK', 'urban');
    $k = $this->geo->addKebele($this->owner, $w, 'K-OK', 'Kebele OK');

    expect(geoThrown(fn () => $call($this->geo, $this->owner, $w, $k)))->toBeInstanceOf($class);
})->with([
    'a woreda code taken' => [fn ($g, $o) => $g->addWoreda($o, 'W-OK', 'Another', 'rural'), DirectoryCodeTaken::class],
    'a kebele code taken in the woreda' => [fn ($g, $o, $w) => $g->addKebele($o, $w, 'K-OK', 'Another'), DirectoryCodeTaken::class],
    'a lowercase code' => [fn ($g, $o) => $g->addWoreda($o, 'w-low', 'Woreda', 'urban'), InvalidArgumentException::class],
    'an unknown kind' => [fn ($g, $o) => $g->addWoreda($o, 'W-K', 'Woreda K', 'town'), InvalidArgumentException::class],
    'a name of one letter' => [fn ($g, $o, $w) => $g->addKebele($o, $w, 'K-N', 'K'), InvalidArgumentException::class],
    'a kind changed to an unknown one' => [fn ($g, $o, $w) => $g->changeWoreda($o, $w, ['kind' => 'town']), InvalidArgumentException::class],
    'no name' => [fn ($g, $o, $w, $k) => $g->changeKebele($o, $k, ['name' => null]), InvalidArgumentException::class],
    'nothing to change' => [fn ($g, $o, $w) => $g->changeWoreda($o, $w, []), InvalidArgumentException::class],
    'a kebele in an unknown woreda' => [fn ($g, $o) => $g->addKebele($o, '00000000-0000-7000-8000-000000000000', 'K-U', 'Kebele U'), InvalidArgumentException::class],
    'a kebele in a woreda id that is not one' => [fn ($g, $o) => $g->addKebele($o, 'W-OK', 'K-U', 'Kebele U'), DirectoryEntryNotFound::class],
    'an unknown woreda' => [fn ($g, $o) => $g->changeWoreda($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'an unknown kebele' => [fn ($g, $o) => $g->changeKebele($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'a kebele id that is not one' => [fn ($g, $o) => $g->changeKebele($o, 'K-OK', ['active' => false]), DirectoryEntryNotFound::class],
    'the kebeles of an unknown woreda' => [fn ($g, $o) => $g->kebeles($o, '00000000-0000-7000-8000-000000000000'), DirectoryEntryNotFound::class],
    'the kebeles of a woreda id that is not one' => [fn ($g, $o) => $g->kebeles($o, 'W-OK'), DirectoryEntryNotFound::class],
]);
