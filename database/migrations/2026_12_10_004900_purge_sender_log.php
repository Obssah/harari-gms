<?php

use App\Database\OwnerMigration;

/*
| The 90-day deletion of the notice sender's records (issue #188;
| notifications.md §7.5; DPIA §5 "Notice outbox and delivery attempts").
| Module M5, Lane 2.
|
| - messaging.purge_sender_log(), for gms_worker: deletes the delivery
|   attempts and contact reads older than 90 days, then the notices made
|   more than 90 days ago that have ended (sent, failed or cancelled) and
|   have nothing left that points at them. A case on a legal hold keeps
|   all of them. It returns how many of each went; one audit event,
|   retention.sender_log_deleted, carries the counts when anything went.
| - messaging.guard_notice lets an ended notice be deleted 90 days after it
|   was made, and refuses any other delete as before. The guard on the
|   attempts and reads is unchanged.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::guardNotice(<<<'SQL'
              IF TG_OP = 'DELETE' THEN
                IF OLD.status IN ('sent', 'failed', 'cancelled') AND OLD.created_at < clock_timestamp() - interval '90 days' THEN
                  RETURN OLD;
                END IF;
                RAISE EXCEPTION 'a notice is deleted only once it has ended and is 90 days old' USING ERRCODE = '55000';
              END IF;
            SQL),

            <<<'SQL'
            CREATE FUNCTION messaging.purge_sender_log()
            RETURNS TABLE (notices integer, attempts integer, reads integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              cutoff timestamptz := clock_timestamp() - interval '90 days';
            BEGIN
              DELETE FROM messaging.delivery_attempts a
              USING messaging.notification_outbox o
              WHERE o.id = a.outbox_id AND a.created_at < cutoff AND NOT audit.case_on_hold(o.case_id);
              GET DIAGNOSTICS attempts = ROW_COUNT;

              DELETE FROM messaging.contact_reads r
              USING messaging.notification_outbox o
              WHERE o.id = r.outbox_id AND r.created_at < cutoff AND NOT audit.case_on_hold(o.case_id);
              GET DIAGNOSTICS reads = ROW_COUNT;

              DELETE FROM messaging.notification_outbox o
              WHERE o.status IN ('sent', 'failed', 'cancelled') AND o.created_at < cutoff
                AND NOT audit.case_on_hold(o.case_id)
                AND NOT EXISTS (SELECT 1 FROM messaging.delivery_attempts a WHERE a.outbox_id = o.id)
                AND NOT EXISTS (SELECT 1 FROM messaging.contact_reads r WHERE r.outbox_id = o.id);
              GET DIAGNOSTICS notices = ROW_COUNT;

              IF notices + attempts + reads > 0 THEN
                PERFORM audit.append('system', NULL, NULL, 'retention.sender_log_deleted', NULL, NULL,
                  jsonb_build_object('notices', notices, 'attempts', attempts, 'reads', reads), NULL);
              END IF;

              RETURN NEXT;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.purge_sender_log() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.purge_sender_log() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.purge_sender_log()',
            self::guardNotice(<<<'SQL'
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'notices are cancelled, never deleted' USING ERRCODE = '55000';
              END IF;
            SQL),
        ]);
    }

    /** messaging.guard_notice as in 003400, with $delete as its first check. */
    private static function guardNotice(string $delete): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION messaging.guard_notice() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
            {$delete}
              IF (NEW.id, NEW.case_id, NEW.channel, NEW.template_key, NEW.locale, NEW.created_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.channel, OLD.template_key, OLD.locale, OLD.created_at)
                 OR NOT (NEW.events @> OLD.events) THEN
                RAISE EXCEPTION 'a notice only gains events' USING ERRCODE = '55000';
              END IF;
              -- A notice waits longer only when a failed try puts it back in the queue.
              IF NEW.available_at IS DISTINCT FROM OLD.available_at
                 AND NOT (OLD.status = 'sending' AND NEW.status = 'queued' AND NEW.available_at > OLD.available_at) THEN
                RAISE EXCEPTION 'a notice waits longer only for a retry' USING ERRCODE = '55000';
              END IF;
              IF NEW.status <> OLD.status AND NOT (OLD.status, NEW.status) IN
                   (('queued', 'sending'), ('queued', 'cancelled'), ('sending', 'sent'), ('sending', 'failed'), ('sending', 'queued')) THEN
                RAISE EXCEPTION 'a notice goes from % to % only by the outbox rules', OLD.status, NEW.status USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'queued' AND NEW.status = 'sending'
                 AND NOT messaging.notice_allowed(NEW.case_id, NEW.channel, NEW.template_key) THEN
                RAISE EXCEPTION 'this notice is no longer allowed; cancel it' USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'cancelled' AND NEW.events <> OLD.events THEN
                RAISE EXCEPTION 'a cancelled notice is never changed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL;
    }
};
