<?php

use App\Database\OwnerMigration;

/*
| Each language's aliases for the keywords of the short code (ADR-0036
| point 3; part d2; issue #1024; Q280, Q295). Module M5, Lane 1.
|
| - config.message_template_variables learns sms.keyword.gms, .status,
|   .call, .help and .stop, with no variables. A translator or language
|   reviewer saves the words that mean the keyword in their language, and
|   a second language reviewer approves them, as for every D08 text. They
|   have no language file text: until one is approved, a language has
|   only the Latin keywords.
| - citizen.sms_keyword_aliases(), for gms_citizen: the approved alias
|   texts, so the webhook of the citizen site can read them and nothing
|   else of config.message_templates.
*/

return new class extends OwnerMigration
{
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

    /** The replies of the short code, from part d1 (2026_12_10_019700_add_sms_reply_templates). */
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

    /** The keyword templates of this migration (SmsKeyword::template; TemplateLinter::VARIABLES). */
    private const KEYWORDS = <<<'SQL'
        WHEN 'sms.keyword.gms' THEN '{}'::text[]
        WHEN 'sms.keyword.status' THEN '{}'::text[]
        WHEN 'sms.keyword.call' THEN '{}'::text[]
        WHEN 'sms.keyword.help' THEN '{}'::text[]
        WHEN 'sms.keyword.stop' THEN '{}'::text[]
    SQL;

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            self::variables(self::BEFORE.self::SMS.self::KEYWORDS),
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141, Q146, Q294, Q295). Keep in step with TemplateLinter::VARIABLES.'",

            <<<'SQL'
            CREATE FUNCTION citizen.sms_keyword_aliases() RETURNS TABLE (template text, locale text, text text)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT t.template, t.locale, t.text
                FROM config.message_templates t
               WHERE t.status = 'approved' AND t.template LIKE 'sms.keyword.%'
               ORDER BY t.template, t.locale
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.sms_keyword_aliases() IS 'The approved keyword aliases of each language, for the short code (ADR-0036 part d2; Q295).'",
            'REVOKE EXECUTE ON FUNCTION citizen.sms_keyword_aliases() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sms_keyword_aliases() TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.sms_keyword_aliases()',
            "DELETE FROM config.message_templates WHERE template LIKE 'sms.keyword.%'",
            self::variables(self::BEFORE.self::SMS),
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103, Q141, Q146, Q294). Keep in step with TemplateLinter::VARIABLES.'",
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
