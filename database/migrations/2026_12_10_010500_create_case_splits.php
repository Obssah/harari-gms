<?php

use App\Database\OwnerMigration;

/*
| Splitting a case with several issues (issue #323; staff-console-map.md
| C08 SplitCase; domain-model.md §3.3; data-model.md §3.1 case_links,
| identity.receipt_cases; Q122). Module M3, Lane 1.
|
| - cases.split_case(case, categories, reason, ip), for gms_staff: a
|   supervisor (or the independent queue) who sees the case splits off one
|   new case per extra issue, each on a category the citizen site offers.
|   The original keeps the first issue and does not change.
| - Only before routing (registered or triage), so no office, officer or
|   resolution clock is yet attached. A confidential filing is not split:
|   its sealed name and contact belong to one case (Q122).
| - A new case copies the filing: the text and its language, the place,
|   the incident date, the channel, who filed and how, the identity mode
|   and filer, urgency and sensitivity. It starts as registered, with its
|   own reference, notice tag, SLA policy version and clocks. It gets the
|   original's exclusions, so an excluded official never sees it; its
|   receipts, so the filer's receipt opens it; and its notice choices.
|   Messages, evidence, answers, parties and translations stay on the
|   original.
| - cases.case_links gains kind split_from (new case -> original), with
|   the reason. A split link is never removed.
| - Audit: case.split on the original (the new case ids), case.split_from
|   on each new case (the original's id and the category). The reason is
|   on the link, not in the audit data.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE cases.case_links DROP CONSTRAINT case_links_kind_check',
            "ALTER TABLE cases.case_links ADD CONSTRAINT case_links_kind_check CHECK (kind IN ('link', 'split_from'))",
            "COMMENT ON COLUMN cases.case_links.kind IS 'link: two related cases, no direction (Q78). split_from: case_id was split off linked_case_id (Q122); never removed.'",

            <<<'SQL'
            CREATE FUNCTION cases.keep_split_link() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              RAISE EXCEPTION 'a split is part of the record: its link is never removed' USING ERRCODE = '55000';
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.keep_split_link() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER keep_split_link BEFORE UPDATE ON cases.case_links
            FOR EACH ROW WHEN (OLD.kind = 'split_from') EXECUTE FUNCTION cases.keep_split_link()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.split_case(p_case_id uuid, p_categories uuid[], p_reason text, p_source_ip inet) RETURNS uuid[]
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              staff uuid := access.current_staff_id();
              actor_role text;
              reason text := btrim(p_reason, E' \t\r\n');
              category uuid;
              part uuid;
              parts uuid[] := '{}';
              moment timestamptz := clock_timestamp();
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              actor_role := sla.staff_acts_as(ARRAY['supervisor', 'independent_queue_handler']);
              IF actor_role IS NULL THEN
                RAISE EXCEPTION 'only a supervisor splits a case' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF c.state NOT IN ('registered', 'triage') THEN
                RAISE EXCEPTION 'a case is split before it is routed' USING ERRCODE = '55000';
              END IF;
              IF c.identity_mode = 'confidential' THEN
                RAISE EXCEPTION 'a confidential filing is not split' USING ERRCODE = '55000';
              END IF;
              IF reason IS NULL OR char_length(reason) NOT BETWEEN 1 AND 1000 THEN
                RAISE EXCEPTION 'a split gives a reason of 1 to 1000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF coalesce(cardinality(p_categories), 0) NOT BETWEEN 1 AND 9 OR array_position(p_categories, NULL) IS NOT NULL THEN
                RAISE EXCEPTION 'a split names 1 to 9 categories, one per new case' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              FOREACH category IN ARRAY p_categories LOOP
                INSERT INTO cases.cases (
                  reference, notice_tag, channel, filed_by, identity_mode, filer_ref, locale, category_id,
                  description, description_language, incident_date, woreda_id, kebele_id, map_point,
                  is_urgent, sensitivity, created_at, updated_at)
                VALUES (
                  cases.next_reference(moment), cases.new_notice_tag(), c.channel, c.filed_by, c.identity_mode, c.filer_ref,
                  c.locale, category, c.description, c.description_language, c.incident_date, c.woreda_id, c.kebele_id,
                  c.map_point, c.is_urgent, c.sensitivity, moment, moment)
                RETURNING id INTO part;

                INSERT INTO cases.case_exclusions (case_id, staff_id, source)
                SELECT part, x.staff_id, x.source FROM cases.case_exclusions x WHERE x.case_id = c.id;
                INSERT INTO identity.receipt_cases (receipt_id, case_id)
                SELECT rc.receipt_id, part FROM identity.receipt_cases rc WHERE rc.case_id = c.id;
                INSERT INTO messaging.notice_preferences (case_id, channels, discreet)
                SELECT part, n.channels, n.discreet FROM messaging.notice_preferences n WHERE n.case_id = c.id;
                INSERT INTO cases.case_links (case_id, linked_case_id, kind, reason, created_by)
                VALUES (part, c.id, 'split_from', reason, staff);

                PERFORM audit.append('staff', staff, actor_role, 'case.split_from', part, 'cases.cases:' || part::text,
                  jsonb_build_object('from', c.id::text, 'category_id', category::text), p_source_ip);
                parts := parts || part;
              END LOOP;

              PERFORM audit.append('staff', staff, actor_role, 'case.split', c.id, 'cases.cases:' || c.id::text,
                jsonb_build_object('into', to_jsonb(parts::text[])), p_source_ip);
              RETURN parts;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.split_case(uuid, uuid[], text, inet) IS 'A supervisor who sees the case splits off one new case per extra issue, before routing (staff-console-map.md C08; Q122).'",
            'REVOKE EXECUTE ON FUNCTION cases.split_case(uuid, uuid[], text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.split_case(uuid, uuid[], text, inet) TO gms_staff',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION cases.split_case(uuid, uuid[], text, inet)',
            'DROP TRIGGER keep_split_link ON cases.case_links',
            'DROP FUNCTION cases.keep_split_link()',
            'COMMENT ON COLUMN cases.case_links.kind IS NULL',
            'ALTER TABLE cases.case_links DROP CONSTRAINT case_links_kind_check',
            "ALTER TABLE cases.case_links ADD CONSTRAINT case_links_kind_check CHECK (kind IN ('link'))",
        ]);
    }
};
