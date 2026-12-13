<?php

namespace App\Actions\Audit;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Domain\Audit\AuditExportTooLarge;
use App\Domain\Audit\AuditLogRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use App\Support\Translation\TranslationFile;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * ExportAudit on the audit log page (C20; issue #240; Q88): an auditor or
 * the DPO downloads the events of a range of at most 31 days, oldest
 * first, as CSV, after a step-up for audit.export that names no case. At
 * most 10 000 events; the same filters as the page. The export writes
 * the audit.exported event, with the range, the filters and the number
 * of rows, in the same transaction, so the export itself is on the log.
 * A cell that a spreadsheet would read as a formula starts with an
 * apostrophe, by the same rule as the translator kit and the open data
 * (issue #745). The table's own checks keep every column from starting
 * so today; the escape keeps the export safe if a column is added.
 */
final class ExportAuditLog
{
    public const STEP_UP_ACTION = 'audit.export';

    private const COLUMNS = ['id', 'occurred_at', 'actor_kind', 'actor_ref', 'actor_role', 'action', 'case_id', 'subject', 'data', 'source_ip'];

    public function __construct(private readonly AuditWriter $audit) {}

    /**
     * @return string the CSV, with a header line
     *
     * @throws AuditLogRefused|AuditExportTooLarge|StepUpRequired|InvalidArgumentException|JsonException
     */
    public function handle(
        StaffUser $user,
        DateTimeInterface $from,
        DateTimeInterface $to,
        ?string $actorId = null,
        ?string $caseId = null,
        ?string $action = null,
    ): string {
        try {
            $rows = StaffContext::run($user->id, function () use ($user, $from, $to, $actorId, $caseId, $action): array {
                /** @var list<object{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: string, source_ip: ?string}> $found */
                $found = DB::select(
                    'SELECT id, occurred_at, actor_kind, actor_ref, actor_role, action, case_id, subject, data, source_ip
                     FROM audit.export_events(?::timestamptz, ?::timestamptz, ?::uuid, ?::uuid, ?)',
                    [$from->format(SearchAuditLog::TIME_FORMAT), $to->format(SearchAuditLog::TIME_FORMAT), $actorId, $caseId, $action],
                );

                $this->audit->record(AuditEvent::staff($user->id, 'audit.exported', data: [
                    'from' => $from->format(SearchAuditLog::TIME_FORMAT),
                    'to' => $to->format(SearchAuditLog::TIME_FORMAT),
                    'actor' => $actorId,
                    'case_id' => $caseId,
                    'action' => $action,
                    'rows' => count($found),
                ]));

                return $found;
            });
        } catch (QueryException $e) {
            throw AuditLogErrors::map($e);
        }

        return self::csv($rows);
    }

    /**
     * The rows as CSV, with a header line.
     *
     * @param  list<object{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: string, source_ip: ?string}>  $rows
     */
    public static function csv(array $rows): string
    {
        $out = fopen('php://temp', 'r+b');
        if ($out === false) {
            throw new RuntimeException('Cannot open a buffer for the export.');
        }
        fputcsv($out, self::COLUMNS, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(
                static fn (int|string|null $cell): string => TranslationFile::escapeCell((string) $cell),
                [
                    $row->id, $row->occurred_at, $row->actor_kind, $row->actor_ref, $row->actor_role,
                    $row->action, $row->case_id, $row->subject, $row->data, $row->source_ip,
                ],
            ), escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
