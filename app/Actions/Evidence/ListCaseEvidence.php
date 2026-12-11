<?php

namespace App\Actions\Evidence;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The Evidence tab of the case workspace (screen C05d; issue #216),
 * in the order the items were uploaded. It runs in the staff RLS context, so a case the person
 * cannot see, or is excluded from, is not found. It never returns the
 * file name, which is encrypted and opened only with the file itself
 * (staff-console-map.md §6), nor any storage key. Who uploaded is the
 * citizen or a named member of staff, from the custody record.
 */
final class ListCaseEvidence
{
    /**
     * @return list<array{id: string, kind: string, mime_type: string, size_bytes: int, sha256: string, scan_status: string, has_safe_copy: bool, shredded: bool, uploaded_by: string, uploader_staff_id: ?string, uploader_name: ?string, created_at: string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{id: string, kind: string, mime_type: string, size_bytes: int, sha256: string, scan_status: string, has_safe_copy: bool, shredded: bool, uploaded_by: string, uploader_staff_id: ?string, uploader_name: ?string, created_at: string}> $rows */
            $rows = DB::select(
                "SELECT e.id, e.kind, e.mime_type, e.size_bytes, encode(e.sha256, 'hex') AS sha256, e.scan_status,
                        e.safe_object_key IS NOT NULL AS has_safe_copy, e.shredded_at IS NOT NULL AS shredded,
                        k.actor_kind AS uploaded_by, k.actor_staff_id AS uploader_staff_id, s.name AS uploader_name, e.created_at
                 FROM evidence.evidence_items e
                 JOIN evidence.custody_events k ON k.evidence_id = e.id AND k.event = 'uploaded'
                 LEFT JOIN access.staff_users s ON s.id = k.actor_staff_id
                 WHERE e.case_id = ?::uuid
                 ORDER BY k.occurred_at, e.id",
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'kind' => $row->kind,
                'mime_type' => $row->mime_type,
                'size_bytes' => $row->size_bytes,
                'sha256' => $row->sha256,
                'scan_status' => $row->scan_status,
                'has_safe_copy' => $row->has_safe_copy,
                'shredded' => $row->shredded,
                'uploaded_by' => $row->uploaded_by,
                'uploader_staff_id' => $row->uploader_staff_id,
                'uploader_name' => $row->uploader_name,
                'created_at' => $row->created_at,
            ], $rows);
        });
    }
}
