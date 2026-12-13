<?php

use App\Database\OwnerMigration;

/*
| A merged case and its primary share their exclusions (issue #725;
| domain-model.md §3.3 and §5; threat model TM-5.3; Q188, Q202).
|
| - A merge (T21) says two cases are one matter. Until now each kept only
|   its own exclusions, so an official named on the primary could still
|   open the merged case, which tells the same story, and follow its
|   "Merged into" link to the primary's id.
| - cases.case_descent gains both edges of every current merge: the merged
|   case comes from its primary, and the primary from the merged case.
|   cases.expected_exclusions follows the edges up, so each case of a
|   merge now holds the other's reported officials, line managers and
|   declarations as well as its own. The recursive walks already stop on
|   a cycle (UNION), and a case never merges into one that has cases
|   merged into it (Q121), so a merge is one step.
| - cases.merge_shares_exclusions: when primary_case_id changes, the case
|   and both primaries (old and new) are synced at once. A reopened case
|   (T22 clears primary_case_id) goes back to its own exclusions, and the
|   primary to its own: the cases are separate again.
| - The nightly re-check (cases.check_exclusions) derives the same rows,
|   so it repairs nothing after a merge.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE VIEW cases.case_descent (child_id, parent_id) AS
              SELECT l.case_id, l.linked_case_id FROM cases.case_links l WHERE l.kind = 'split_from'
              UNION ALL
              SELECT r.follow_up_case_id, r.case_id FROM cases.retaliation_checkins r WHERE r.follow_up_case_id IS NOT NULL
              UNION ALL
              SELECT c.id, c.primary_case_id FROM cases.cases c WHERE c.primary_case_id IS NOT NULL
              UNION ALL
              SELECT c.primary_case_id, c.id FROM cases.cases c WHERE c.primary_case_id IS NOT NULL
            SQL,
            "COMMENT ON VIEW cases.case_descent IS 'A case (child) whose exclusions follow another (parent): a split part, a retaliation follow-up (Q188), and both cases of a current merge, each the other''s child (Q202).'",

            <<<'SQL'
            CREATE FUNCTION cases.merge_shares_exclusions() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM cases.refresh_exclusions(NEW.id);
              IF OLD.primary_case_id IS NOT NULL THEN
                PERFORM cases.refresh_exclusions(OLD.primary_case_id);
              END IF;
              IF NEW.primary_case_id IS NOT NULL THEN
                PERFORM cases.refresh_exclusions(NEW.primary_case_id);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.merge_shares_exclusions() IS 'When a case is merged or reopened, syncs its exclusions and those of the primaries before and after (Q202).'",
            'REVOKE EXECUTE ON FUNCTION cases.merge_shares_exclusions() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER merge_shares_exclusions AFTER UPDATE OF primary_case_id ON cases.cases
            FOR EACH ROW WHEN (OLD.primary_case_id IS DISTINCT FROM NEW.primary_case_id) EXECUTE FUNCTION cases.merge_shares_exclusions()
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER merge_shares_exclusions ON cases.cases',
            'DROP FUNCTION cases.merge_shares_exclusions()',
            <<<'SQL'
            CREATE OR REPLACE VIEW cases.case_descent (child_id, parent_id) AS
              SELECT l.case_id, l.linked_case_id FROM cases.case_links l WHERE l.kind = 'split_from'
              UNION ALL
              SELECT r.follow_up_case_id, r.case_id FROM cases.retaliation_checkins r WHERE r.follow_up_case_id IS NOT NULL
            SQL,
            "COMMENT ON VIEW cases.case_descent IS 'A case (child) made from another (parent): a split part, or a retaliation follow-up. Its exclusions follow the parent (Q188).'",
        ]);
    }
};
