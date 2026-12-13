<?php

namespace App\Actions\Identity;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The unseal requests on the cases the person sees, newest first (screen
 * C12; issue #544; domain-model.md §4.2), with each decision. It runs in
 * the staff RLS context, which decides what the person may read. It never
 * reads the vault: who filed stays sealed. With $caseId, only that
 * case's requests (#546).
 */
final class ListUnsealRequests
{
    /**
     * @return list<array{id: string, case_id: string, reference: string, requested_by: string, requester_name: string, reason_code: string, reason: string, legal_basis: string, status: string, created_at: string, approved_at: ?string, open_until: ?string, open: bool, used_at: ?string, decisions: list<array{role: string, approver_id: string, approver_name: string, decision: string, decided_at: string}>}>
     */
    public function handle(StaffUser $user, ?string $caseId = null): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var list<object{id: string, case_id: string, reference: string, requested_by: string, requester_name: string, reason_code: string, reason: string, legal_basis: string, status: string, created_at: string, approved_at: ?string, open_until: ?string, open: bool, used_at: ?string}> $rows */
            $rows = DB::select(
                "SELECT r.id, r.case_id, c.reference, r.requested_by, s.name AS requester_name, r.reason_code, r.reason,
                        r.legal_basis, r.status, r.created_at, r.approved_at, r.approved_at + identity.unseal_window() AS open_until,
                        r.status = 'approved' AND clock_timestamp() < r.approved_at + identity.unseal_window() AS open, r.used_at
                 FROM identity.unseal_requests r
                 JOIN cases.cases c ON c.id = r.case_id
                 JOIN access.staff_users s ON s.id = r.requested_by
                 WHERE ?::uuid IS NULL OR r.case_id = ?::uuid
                 ORDER BY r.created_at DESC, r.id DESC",
                [$caseId, $caseId],
            );

            /** @var list<object{request_id: string, role: string, approver_id: string, approver_name: string, decision: string, decided_at: string}> $decisions */
            $decisions = DB::select(
                'SELECT a.request_id, a.role, a.approver_staff_id AS approver_id, s.name AS approver_name, a.decision, a.decided_at
                 FROM identity.unseal_approvals a
                 JOIN access.staff_users s ON s.id = a.approver_staff_id
                 ORDER BY a.decided_at, a.role',
            );
            $byRequest = [];
            foreach ($decisions as $decision) {
                $byRequest[$decision->request_id][] = [
                    'role' => $decision->role,
                    'approver_id' => $decision->approver_id,
                    'approver_name' => $decision->approver_name,
                    'decision' => $decision->decision,
                    'decided_at' => $decision->decided_at,
                ];
            }

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'requested_by' => $row->requested_by,
                'requester_name' => $row->requester_name,
                'reason_code' => $row->reason_code,
                'reason' => $row->reason,
                'legal_basis' => $row->legal_basis,
                'status' => $row->status,
                'created_at' => $row->created_at,
                'approved_at' => $row->approved_at,
                'open_until' => $row->open_until,
                'open' => $row->open,
                'used_at' => $row->used_at,
                'decisions' => $byRequest[$row->id] ?? [],
            ], $rows);
        });
    }
}
