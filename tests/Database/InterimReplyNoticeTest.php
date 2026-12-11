<?php

use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\OpenReceipt;
use App\Actions\Sla\ApproveExtension;
use App\Actions\Sla\SendInterimReply;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Domain\Sla\InterimReason;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The citizen hears of an interim reply (issue #162; sla-escalation.md
| §3.3): a content-free notice, and the reason and new date on the case
| page while the resolution clock runs. Synthetic cases and texts only.
*/

const IRN_TEXT = 'Synthetic: we are waiting for the land office to reply.';

function irnStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

function irnUtc(string $local): string
{
    return CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
}

/** A case registered at $local; registered on 2026-09-11, its resolution is due 2026-10-02. */
function irnCase(string $local = '2026-09-11 10:00'): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, created_at, state_changed_at) VALUES (?, ?, ?) RETURNING id',
        ['GMS-2019-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), irnUtc($local), irnUtc($local)],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** @param array<string, string|null> $columns */
function irnForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** A receipt holding the case, and a proof for it. */
function irnProof(string $caseId): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);

    return app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];
}

/** The citizen's view of the case, as gms_citizen. */
function irnView(string $caseId): object
{
    $proof = irnProof($caseId);

    return test()->asRole('gms_citizen', null, fn () => DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]));
}

function irnReply(string $caseId, string $date, InterimReason $reason = InterimReason::WaitingOtherOffice, string $text = IRN_TEXT): string
{
    return (new SendInterimReply)->handle(test()->officer, $caseId, $reason, $text, 'om', CarbonImmutable::parse($date));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Irn');
    $this->approver = $this->staff('Approver Irn');
    $this->officer = irnStaff('Officer Irn', 'case_officer');
    $this->supervisor = irnStaff('Supervisor Irn', 'supervisor');
    $this->case = irnCase();
});

describe('the notice', function () {
    it('queues a content-free notice on each channel the citizen chose', function () {
        DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push,email}')", [$this->case]);

        irnReply($this->case, '2026-10-12');

        expect(DB::select('SELECT channel, template_key, events FROM messaging.notification_outbox WHERE case_id = ? ORDER BY channel', [$this->case]))
            ->toEqual([
                (object) ['channel' => 'email', 'template_key' => 'citizen.notice.generic', 'events' => '{interim_reply}'],
                (object) ['channel' => 'push', 'template_key' => 'citizen.notice.generic', 'events' => '{interim_reply}'],
            ]);
    });

    it('queues nothing when the citizen chose no channel, and nothing more on approval', function () {
        $reply = irnReply($this->case, '2026-10-12');
        DB::insert("INSERT INTO messaging.notice_preferences (case_id, channels) VALUES (?, '{push}')", [$this->case]);
        (new ApproveExtension)->handle($this->supervisor, $reply);

        expect(DB::scalar('SELECT count(*) FROM messaging.notification_outbox WHERE case_id = ?', [$this->case]))->toBe(0);
    });
});

describe('the case page', function () {
    it('shows the reason and the new date, and moves the expected date only on approval', function () {
        expect(irnView($this->case))->interim_reason->toBeNull()->interim_new_date->toBeNull();

        $reply = irnReply($this->case, '2026-10-12', InterimReason::FieldVisitNeeded);
        $view = irnView($this->case);
        expect([$view->interim_reason, $view->interim_explanation, $view->interim_language, $view->interim_new_date, $view->expected_by])
            ->toBe(['field_visit_needed', IRN_TEXT, 'om', '2026-10-12', '2026-10-02']);

        (new ApproveExtension)->handle($this->supervisor, $reply);
        expect(irnView($this->case))->interim_new_date->toBe('2026-10-12')->expected_by->toBe('2026-10-12');
    });

    it('shows only the latest interim reply', function () {
        (new ApproveExtension)->handle($this->supervisor, irnReply($this->case, '2026-10-12'));
        irnReply($this->case, '2026-10-20', InterimReason::HighVolume, 'Synthetic: many cases reached the office this month.');

        expect(irnView($this->case))->interim_reason->toBe('high_volume')->interim_new_date->toBe('2026-10-20')
            ->interim_explanation->toBe('Synthetic: many cases reached the office this month.');
    });

    it('shows nothing once the resolution clock stops', function () {
        irnReply($this->case, '2026-10-12');
        irnForce($this->case, ['state' => 'resolved', 'state_changed_at' => irnUtc('2026-10-01 10:00')]);

        expect(irnView($this->case))->interim_reason->toBeNull()->interim_explanation->toBeNull()
            ->interim_language->toBeNull()->interim_new_date->toBeNull()->expected_by->toBeNull();
    });

    it('shows a merged case the interim reply of its primary case', function () {
        $primary = irnCase('2026-09-15 10:00');
        irnReply($primary, '2026-10-16');
        irnForce($this->case, [
            'state' => 'closed', 'state_changed_at' => irnUtc('2026-09-16 10:00'),
            'closure_reason' => 'merged', 'closed_at' => irnUtc('2026-09-16 10:00'), 'primary_case_id' => $primary,
        ]);

        expect(irnView($this->case))->interim_new_date->toBe('2026-10-16')->expected_by->toBe('2026-10-06');
    });

    it('gives the site the reply as one object, or null', function () {
        $proof = irnProof($this->case);
        expect((new ViewCase)->handle($this->case, $proof)['interim_reply'])->toBeNull();

        irnReply($this->case, '2026-10-12', InterimReason::LegalAdviceNeeded);
        expect((new ViewCase)->handle($this->case, $proof)['interim_reply'])
            ->toBe(['reason' => 'legal_advice_needed', 'explanation' => IRN_TEXT, 'language' => 'om', 'new_date' => '2026-10-12']);
    });
});
