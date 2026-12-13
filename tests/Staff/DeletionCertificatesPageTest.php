<?php

use App\Actions\Audit\DeletionCertificates;
use App\Filament\Admin\Pages\DeletionCertificatesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C21 deletion certificates page (issue #564; issue #84;
| data-model.md §9; Q173), over DeletionCertificates. Synthetic staff and
| certificates; fixtures by the test superuser; the site as gms_staff.
*/

function dcpStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dcp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/**
 * A certificate as the retention run writes it, deleted $hoursAgo hours
 * ago; with a hash that does not match when $tampered.
 *
 * @param  array<string, int>  $items
 */
function dcpCertificate(string $reference, int $hoursAgo, array $items, bool $tampered = false): string
{
    $id = (string) DB::scalar('SELECT gen_random_uuid()');
    $items = json_encode($items, JSON_THROW_ON_ERROR);
    DB::insert(
        "INSERT INTO audit.deletion_certificates (id, case_reference, retention_class, closed_month, deleted_at, items, hash)
         VALUES (?::uuid, ?, 'standard', '2021-03-01', now() - make_interval(hours => ?), ?::jsonb,
                 CASE WHEN ? THEN sha256('tampered') ELSE sha256(convert_to(jsonb_build_object('id', ?::uuid, 'case_reference', ?::text,
                   'retention_class', 'standard', 'closed_month', '2021-03-01'::date, 'items', ?::jsonb)::text, 'UTF8')) END)",
        [$id, $reference, $hoursAgo, $items, $tampered, $id, $reference, $items],
    );

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dcp');
    $this->approver = $this->staff('Approver Dcp');
    $this->dpo = dcpStaff('dpo.dcp@gms.invalid', 'dpo');
    $this->auditor = dcpStaff('auditor.dcp@gms.invalid', 'auditor');
    $this->admin = dcpStaff('admin.dcp@gms.invalid', 'administrator');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the auditor and the DPO only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return DeletionCertificatesPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, true, false])
        ->and(DeletionCertificatesPage::getNavigationLabel())->toBe('Deletion certificates');

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/deletion-certificates')->assertOk()
        ->assertSee('Deletion certificates')->assertSee('the daily retention run deletes')->assertSee('No case has been deleted yet.');
});

it('refuses the page over HTTP to an administrator', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/deletion-certificates')->assertForbidden();
});

it('lists each certificate, newest first, with what was deleted and whether its hash still matches', function () {
    $older = dcpCertificate('GMS-2021-564001', 30, ['vault_entries' => 1, 'answers' => 2, 'receipts' => 1, 'evidence_shredded' => 3, 'vault_contacts' => 0]);
    $empty = dcpCertificate('GMS-2021-564002', 20, ['vault_entries' => 0, 'answers' => 0]);
    $changed = dcpCertificate('GMS-2021-564003', 10, ['rating_comments' => 1, 'appeal_texts' => 1, 'unseal_requests' => 2, 'vault_contacts' => 1]);
    $tampered = dcpCertificate('GMS-2021-564004', 15, ['answers' => 1], tampered: true);
    DB::statement('SET ROLE gms_staff');
    $deletedAt = fn (string $id): string => CarbonImmutable::parse(
        (string) collect(app(DeletionCertificates::class)->list($this->auditor))->firstWhere('id', $id)['deleted_at'],
    )->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');

    $this->actingAs($this->auditor);
    $page = Livewire::test(DeletionCertificatesPage::class);
    $rows = $page->instance()->rows();

    expect(array_keys($rows))->toBe([$changed, $tampered, $empty, $older])
        ->and($rows[$older])->toMatchArray([
            'case_reference' => 'GMS-2021-564001', 'retention_class' => 'standard', 'closed' => '2021-03', 'deleted' => $deletedAt($older),
            'what' => 'Identity vault entries: 1, Evidence files shredded: 3, Questionnaire answers: 2, Receipts: 1',
            'intact' => true, 'check' => 'Matches',
        ])
        ->and($rows[$empty]['what'])->toBe("Only the case's own details")
        ->and($rows[$changed]['what'])->toBe('Contact details: 1, Unseal requests: 2, Rating comments: 1, Appeal texts: 1')
        ->and($rows[$tampered])->toMatchArray(['intact' => false, 'check' => 'Does not match: the certificate was changed'])
        ->and($rows[$older]['hash'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($rows[$older]['hash'])->toBe(hash('sha256', $rows[$older]['canonical']));

    $table = $page->instance()->getTable();
    $columns = ['case_reference', 'retention_class', 'closed', 'deleted', 'what', 'hash', 'check'];
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), $columns))->toBe([
        'Case', 'Retention class', 'Closed in', 'Reduced to a tombstone', 'What was deleted', 'SHA-256', 'Hash check',
    ]);
    $color = fn (string $id): mixed => $table->getColumn('check')?->record($rows[$id])->getColor($rows[$id]['check']);
    expect([$color($older), $color($tampered)])->toBe(['success', 'danger']);

    $page->assertSee('GMS-2021-564001')->assertSee($rows[$older]['hash'])->assertSee('Does not match: the certificate was changed');

    // The DPO reads the same; an administrator none.
    expect(app(DeletionCertificates::class)->list($this->dpo))->toHaveCount(4)
        ->and(app(DeletionCertificates::class)->list($this->admin))->toBe([]);
});

it('downloads a certificate as the text that was hashed, then its hash', function () {
    $id = dcpCertificate('GMS-2021-564001', 5, ['answers' => 2, 'vault_entries' => 1]);
    DB::statement('SET ROLE gms_staff');
    $certificate = app(DeletionCertificates::class)->list($this->dpo)[0];

    $this->actingAs($this->dpo);
    Livewire::test(DeletionCertificatesPage::class)
        ->callTableAction('download', $id)
        ->assertFileDownloaded('deletion-certificate-GMS-2021-564001.txt', $certificate['canonical']."\nSHA-256: ".$certificate['hash']."\n", 'text/plain; charset=UTF-8');

    expect($certificate['canonical'])->toBe(
        '{"id": "'.$id.'", "items": {"answers": 2, "vault_entries": 1}, "closed_month": "2021-03-01", "case_reference": "GMS-2021-564001", "retention_class": "standard"}',
    )
        ->and(hash('sha256', $certificate['canonical']))->toBe($certificate['hash'])
        ->and(fn () => (fn (): mixed => $this->download('00000000-0000-4000-8000-000000000000'))->call(Livewire::test(DeletionCertificatesPage::class)->instance()))
        ->toThrow(LogicException::class, 'No such deletion certificate.');
});
