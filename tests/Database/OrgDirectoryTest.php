<?php

use App\Actions\Cases\AddReportedParty;
use App\Actions\Directory\OrgDirectory;
use App\Actions\Translation\ManageReferenceTranslations;
use App\Domain\Directory\DirectoryChangeRefused;
use App\Domain\Directory\DirectoryCodeTaken;
use App\Domain\Directory\DirectoryEntryNotFound;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The organisation directory actions (D01; issue #293). Synthetic offices,
| posts, officials and staff only; the Amharic title is a sample, not an
| approved translation.
*/

/** A member of staff with $role, scoped to the region or a locale, with a staff scope over the region. */
function orgStaff(string $name, ?string $role, string $scope = 'region', ?string $locale = null): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $role, $scope, $locale, test()->granter, test()->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);
    }

    return StaffUser::query()->findOrFail($id);
}

/** What $callback throws, or null. */
function orgThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The staff names a case excludes, as "name:source", sorted. */
function orgExcluded(string $case): array
{
    return array_map(fn (object $r): string => $r->name.':'.$r->source, DB::select(
        'SELECT s.name, e.source FROM cases.case_exclusions e JOIN access.staff_users s ON s.id = e.staff_id WHERE e.case_id = ? ORDER BY s.name, e.source',
        [$case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Org');
    $this->approver = $this->staff('Approver Org');
    $this->owner = orgStaff('Owner Org', 'content_owner');
    $this->admin = orgStaff('Admin Org', 'administrator');
    $this->officer = orgStaff('Officer Org', 'case_officer');
    $this->dir = new OrgDirectory;
    $this->woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-ORG', 'Synthetic woreda', 'urban') RETURNING id");
});

it('builds the tree from offices down to officials, trimmed, for any staff member', function () {
    $office = $this->dir->addOffice($this->owner, ' OFF-A ', ' Synthetic office ', $this->woreda);
    $regional = $this->dir->addOffice($this->owner, 'OFF-B', 'Regional office');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-1', ' Synthetic unit ');
    $head = $this->dir->addPosition($this->owner, $unit, 'P-HEAD', ' Head ', 10);
    $clerk = $this->dir->addPosition($this->owner, $unit, 'P-CLK', 'Clerk', 3, $head);
    $official = $this->dir->addOfficial($this->owner, $clerk, ' Synthetic Clerk ');
    $this->dir->linkOfficial($this->admin, $official, $this->officer->id);
    $none = ['har' => ['name' => false], 'om' => ['name' => false], 'am' => ['name' => false]];
    $noTitle = ['har' => ['title' => false], 'om' => ['title' => false], 'am' => ['title' => false]];

    expect($this->dir->tree($this->officer))->toBe([
        [
            'id' => $office, 'code' => 'OFF-A', 'name' => 'Synthetic office', 'woreda_id' => $this->woreda, 'woreda_name' => 'Synthetic woreda',
            'active' => true, 'translated' => $none, 'units' => [[
                'id' => $unit, 'code' => 'U-1', 'name' => 'Synthetic unit', 'active' => true, 'translated' => $none, 'positions' => [
                    ['id' => $clerk, 'code' => 'P-CLK', 'title' => 'Clerk', 'rank' => 3, 'parent_position_id' => $head, 'active' => true, 'translated' => $noTitle, 'officials' => [
                        ['id' => $official, 'display_name' => 'Synthetic Clerk', 'active' => true, 'shown_to_citizens' => false, 'staff_user_id' => $this->officer->id, 'staff_name' => 'Officer Org'],
                    ]],
                    ['id' => $head, 'code' => 'P-HEAD', 'title' => 'Head', 'rank' => 10, 'parent_position_id' => null, 'active' => true, 'translated' => $noTitle, 'officials' => []],
                ],
            ]],
        ],
        ['id' => $regional, 'code' => 'OFF-B', 'name' => 'Regional office', 'woreda_id' => null, 'woreda_name' => null, 'active' => true, 'translated' => $none, 'units' => []],
    ]);
});

it('puts active entries first at every level', function () {
    $a = $this->dir->addOffice($this->owner, 'OFF-A', 'Office A');
    $b = $this->dir->addOffice($this->owner, 'OFF-B', 'Office B');
    $u1 = $this->dir->addUnit($this->owner, $b, 'U-1', 'Unit one');
    $u2 = $this->dir->addUnit($this->owner, $b, 'U-2', 'Unit two');
    $p1 = $this->dir->addPosition($this->owner, $u2, 'P-1', 'Post one', 2);
    $p2 = $this->dir->addPosition($this->owner, $u2, 'P-2', 'Post two', 2);
    $f1 = $this->dir->addOfficial($this->owner, $p2, 'Official A');
    $f2 = $this->dir->addOfficial($this->owner, $p2, 'Official B');
    $this->dir->changeOffice($this->owner, $a, ['active' => false]);
    $this->dir->changeUnit($this->owner, $u1, ['active' => false]);
    $this->dir->changePosition($this->owner, $p1, ['active' => false]);
    $this->dir->changeOfficial($this->owner, $f1, ['active' => false]);

    $tree = $this->dir->tree($this->officer);
    expect(array_column($tree, 'id'))->toBe([$b, $a])
        ->and(array_column($tree[0]['units'], 'id'))->toBe([$u2, $u1])
        ->and(array_column($tree[0]['units'][0]['positions'], 'id'))->toBe([$p2, $p1])
        ->and(array_column($tree[0]['units'][0]['positions'][0]['officials'], 'id'))->toBe([$f2, $f1]);

    $this->dir->changeOffice($this->owner, $a, ['active' => true]);
    expect(array_column($this->dir->tree($this->officer), 'id'))->toBe([$a, $b]);
});

it('changes names, titles, ranks, line managers and posts, never a code, with audit events', function () {
    $office = $this->dir->addOffice($this->owner, 'OFF-C', 'Office C');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-C', 'Unit C');
    $head = $this->dir->addPosition($this->owner, $unit, 'P-H', 'Head', 9);
    $post = $this->dir->addPosition($this->owner, $unit, 'P-X', 'Post', 4);
    $official = $this->dir->addOfficial($this->owner, $post, 'Official X');

    $this->dir->changeOffice($this->owner, $office, ['name' => ' Office D ']);
    $this->dir->changeUnit($this->owner, $unit, ['name' => 'Unit D']);
    $this->dir->changePosition($this->owner, $post, ['title' => 'Senior post', 'rank' => 6, 'parent_position_id' => $head]);
    $this->dir->changeOfficial($this->owner, $official, ['display_name' => 'Official Y', 'position_id' => $head]);

    $o = $this->dir->tree($this->officer)[0];
    $positions = array_column($o['units'][0]['positions'], null, 'code');
    expect([$o['code'], $o['name'], $o['units'][0]['name']])->toBe(['OFF-C', 'Office D', 'Unit D'])
        ->and([$positions['P-X']['title'], $positions['P-X']['rank'], $positions['P-X']['parent_position_id'], $positions['P-X']['officials']])->toBe(['Senior post', 6, $head, []])
        ->and(array_column($positions['P-H']['officials'], 'display_name'))->toBe(['Official Y'])
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'directory.updated' AND subject = ?", ['directory.positions:'.$post]), true)['changes']['rank'])
        ->toBe([4, 6])
        ->and(orgThrown(fn () => $this->dir->changeOffice($this->owner, $office, ['code' => 'OFF-Z'])))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(orgThrown(fn () => $this->dir->changeUnit($this->owner, $unit, ['office_id' => $office])))->toBeInstanceOf(InvalidArgumentException::class)
        ->and(orgThrown(fn () => $this->dir->changePosition($this->owner, $post, ['unit_id' => $unit])))->toBeInstanceOf(InvalidArgumentException::class);
});

it('shows a title translation only while it is approved and made from the current English', function () {
    $translator = orgStaff('Translator Org', 'translator', 'locale', 'am');
    $reviewer = orgStaff('Reviewer Org', 'language_reviewer', 'locale', 'am');
    $office = $this->dir->addOffice($this->owner, 'OFF-T', 'Office T');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-T', 'Unit T');
    $post = $this->dir->addPosition($this->owner, $unit, 'P-T', 'Clerk', 3);
    $m = app(ManageReferenceTranslations::class);
    $m->edit($translator, 'directory.positions', $post, 'title', 'am', 'ናሙና', null);
    $m->approve($reviewer, 'directory.positions', $post, 'title', 'am', null);

    $title = fn (): array => $this->dir->tree($this->officer)[0]['units'][0]['positions'][0]['translated']['am'];
    expect($title())->toBe(['title' => true]);

    $this->dir->changePosition($this->owner, $post, ['title' => 'Senior clerk']);
    expect($title())->toBe(['title' => false]);
});

it('recomputes exclusions when an official moves or a line manager changes', function () {
    $office = $this->dir->addOffice($this->owner, 'OFF-E', 'Office E');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-E', 'Unit E');
    $boss = $this->dir->addPosition($this->owner, $unit, 'P-B', 'Boss', 9);
    $other = $this->dir->addPosition($this->owner, $unit, 'P-O', 'Other boss', 9);
    $clerk = $this->dir->addPosition($this->owner, $unit, 'P-C', 'Clerk', 3, $boss);
    $bossStaff = orgStaff('Boss Org', null);
    $otherStaff = orgStaff('Other Org', null);
    $clerkStaff = orgStaff('Clerk Org', null);
    $this->dir->linkOfficial($this->admin, $this->dir->addOfficial($this->owner, $boss, 'Synthetic Boss'), $bossStaff->id);
    $this->dir->linkOfficial($this->admin, $this->dir->addOfficial($this->owner, $other, 'Synthetic Other'), $otherStaff->id);
    $clerkOfficial = $this->dir->addOfficial($this->owner, $clerk, 'Synthetic Clerk');
    $this->dir->linkOfficial($this->admin, $clerkOfficial, $clerkStaff->id);
    $case = $this->case('HR-2026-ORG01', $office);
    app(AddReportedParty::class)->handle(orgStaff('Triage Org', 'triage_officer'), $case, $office, $clerkOfficial, null);

    expect(orgExcluded($case))->toBe(['Boss Org:line_manager', 'Clerk Org:reported_official']);

    $this->dir->changePosition($this->owner, $clerk, ['parent_position_id' => $other]);
    expect(orgExcluded($case))->toBe(['Clerk Org:reported_official', 'Other Org:line_manager']);

    $this->dir->changeOfficial($this->owner, $clerkOfficial, ['position_id' => $boss]);
    expect(orgExcluded($case))->toBe(['Clerk Org:reported_official']);
});

it('lets only an administrator link an official, never to their own account, and unlinks', function () {
    $office = $this->dir->addOffice($this->owner, 'OFF-L', 'Office L');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-L', 'Unit L');
    $official = $this->dir->addOfficial($this->owner, $this->dir->addPosition($this->owner, $unit, 'P-L', 'Post', 3), 'Official L');
    $linked = fn (): ?string => $this->dir->tree($this->officer)[0]['units'][0]['positions'][0]['officials'][0]['staff_user_id'];

    $owner = orgThrown(fn () => $this->dir->linkOfficial($this->owner, $official, $this->officer->id));
    $self = orgThrown(fn () => $this->dir->linkOfficial($this->admin, $official, $this->admin->id));
    expect($owner)->toBeInstanceOf(DirectoryChangeRefused::class)
        ->and($owner?->getMessage())->toBe('Only an administrator links an official to a staff account.')
        ->and($self?->getMessage())->toBe('An administrator cannot change a link that involves their own account.')
        ->and($linked())->toBeNull();

    $this->dir->linkOfficial($this->admin, $official, $this->officer->id, '192.0.2.40');
    expect($linked())->toBe($this->officer->id)
        ->and(DB::scalar("SELECT host(source_ip) FROM audit.events WHERE action = 'directory.official_linked'"))->toBe('192.0.2.40');

    $second = $this->dir->addOfficial($this->owner, $this->dir->tree($this->officer)[0]['units'][0]['positions'][0]['id'], 'Official M');
    expect(orgThrown(fn () => $this->dir->linkOfficial($this->admin, $second, $this->officer->id)))->toBeInstanceOf(InvalidArgumentException::class);

    $this->dir->linkOfficial($this->admin, $official, null);
    expect($linked())->toBeNull();
});

it('lets only a content owner add or change the tree', function () {
    $office = $this->dir->addOffice($this->owner, 'OFF-R', 'Office R');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-R', 'Unit R');
    $post = $this->dir->addPosition($this->owner, $unit, 'P-R', 'Post', 3);
    $official = $this->dir->addOfficial($this->owner, $post, 'Official R');
    $calls = [
        fn () => $this->dir->addOffice($this->admin, 'OFF-S', 'Office S'),
        fn () => $this->dir->changeOffice($this->officer, $office, ['name' => 'Renamed']),
        fn () => $this->dir->addUnit($this->officer, $office, 'U-S', 'Unit S'),
        fn () => $this->dir->changeUnit($this->officer, $unit, ['active' => false]),
        fn () => $this->dir->addPosition($this->officer, $unit, 'P-S', 'Post', 3),
        fn () => $this->dir->changePosition($this->officer, $post, ['rank' => 20]),
        fn () => $this->dir->addOfficial($this->officer, $post, 'Official S'),
        fn () => $this->dir->changeOfficial($this->officer, $official, ['active' => false]),
    ];

    $refusals = array_map(fn (Closure $c): ?string => ($e = orgThrown($c)) === null ? null : $e::class.': '.$e->getMessage(), $calls);
    expect($refusals)->toBe(array_fill(0, 8, DirectoryChangeRefused::class.': Only a content owner keeps the organisation directory.'));
});

it('refuses what the directory cannot hold', function (Closure $call, string $class) {
    $office = $this->dir->addOffice($this->owner, 'OFF-OK', 'Office OK');
    $unit = $this->dir->addUnit($this->owner, $office, 'U-OK', 'Unit OK');
    $head = $this->dir->addPosition($this->owner, $unit, 'P-HD', 'Head', 9);
    $post = $this->dir->addPosition($this->owner, $unit, 'P-OK', 'Post', 3, $head);
    $official = $this->dir->addOfficial($this->owner, $post, 'Official OK');

    $x = (object) ['office' => $office, 'unit' => $unit, 'head' => $head, 'post' => $post, 'official' => $official];

    expect(orgThrown(fn () => $call($this->dir, $this->owner, $x, $this->admin)))->toBeInstanceOf($class);
})->with([
    'an office code taken' => [fn ($d, $o) => $d->addOffice($o, 'OFF-OK', 'Another'), DirectoryCodeTaken::class],
    'a unit code taken in the office' => [fn ($d, $o, $x) => $d->addUnit($o, $x->office, 'U-OK', 'Another'), DirectoryCodeTaken::class],
    'a position code taken in the unit' => [fn ($d, $o, $x) => $d->addPosition($o, $x->unit, 'P-OK', 'Another', 2), DirectoryCodeTaken::class],
    'a lowercase code' => [fn ($d, $o) => $d->addOffice($o, 'off-low', 'Office'), InvalidArgumentException::class],
    'an unknown woreda' => [fn ($d, $o) => $d->addOffice($o, 'OFF-W', 'Office W', '00000000-0000-7000-8000-000000000000'), InvalidArgumentException::class],
    'a woreda id that is not one' => [fn ($d, $o) => $d->addOffice($o, 'OFF-W', 'Office W', 'W-ORG'), DirectoryEntryNotFound::class],
    'a unit of an unknown office' => [fn ($d, $o) => $d->addUnit($o, '00000000-0000-7000-8000-000000000000', 'U-X', 'Unit X'), InvalidArgumentException::class],
    'a unit of an office id that is not one' => [fn ($d, $o) => $d->addUnit($o, 'OFF-OK', 'U-X', 'Unit X'), DirectoryEntryNotFound::class],
    'a rank of 21' => [fn ($d, $o, $x) => $d->addPosition($o, $x->unit, 'P-21', 'Post', 21), InvalidArgumentException::class],
    'a rank changed to 0' => [fn ($d, $o, $x) => $d->changePosition($o, $x->post, ['rank' => 0]), InvalidArgumentException::class],
    'a position of a unit id that is not one' => [fn ($d, $o) => $d->addPosition($o, 'U-OK', 'P-X', 'Post', 2), DirectoryEntryNotFound::class],
    'a line manager id that is not one' => [fn ($d, $o, $x) => $d->addPosition($o, $x->unit, 'P-X', 'Post', 2, 'P-HD'), DirectoryEntryNotFound::class],
    'a cycle of line managers' => [fn ($d, $o, $x) => $d->changePosition($o, $x->head, ['parent_position_id' => $x->post]), InvalidArgumentException::class],
    'its own line manager' => [fn ($d, $o, $x) => $d->changePosition($o, $x->post, ['parent_position_id' => $x->post]), InvalidArgumentException::class],
    'an official of an unknown position' => [fn ($d, $o) => $d->addOfficial($o, '00000000-0000-7000-8000-000000000000', 'Official X'), InvalidArgumentException::class],
    'an official of a position id that is not one' => [fn ($d, $o) => $d->addOfficial($o, 'P-OK', 'Official X'), DirectoryEntryNotFound::class],
    'a name of one letter' => [fn ($d, $o, $x) => $d->changeOfficial($o, $x->official, ['display_name' => 'X']), InvalidArgumentException::class],
    'a rank as true' => [fn ($d, $o, $x) => $d->changePosition($o, $x->post, ['rank' => true]), InvalidArgumentException::class],
    'an unknown office' => [fn ($d, $o) => $d->changeOffice($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'an unknown unit' => [fn ($d, $o) => $d->changeUnit($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'an unknown position' => [fn ($d, $o) => $d->changePosition($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'an unknown official' => [fn ($d, $o) => $d->changeOfficial($o, '00000000-0000-7000-8000-000000000000', ['active' => false]), DirectoryEntryNotFound::class],
    'linking an unknown official' => [fn ($d, $o, $x, $a) => $d->linkOfficial($a, '00000000-0000-7000-8000-000000000000', null), DirectoryEntryNotFound::class],
    'linking an official id that is not one' => [fn ($d, $o, $x, $a) => $d->linkOfficial($a, 'Official OK', null), DirectoryEntryNotFound::class],
    'linking an unknown staff account' => [fn ($d, $o, $x, $a) => $d->linkOfficial($a, $x->official, '00000000-0000-7000-8000-000000000000'), InvalidArgumentException::class],
    'linking a staff id that is not one' => [fn ($d, $o, $x, $a) => $d->linkOfficial($a, $x->official, 'me'), InvalidArgumentException::class],
]);
