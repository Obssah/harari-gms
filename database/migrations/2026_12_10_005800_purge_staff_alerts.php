<?php

use App\Database\OwnerMigration;

/*
| The 90-day deletion of staff alerts, and of a disabled person's alert
| choice (issue #206; notifications.md §6; Q70, Q71). Module M5, Lane 2.
|
| - messaging.purge_staff_alerts(), for gms_worker, in the daily retention
|   run: deletes the staff alerts that ended (sent, failed or cancelled) or
|   found nothing (empty) and were queued more than 90 days ago, and the
|   alert choices (with any phone number) of accounts disabled more than
|   90 days ago. Staff alerts belong to no case, so no legal hold applies.
|   It returns how many of each went; one audit event,
|   retention.staff_alerts_deleted, carries the counts when anything went.
| - messaging.guard_staff_alert lets such an alert be deleted, and refuses
|   any other delete as before.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::guardStaffAlert(<<<'SQL'
              IF TG_OP = 'DELETE' THEN
                IF OLD.status IN ('sent', 'failed', 'cancelled', 'empty') AND OLD.queued_at < clock_timestamp() - interval '90 days' THEN
                  RETURN OLD;
                END IF;
                RAISE EXCEPTION 'a staff alert is deleted only once it has ended and is 90 days old' USING ERRCODE = '55000';
              END IF;
            SQL),

            <<<'SQL'
            CREATE FUNCTION messaging.purge_staff_alerts()
            RETURNS TABLE (alerts integer, choices integer)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              cutoff timestamptz := clock_timestamp() - interval '90 days';
            BEGIN
              DELETE FROM messaging.staff_alerts s
              WHERE s.status IN ('sent', 'failed', 'cancelled', 'empty') AND s.queued_at < cutoff;
              GET DIAGNOSTICS alerts = ROW_COUNT;

              DELETE FROM access.staff_alert_choices c
              USING access.staff_users u
              WHERE u.id = c.staff_user_id AND u.status = 'disabled' AND u.disabled_at < cutoff;
              GET DIAGNOSTICS choices = ROW_COUNT;

              IF alerts + choices > 0 THEN
                PERFORM audit.append('system', NULL, NULL, 'retention.staff_alerts_deleted', NULL, NULL,
                  jsonb_build_object('alerts', alerts, 'choices', choices), NULL);
              END IF;

              RETURN NEXT;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION messaging.purge_staff_alerts() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION messaging.purge_staff_alerts() TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION messaging.purge_staff_alerts()',
            self::guardStaffAlert(<<<'SQL'
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'staff alerts are never deleted' USING ERRCODE = '55000';
              END IF;
            SQL),
        ]);
    }

    /** messaging.guard_staff_alert as in 005700, with $delete as its first check. */
    private static function guardStaffAlert(string $delete): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION messaging.guard_staff_alert() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
            {$delete}
              IF (NEW.id, NEW.staff_user_id, NEW.cadence, NEW.channel, NEW.locale, NEW.case_count, NEW.newest_item_at, NEW.queued_at)
                 IS DISTINCT FROM (OLD.id, OLD.staff_user_id, OLD.cadence, OLD.channel, OLD.locale, OLD.case_count, OLD.newest_item_at, OLD.queued_at) THEN
                RAISE EXCEPTION 'a staff alert keeps what was queued' USING ERRCODE = '55000';
              END IF;
              IF NEW.attempts < OLD.attempts THEN
                RAISE EXCEPTION 'a staff alert only gains tries' USING ERRCODE = '55000';
              END IF;
              IF NOT ((OLD.status, NEW.status) IN (('queued', 'sending'), ('queued', 'cancelled'), ('sending', 'sending'),
                  ('sending', 'sent'), ('sending', 'queued'), ('sending', 'failed'), ('sending', 'cancelled'))) THEN
                RAISE EXCEPTION 'a staff alert goes from % to % only by the sender''s rules', OLD.status, NEW.status USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL;
    }
};
