<?php

use App\Database\OwnerMigration;

/*
| The replies of the short code as D08 templates (ADR-0036 point 3; part
| d1; issue #1022; Q294). Module M5, Lane 1.
|
| - config.message_template_variables learns the sms.reply.* templates
|   and their variables, so a translator or language reviewer saves a
|   reply's text in D08 and a second language reviewer approves it, as
|   for every other outside text (#264). The sender renders the text in
|   force (TemplateTexts), else the language file.
*/

return new class extends OwnerMigration
{
    /** The templates before this migration (2026_12_10_012700_create_otp_sender). */
    private const BEFORE = <<<'SQL'
        WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
        WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
        WHEN 'citizen.receipt_copy' THEN ARRAY['receipt']
        WHEN 'citizen.otp' THEN ARRAY['code']
        WHEN 'staff.alert' THEN ARRAY['count']
        WHEN 'letter.opening' THEN ARRAY['date', 'reference']
        WHEN 'letter.t4.redirected' THEN ARRAY['contact', 'referral']
        WHEN 'letter.t4.referral_hours' THEN ARRAY['hours']
        WHEN 'letter.appeal_by' THEN ARRAY['date']
        WHEN 'letter.rate_by' THEN ARRAY['date']
        WHEN 'letter.t4.not_accepted' THEN '{}'::text[]
        WHEN 'letter.t12' THEN '{}'::text[]
        WHEN 'letter.t12.corrective_action' THEN '{}'::text[]
        WHEN 'letter.t17' THEN '{}'::text[]
        WHEN 'letter.t18' THEN '{}'::text[]
        WHEN 'letter.t20' THEN '{}'::text[]
        WHEN 'letter.reasons' THEN '{}'::text[]
        WHEN 'letter.closing' THEN '{}'::text[]
    SQL;

    /** The replies of the short code (SmsReplyRenderer::KEYS; TemplateLinter::VARIABLES). */
    private const SMS = <<<'SQL'
        WHEN 'sms.reply.help' THEN ARRAY['hotline', 'site']
        WHEN 'sms.reply.help_site' THEN ARRAY['site']
        WHEN 'sms.reply.status' THEN ARRAY['site', 'stage']
        WHEN 'sms.reply.status_by' THEN ARRAY['date', 'site', 'stage']
        WHEN 'sms.reply.status_refused' THEN '{}'::text[]
        WHEN 'sms.reply.status_locked' THEN ARRAY['site']
        WHEN 'sms.reply.status_many' THEN ARRAY['site']
        WHEN 'sms.reply.stopped' THEN ARRAY['site']
        WHEN 'sms.reply.file_menu' THEN ARRAY['languages']
        WHEN 'sms.reply.file_ask' THEN ARRAY['site']
        WHEN 'sms.reply.file_limit' THEN ARRAY['site']
        WHEN 'sms.reply.filed' THEN ARRAY['pin', 'receipt']
        WHEN 'sms.reply.filed_cut' THEN ARRAY['pin', 'receipt', 'site']
        WHEN 'sms.reply.call_queued' THEN ARRAY['site']
    SQL;

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::variables(self::BEFORE.self::SMS),
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141, Q146, Q294). Keep in step with TemplateLinter::VARIABLES.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            "DELETE FROM config.message_templates WHERE template LIKE 'sms.reply.%'",
            self::variables(self::BEFORE),
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141, Q146). Keep in step with TemplateLinter::VARIABLES.'",
        ]);
    }

    private static function variables(string $cases): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$
              SELECT CASE p_template
            {$cases}
              END
            \$\$
            SQL;
    }
};
