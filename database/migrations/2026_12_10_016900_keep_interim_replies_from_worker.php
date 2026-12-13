<?php

use App\Database\OwnerMigration;

/*
| The worker no longer reads interim replies or extensions (issue #735;
| threat model TM-6.1; Q203).
|
| - gms_worker runs the evidence scan, which hands citizens' files to
|   ClamAV, GD, qpdf and the Office stripper. A parser bug there runs with
|   the worker's rights, so those rights are what such a bug can read.
| - sla.interim_replies holds the officer's free-text explanation to the
|   citizen, and sla.extensions who approved it. The worker could read
|   every row (policy worker_reads, USING true), but nothing it runs
|   reads either table: the escalation and analytics functions it calls
|   are SECURITY DEFINER and read them as their owner.
| - So the grant and the policies go. The worker keeps the clocks, pauses
|   and escalation events, which hold no free text and which
|   App\Actions\Sla\EscalateCases counts.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'REVOKE SELECT ON sla.interim_replies, sla.extensions FROM gms_worker',
            'DROP POLICY worker_reads ON sla.interim_replies',
            'DROP POLICY worker_reads ON sla.extensions',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'CREATE POLICY worker_reads ON sla.interim_replies FOR SELECT TO gms_worker USING (true)',
            'CREATE POLICY worker_reads ON sla.extensions FOR SELECT TO gms_worker USING (true)',
            'GRANT SELECT ON sla.interim_replies, sla.extensions TO gms_worker',
        ]);
    }
};
