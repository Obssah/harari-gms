<?php

namespace App\Actions\Audit;

use JsonException;

/**
 * One audit event as the audit log page and its export show it (Q88).
 */
final class AuditLogRow
{
    /**
     * @param  object{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: string, source_ip: ?string}  $row
     * @return array{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: array<string, mixed>, source_ip: ?string}
     *
     * @throws JsonException
     */
    public static function from(object $row): array
    {
        $data = json_decode($row->data, true, 512, JSON_THROW_ON_ERROR);

        return [
            'id' => $row->id,
            'occurred_at' => $row->occurred_at,
            'actor_kind' => $row->actor_kind,
            'actor_ref' => $row->actor_ref,
            'actor_role' => $row->actor_role,
            'action' => $row->action,
            'case_id' => $row->case_id,
            'subject' => $row->subject,
            'data' => is_array($data) ? $data : [],
            'source_ip' => $row->source_ip,
        ];
    }
}
