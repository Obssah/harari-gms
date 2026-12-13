<?php

namespace App\Actions\Audit;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The deletion certificates the retention run writes (C21; issue #564;
 * issue #84; data-model.md §9; Q173). Only an auditor or the DPO sees any
 * (RLS). A certificate holds counts only, never what was deleted; its
 * hash is SHA-256 of the canonical text of its other fields, and the
 * database checks it again on every read.
 */
final class DeletionCertificates
{
    /**
     * Every certificate, newest first.
     *
     * @return list<array{id: string, case_reference: string, retention_class: string, closed_month: string, deleted_at: string, items: array<string, int>, hash: string, intact: bool, canonical: string}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, case_reference: string, retention_class: string, closed_month: string, deleted_at: string, items: string, hash: string, intact: bool, canonical: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT id, case_reference, retention_class, closed_month, deleted_at, items::text AS items,
                    encode(hash, 'hex') AS hash, hash = sha256(convert_to(canonical, 'UTF8')) AS intact, canonical
               FROM (SELECT d.*, jsonb_build_object('id', d.id, 'case_reference', d.case_reference, 'retention_class', d.retention_class,
                              'closed_month', d.closed_month, 'items', d.items)::text AS canonical
                       FROM audit.deletion_certificates d) c
              ORDER BY deleted_at DESC, id",
        ));

        return array_map(function (object $r): array {
            /** @var array<string, int> $items */
            $items = json_decode($r->items, true, flags: JSON_THROW_ON_ERROR);

            return [
                'id' => $r->id, 'case_reference' => $r->case_reference, 'retention_class' => $r->retention_class,
                'closed_month' => $r->closed_month, 'deleted_at' => $r->deleted_at, 'items' => $items,
                'hash' => $r->hash, 'intact' => $r->intact, 'canonical' => $r->canonical,
            ];
        }, $rows);
    }
}
