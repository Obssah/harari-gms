<?php

use App\Database\OwnerMigration;

/*
| Letters, part b: the letter texts become D08 templates (issue #274;
| notifications.md §5, §8; staff-console-map.md C15, D08; Q103).
| Module M5, Lane 1.
|
| config.message_template_variables gains the letter templates and their
| variables, so a letter text is saved, approved and versioned like an
| outside notice text, and config.message_templates keeps each one to its
| variables. The SMS rules of the linter do not apply to letters, which are
| content; the app skips them (TemplateLinter). down() restores the
| function of 2026_12_10_008600.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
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
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside or letter template may use, or NULL for an unknown template (notifications.md §5.1, §8; Q99, Q103). Keep in step with TemplateLinter::VARIABLES.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION config.message_template_variables(p_template text) RETURNS text[]
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT CASE p_template
                WHEN 'citizen.notice.generic' THEN ARRAY['site', 'tag']
                WHEN 'citizen.notice.discreet' THEN ARRAY['tag']
                WHEN 'staff.alert' THEN ARRAY['count']
              END
            $$
            SQL,
            "COMMENT ON FUNCTION config.message_template_variables(text) IS 'D08: the variables an outside template may use, or NULL for an unknown template (notifications.md §5.1; Q99). Keep in step with TemplateLinter::VARIABLES.'",
        ]);
    }
};
