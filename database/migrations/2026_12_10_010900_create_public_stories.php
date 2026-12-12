<?php

use App\Database\OwnerMigration;

/*
| "You said, we did" stories (issue #331; screen-index.md A28; FM-084;
| risks.md R7; DPIA "The public"; LEG-26 ⚠ LQ-14; Q126). Part b of A28,
| Lane 1.
|
| - cases.public_stories: one story per corrective action closed as done
|   (C16b, Q115): what people raised ("you said") and what changed ("we
|   did"), in English, 10 to 500 characters each. Neither text carries a
|   run of 7 or more digits (spaces ignored: a phone or ID number) or an
|   email address. A story is a draft, then published, then withdrawn; its
|   texts never change once published, and nothing is deleted.
| - A supervisor or office head of the action's office drafts and edits
|   it; a DPO who did not draft it checks it for personal data and
|   publishes it; a DPO or a manager of that office withdraws it, with a
|   reason. Each step is on the audit chain, without the texts.
| - The texts are translated like reference data (D14): they join the
|   allow-list of config.reference_translations, and a translation shows
|   once a second person approved it for the current English.
| - citizen.public_stories(locales), for gms_citizen: the published
|   stories, newest first, with the office's name, the texts in the first
|   locale of the chain with an approved translation (else English), the
|   day the action was done, and how many cases it answered, shown only
|   from 5 (k = 5).
*/

return new class extends OwnerMigration
{
    /** The allow-list before this migration (issues #100, #254). */
    private const FIELDS_BEFORE = [
        'directory.woredas' => ['name'],
        'directory.kebeles' => ['name'],
        'directory.offices' => ['name'],
        'directory.units' => ['name'],
        'directory.positions' => ['title'],
        'directory.referral_destinations' => ['name', 'hours'],
        'config.categories' => ['name'],
    ];

    private const FIELDS_AFTER = self::FIELDS_BEFORE + [
        'cases.public_stories' => ['you_said', 'we_did'],
    ];

    /**
     * @param  array<string, list<string>>  $fields
     * @return list<string>
     */
    private function allowList(array $fields): array
    {
        $pairs = [];
        foreach ($fields as $table => $names) {
            foreach ($names as $field) {
                $pairs[] = "('{$table}', '{$field}')";
            }
        }
        $pairs = implode(', ', $pairs);

        return [
            <<<SQL
            CREATE OR REPLACE FUNCTION config.reference_fields() RETURNS TABLE (entity_table text, field text)
            LANGUAGE sql IMMUTABLE
            SET search_path = pg_catalog, pg_temp
            AS \$\$ VALUES {$pairs} \$\$
            SQL,
            'ALTER TABLE config.reference_translations DROP CONSTRAINT reference_translations_field_allowed',
            "ALTER TABLE config.reference_translations ADD CONSTRAINT reference_translations_field_allowed CHECK ((entity_table, field) IN ({$pairs}))",
        ];
    }

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.public_stories (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                action_id uuid NOT NULL UNIQUE REFERENCES cases.corrective_actions (id),
                you_said text NOT NULL CHECK (you_said = btrim(you_said) AND char_length(you_said) BETWEEN 10 AND 500),
                we_did text NOT NULL CHECK (we_did = btrim(we_did) AND char_length(we_did) BETWEEN 10 AND 500),
                status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'withdrawn')),
                drafted_by uuid NOT NULL REFERENCES access.staff_users (id),
                drafted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                published_by uuid REFERENCES access.staff_users (id),
                published_at timestamptz,
                withdrawn_by uuid REFERENCES access.staff_users (id),
                withdrawn_at timestamptz,
                withdraw_reason text CHECK (char_length(btrim(withdraw_reason)) BETWEEN 10 AND 500),
                CONSTRAINT public_stories_names_no_one CHECK (
                    replace(you_said, ' ', '') !~ '[0-9]{7}' AND replace(we_did, ' ', '') !~ '[0-9]{7}'
                    AND you_said !~ '\S@\S' AND we_did !~ '\S@\S'),
                CONSTRAINT public_stories_published_whole CHECK (
                    (status = 'draft') = (published_at IS NULL) AND (published_at IS NULL) = (published_by IS NULL)),
                CONSTRAINT public_stories_second_person CHECK (published_by <> drafted_by),
                CONSTRAINT public_stories_withdrawn_whole CHECK (
                    (status = 'withdrawn') = (withdrawn_at IS NOT NULL)
                    AND (withdrawn_at IS NULL) = (withdrawn_by IS NULL)
                    AND (withdrawn_at IS NULL) = (withdraw_reason IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.public_stories IS 'A28: \"You said, we did\", one per corrective action done; drafted by its office, published by a DPO who did not draft it, withdrawn with a reason; never deleted (Q126).'",
            'ALTER TABLE cases.public_stories ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.public_stories FORCE ROW LEVEL SECURITY',

            <<<'SQL'
            CREATE FUNCTION cases.guard_public_story() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'a story is never deleted' USING ERRCODE = '55000';
              END IF;
              IF NEW.id <> OLD.id OR NEW.action_id <> OLD.action_id OR NEW.drafted_by <> OLD.drafted_by
                 OR NEW.drafted_at <> OLD.drafted_at
                 OR (OLD.status <> 'draft' AND (NEW.you_said <> OLD.you_said OR NEW.we_did <> OLD.we_did))
                 OR NOT ((OLD.status = 'draft' AND NEW.status IN ('draft', 'published'))
                      OR (OLD.status = 'published' AND NEW.status = 'withdrawn')) THEN
                RAISE EXCEPTION 'a story is drafted, published once and withdrawn once, and its texts are fixed once published'
                  USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.guard_public_story() FROM PUBLIC',
            'CREATE TRIGGER guard_public_story BEFORE UPDATE OR DELETE ON cases.public_stories FOR EACH ROW EXECUTE FUNCTION cases.guard_public_story()',

            ...$this->allowList(self::FIELDS_AFTER),

            <<<'SQL'
            CREATE FUNCTION cases.draft_public_story(p_action uuid, p_you_said text, p_we_did text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              a cases.corrective_actions := cases.corrective_action_for_update(p_action);
              actor_role text := cases.corrective_action_manager(a.office_id);
              s cases.public_stories;
            BEGIN
              IF a.status <> 'done' THEN
                RAISE EXCEPTION 'a story tells of a corrective action done' USING ERRCODE = '55000';
              END IF;

              SELECT * INTO s FROM cases.public_stories x WHERE x.action_id = a.id FOR UPDATE;
              IF NOT FOUND THEN
                INSERT INTO cases.public_stories (action_id, you_said, we_did, drafted_by)
                VALUES (a.id, btrim(p_you_said), btrim(p_we_did), actor)
                RETURNING * INTO s;
              ELSIF s.status <> 'draft' THEN
                RAISE EXCEPTION 'the story is already published' USING ERRCODE = '55000';
              ELSE
                UPDATE cases.public_stories x SET you_said = btrim(p_you_said), we_did = btrim(p_we_did)
                WHERE x.id = s.id;
              END IF;

              PERFORM audit.append('staff', actor, actor_role, 'public_story.drafted', NULL, 'cases.public_stories:' || s.id::text,
                jsonb_build_object('action_id', a.id), p_source_ip);
              RETURN s.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.draft_public_story(uuid, text, text, inet) IS 'A28: a supervisor or office head of the office drafts, or edits the draft of, the story of a corrective action done (Q126).'",
            'REVOKE EXECUTE ON FUNCTION cases.draft_public_story(uuid, text, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.draft_public_story(uuid, text, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.publish_public_story(p_story uuid, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['dpo']);
              s cases.public_stories;
            BEGIN
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'a DPO publishes a story' USING ERRCODE = '42501';
              END IF;
              SELECT * INTO s FROM cases.public_stories x WHERE x.id = p_story FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such story' USING ERRCODE = 'P0002';
              END IF;
              IF s.drafted_by = actor THEN
                RAISE EXCEPTION 'a DPO who did not draft the story publishes it' USING ERRCODE = '42501';
              END IF;
              IF s.status <> 'draft' THEN
                RAISE EXCEPTION 'the story is already published' USING ERRCODE = '55000';
              END IF;

              UPDATE cases.public_stories x SET status = 'published', published_by = actor, published_at = clock_timestamp()
              WHERE x.id = s.id;

              PERFORM audit.append('staff', actor, actor_role, 'public_story.published', NULL, 'cases.public_stories:' || s.id::text,
                jsonb_build_object('action_id', s.action_id), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.publish_public_story(uuid, inet) IS 'A28: a DPO who did not draft the story checks it for personal data and publishes it (Q126).'",
            'REVOKE EXECUTE ON FUNCTION cases.publish_public_story(uuid, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.publish_public_story(uuid, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.withdraw_public_story(p_story uuid, p_reason text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              actor_role text := sla.staff_acts_as(ARRAY['dpo']);
              s cases.public_stories;
              office uuid;
            BEGIN
              SELECT * INTO s FROM cases.public_stories x WHERE x.id = p_story FOR UPDATE;
              IF FOUND THEN
                SELECT a.office_id INTO office FROM cases.corrective_actions a WHERE a.id = s.action_id;
              END IF;
              IF NOT FOUND OR (actor_role IS NULL AND NOT cases.staff_covers_office(office)) THEN
                RAISE EXCEPTION 'no such story' USING ERRCODE = 'P0002';
              END IF;
              IF actor_role IS NULL THEN
                actor_role := cases.corrective_action_manager(office);
              END IF;
              IF s.status <> 'published' THEN
                RAISE EXCEPTION 'only a published story is withdrawn' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason)) NOT BETWEEN 10 AND 500 THEN
                RAISE EXCEPTION 'a withdrawal gives a reason of 10 to 500 characters' USING ERRCODE = '22023';
              END IF;

              UPDATE cases.public_stories x
              SET status = 'withdrawn', withdrawn_by = actor, withdrawn_at = clock_timestamp(), withdraw_reason = btrim(p_reason)
              WHERE x.id = s.id;

              PERFORM audit.append('staff', actor, actor_role, 'public_story.withdrawn', NULL, 'cases.public_stories:' || s.id::text,
                jsonb_build_object('action_id', s.action_id), p_source_ip);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.withdraw_public_story(uuid, text, inet) IS 'A28: a DPO, or a supervisor or office head of the office, withdraws a published story with a reason (Q126).'",
            'REVOKE EXECUTE ON FUNCTION cases.withdraw_public_story(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.withdraw_public_story(uuid, text, inet) TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.public_stories_list()
            RETURNS TABLE (id uuid, action_id uuid, office_id uuid, office_name text, action_title text, action_outcome text,
                           you_said text, we_did text, status text, drafted_by uuid, drafted_at timestamptz,
                           published_by uuid, published_at timestamptz, withdrawn_by uuid, withdrawn_at timestamptz,
                           withdraw_reason text, cases integer)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              dpo boolean := sla.staff_acts_as(ARRAY['dpo']) IS NOT NULL;
            BEGIN
              RETURN QUERY
              SELECT s.id, s.action_id, a.office_id, o.name, a.title, a.outcome, s.you_said, s.we_did, s.status,
                     s.drafted_by, s.drafted_at, s.published_by, s.published_at, s.withdrawn_by, s.withdrawn_at, s.withdraw_reason,
                     (SELECT count(*) FROM cases.corrective_action_cases l WHERE l.action_id = a.id)::integer
              FROM cases.public_stories s
              JOIN cases.corrective_actions a ON a.id = s.action_id
              JOIN directory.offices o ON o.id = a.office_id
              WHERE access.current_staff_id() IS NOT NULL AND (dpo OR cases.staff_covers_office(a.office_id))
              ORDER BY s.status <> 'draft', s.status <> 'published', coalesce(s.withdrawn_at, s.published_at, s.drafted_at) DESC, s.id;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.public_stories_list() IS 'A28: the stories of the offices a person''s scope covers, or every story for a DPO: drafts first, then published, then withdrawn (Q126).'",
            'REVOKE EXECUTE ON FUNCTION cases.public_stories_list() FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.public_stories_list() TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION citizen.public_stories(p_locales text[] DEFAULT '{}')
            RETURNS TABLE (id uuid, office_name text, office_name_lang text, you_said text, you_said_lang text,
                           we_did text, we_did_lang text, done_on date, published_on date, cases integer)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT s.id, o_name.text, o_name.lang, said.text, said.lang, did.text, did.lang,
                     sla.local_day(a.closed_at), sla.local_day(s.published_at),
                     CASE WHEN linked.n >= 5 THEN linked.n END
              FROM cases.public_stories s
              JOIN cases.corrective_actions a ON a.id = s.action_id
              JOIN directory.offices o ON o.id = a.office_id
              CROSS JOIN LATERAL config.translated('directory.offices', o.id, 'name', o.name, p_locales) o_name
              CROSS JOIN LATERAL config.translated('cases.public_stories', s.id, 'you_said', s.you_said, p_locales) said
              CROSS JOIN LATERAL config.translated('cases.public_stories', s.id, 'we_did', s.we_did, p_locales) did
              CROSS JOIN LATERAL (SELECT count(*)::integer AS n FROM cases.corrective_action_cases l WHERE l.action_id = a.id) linked
              WHERE s.status = 'published'
              ORDER BY s.published_at DESC, s.id
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.public_stories(text[]) IS 'A28: the published \"You said, we did\" stories, newest first, in the first locale with an approved translation, else English; the cases count only from 5 (Q126).'",
            'REVOKE EXECUTE ON FUNCTION citizen.public_stories(text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.public_stories(text[]) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.public_stories(text[])',
            'DROP FUNCTION cases.public_stories_list()',
            'DROP FUNCTION cases.withdraw_public_story(uuid, text, inet)',
            'DROP FUNCTION cases.publish_public_story(uuid, inet)',
            'DROP FUNCTION cases.draft_public_story(uuid, text, text, inet)',
            "DELETE FROM config.reference_translations WHERE entity_table = 'cases.public_stories'",
            ...$this->allowList(self::FIELDS_BEFORE),
            'DROP TABLE cases.public_stories',
            'DROP FUNCTION cases.guard_public_story()',
        ]);
    }
};
