<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part p: the evidence on the case (issue #488; C05d),
| over ListCaseEvidence (#216). Fixtures by the test superuser, with
| synthetic rows and no stored files; the site itself as gms_staff, so RLS
| applies. Synthetic staff, offices, cases and file names only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cevStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cev';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/**
 * An evidence row on the case with its upload event, $minutes ago; no
 * file is stored. $staff null means the citizen added it.
 *
 * @param  array<string, mixed>  $columns
 */
function cevItem(string $kind, string $mime, int $size, string $content, ?StaffUser $staff, int $minutes, array $columns = []): string
{
    $at = now()->subMinutes($minutes);
    $id = (string) DB::scalar(
        "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek, created_at)
         VALUES (?, ?, ?, 'p2v1.synthetic-secret-filename', ?, ?, decode(?, 'hex'), 'evidence-kek', 'synthetic-wrapped-key', ?) RETURNING id",
        [test()->case, $kind, hash('sha256', 'key '.$content), $mime, $size, hash('sha256', $content), $at],
    );
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, occurred_at) VALUES (?, 'uploaded', ?, ?, ?)",
        [$id, $staff === null ? 'citizen' : 'staff', $staff?->id, $at],
    );
    if ($columns !== []) {
        DB::table('evidence.evidence_items')->where('id', $id)->update($columns);
    }

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cev');
    $this->approver = $this->staff('Approver Cev');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CEV-A', 'Synthetic Office Cev') RETURNING id");
    $this->officer = cevStaff('officer.cev@gms.invalid', 'case_officer', $this->office);
    $this->head = cevStaff('head.cev@gms.invalid', 'office_head', $this->office);
    $this->case = $this->case('GMS-2019-488001', $this->office);
    $this->other = $this->case('GMS-2019-488002', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the evidence in upload order, with who added it, and never a file name or key', function () {
    cevItem('paper_scan', 'application/pdf', 2_621_440, 'scan', $this->officer, 10);
    cevItem('file', 'image/png', 900, 'photo', null, 30, [
        'scan_status' => 'clean', 'safe_object_key' => hash('sha256', 'safe photo'), 'safe_mime_type' => 'image/png',
        'safe_size_bytes' => 800, 'safe_sha256' => DB::raw("decode('".hash('sha256', 'safe')."', 'hex')"), 'safe_wrapped_dek' => 'synthetic-wrapped-safe-key', 'metadata_stripped' => true,
    ]);
    cevItem('voice_note', 'audio/ogg', 15_360, 'voice', null, 20, ['scan_status' => 'clean']);
    cevItem('file', 'application/pdf', 1024, 'bad', null, 15, ['scan_status' => 'quarantined', 'scan_finding' => 'Synthetic.Test.Finding']);
    cevItem('file', 'image/jpeg', 2048, 'gone', null, 12, [
        'scan_status' => 'clean', 'shredded_at' => now(), 'wrapped_dek' => null, 'filename_enc' => null,
    ]);
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Public messages', 'Evidence',
            'File, image/png, 900 bytes', 'Clean, with a safe copy without metadata', 'Added by The citizen', 'SHA-256 '.hash('sha256', 'photo'),
            'Voice note, audio/ogg, 15.0 KB', 'Clean, original only', 'Added by The citizen',
            'File, application/pdf, 1.0 KB', 'Quarantined: it failed the scan',
            'File, image/jpeg, 2.0 KB', 'Shredded: the file is gone',
            'Scanned paper form, application/pdf, 2.5 MB', 'Waiting for the scan', 'Added by Staff officer.cev@gms.invalid', 'SHA-256 '.hash('sha256', 'scan'),
            'Internal notes',
        ])
        ->assertDontSee('No evidence yet.')
        ->assertDontSee('synthetic-secret-filename')
        ->assertDontSee(hash('sha256', 'key photo'))
        ->assertDontSee('Synthetic.Test.Finding');

    Livewire::test(CasePage::class, ['case' => $this->other])
        ->assertSeeInOrder(['Evidence', 'No evidence yet.', 'Internal notes']);
});

it('says how big a file is', function () {
    expect(CasePage::size(1))->toBe('1 byte')
        ->and(CasePage::size(2))->toBe('2 bytes')
        ->and(CasePage::size(1023))->toBe('1023 bytes')
        ->and(CasePage::size(1024))->toBe('1.0 KB')
        ->and(CasePage::size(1024 * 1024 - 1))->toBe('1,024.0 KB')
        ->and(CasePage::size(1024 * 1024))->toBe('1.0 MB')
        ->and(CasePage::size(104_857_600))->toBe('100.0 MB');
});
