<?php

namespace App\Actions\Audit;

use App\Domain\Evidence\StorageArea;
use App\Ports\EvidenceStore;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The daily retention run (issue #84; data-model.md §9), on the worker,
 * as gms_worker.
 *
 * 1. Vault contacts of cases closed for 90 days go (DPIA §5.1).
 * 2. Each closed case past its retention period and not on a legal hold
 *    is purged in its own transaction (audit.purge_case): the data keys
 *    are destroyed there, which already makes the evidence unreadable.
 * 3. Then the objects are deleted from storage. One that cannot be
 *    deleted is reported and left: without its key it is noise.
 * 4. The notice sender's delivery attempts, contact reads and ended
 *    notices go after 90 days (issue #188; notifications.md §7.5).
 * 5. Ended staff alerts go after 90 days, and so does the alert choice of
 *    an account disabled for 90 days (issue #206; Q71).
 */
final class ApplyRetention
{
    public const BATCH = 200;

    public function __construct(private readonly EvidenceStore $store) {}

    /**
     * @return array{contacts: int, cases: int, objects: int, object_failures: int, sender_notices: int, sender_attempts: int, sender_reads: int, staff_alerts: int, staff_alert_choices: int}
     */
    public function handle(int $batch = self::BATCH): array
    {
        $contacts = (int) DB::transaction(fn () => DB::scalar('SELECT audit.purge_expired_contacts()'));

        /** @var list<object{id: string}> $due */
        $due = DB::select('SELECT id FROM audit.retention_due(?) AS id', [$batch]);
        $objects = 0;
        $failures = 0;

        foreach ($due as $case) {
            /** @var list<object{object_key: string, area: string}> $shredded */
            $shredded = DB::transaction(fn (): array => DB::select(
                'SELECT object_key, area FROM audit.purge_case(?::uuid)',
                [$case->id],
            ));

            foreach ($shredded as $object) {
                try {
                    $this->store->delete(StorageArea::from($object->area), $object->object_key);
                    $objects++;
                } catch (Throwable $e) {
                    report($e);
                    $failures++;
                }
            }
        }

        /** @var object{notices: int, attempts: int, reads: int} $log */
        $log = DB::transaction(fn (): object => DB::selectOne('SELECT notices, attempts, reads FROM messaging.purge_sender_log()'));

        /** @var object{alerts: int, choices: int} $staff */
        $staff = DB::transaction(fn (): object => DB::selectOne('SELECT alerts, choices FROM messaging.purge_staff_alerts()'));

        return [
            'contacts' => $contacts, 'cases' => count($due), 'objects' => $objects, 'object_failures' => $failures,
            'sender_notices' => (int) $log->notices, 'sender_attempts' => (int) $log->attempts, 'sender_reads' => (int) $log->reads,
            'staff_alerts' => (int) $staff->alerts, 'staff_alert_choices' => (int) $staff->choices,
        ];
    }
}
