<?php

use App\Database\OwnerMigration;

/*
| The citizen's own actions on a case (domain-model.md §1.3 T14, T15, T16,
| T19; data-model.md §3.1 and §5.3; issue #68).
|
| Each citizen.* function needs a proof for the case (identity.check_proof)
| and changes state only through cases.apply_transition, which writes the
| audit event.
|
| - citizen.withdraw: T19, from any open state.
| - citizen.rate: one rating per case, while it is resolved and within the
|   rating window. A score above "Poor" closes the case at once (T15, as
|   the system). "Poor" or lower (score <= 2, Q44) unlocks one appeal.
| - citizen.lodge_appeal: T14 after a Poor rating, or T16 after a
|   redirected or not-accepted closure within the appeal window.
| - The windows (A28; Q10) are checked here from state_changed_at. The SLA
|   module (#17, Lane 2) will extend them over a declared shutdown.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.ratings (
                case_id uuid PRIMARY KEY REFERENCES cases.cases (id),
                score smallint NOT NULL CHECK (score BETWEEN 1 AND 5),
                comment text CHECK (char_length(comment) BETWEEN 1 AND 2000),
                comment_language text CHECK (comment_language IN ('har', 'om', 'am', 'en', 'und')),
                rated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ratings_comment_has_language CHECK ((comment IS NULL) = (comment_language IS NULL))
            )
            SQL,

            <<<'SQL'
            CREATE TABLE cases.appeals (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL UNIQUE REFERENCES cases.cases (id),
                lodged_at timestamptz NOT NULL DEFAULT now(),
                grounds_code text NOT NULL CHECK (grounds_code IN ('not_carried_out', 'unfair', 'facts_ignored', 'wrongly_closed')),
                grounds text CHECK (char_length(grounds) BETWEEN 1 AND 5000),
                grounds_language text CHECK (grounds_language IN ('har', 'om', 'am', 'en', 'und')),
                appellate_officer_id uuid REFERENCES access.staff_users (id),
                decision text CHECK (decision IN ('upheld', 'dismissed')),
                decision_reasons text,
                decided_at timestamptz,
                CONSTRAINT appeals_grounds_have_language CHECK ((grounds IS NULL) = (grounds_language IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.appeals IS 'One appeal per case (unique case_id). The decision columns are filled by the appeal review screen.'",

            'ALTER TABLE cases.ratings ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.ratings FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON cases.ratings FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = ratings.case_id))',
            'GRANT SELECT ON cases.ratings TO gms_staff',
            'ALTER TABLE cases.appeals ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.appeals FORCE ROW LEVEL SECURITY',
            'CREATE POLICY staff_read ON cases.appeals FOR SELECT TO gms_staff USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = appeals.case_id))',
            'GRANT SELECT ON cases.appeals TO gms_staff',

            "CREATE FUNCTION cases.rating_window() RETURNS interval LANGUAGE sql IMMUTABLE AS \$\$ SELECT interval '14 days' \$\$",
            "COMMENT ON FUNCTION cases.rating_window() IS 'A28 (sla-escalation.md §1): from resolved.'",
            "CREATE FUNCTION cases.appeal_window() RETURNS interval LANGUAGE sql IMMUTABLE AS \$\$ SELECT interval '30 days' \$\$",
            "COMMENT ON FUNCTION cases.appeal_window() IS 'A09, Q10 (sla-escalation.md §1): from a redirected or not-accepted closure.'",
            'CREATE FUNCTION cases.poor_score() RETURNS smallint LANGUAGE sql IMMUTABLE AS $$ SELECT 2::smallint $$',
            "COMMENT ON FUNCTION cases.poor_score() IS 'Q44: a score at or below this (Poor, Very poor) unlocks one appeal.'",

            // Raises no_data_found unless the proof opens the case.
            <<<'SQL'
            CREATE FUNCTION citizen.require_proof(p_case_id uuid, p_proof text) RETURNS void
            LANGUAGE plpgsql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION citizen.withdraw(p_case_id uuid, p_proof text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              PERFORM cases.apply_transition(p_case_id, 'withdraw_case', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
            END
            $$
            SQL,

            <<<'SQL'
            CREATE FUNCTION citizen.rate(p_case_id uuid, p_proof text, p_score smallint, p_comment text, p_comment_language text)
            RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state <> 'resolved' THEN
                RAISE EXCEPTION 'only a decided case can be rated' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;
              IF clock_timestamp() > c.state_changed_at + cases.rating_window() THEN
                RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO cases.ratings (case_id, score, comment, comment_language)
              VALUES (p_case_id, p_score, nullif(p_comment, ''), CASE WHEN nullif(p_comment, '') IS NOT NULL THEN p_comment_language END);

              PERFORM audit.append('citizen', NULL, NULL, 'case.rated', p_case_id, 'cases.ratings:' || p_case_id::text,
                jsonb_build_object('score', p_score), NULL);

              IF p_score > cases.poor_score() THEN
                PERFORM cases.apply_transition(p_case_id, 'close_after_rating', 'system', NULL, NULL, NULL, NULL, NULL, NULL, NULL);
                RETURN false;
              END IF;

              RETURN true;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.rate(uuid, text, smallint, text, text) IS 'Returns true when the rating unlocks an appeal (Q44).'",

            <<<'SQL'
            CREATE FUNCTION citizen.lodge_appeal(p_case_id uuid, p_proof text, p_grounds_code text, p_grounds text, p_grounds_language text)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              score smallint;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;

              IF c.state = 'resolved' THEN
                SELECT r.score INTO score FROM cases.ratings r WHERE r.case_id = p_case_id;
                IF score IS NULL OR score > cases.poor_score() THEN
                  RAISE EXCEPTION 'an appeal after a decision needs a Poor rating first' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
                IF clock_timestamp() > c.state_changed_at + cases.rating_window() THEN
                  RAISE EXCEPTION 'the rating window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
                END IF;
              ELSIF c.state = 'closed' AND clock_timestamp() > c.closed_at + cases.appeal_window() THEN
                RAISE EXCEPTION 'the appeal window has ended' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- The transition checks the state, the closure reason and one appeal.
              PERFORM cases.apply_transition(p_case_id, 'lodge_appeal', 'citizen', NULL, NULL, NULL, NULL, NULL, NULL, NULL);

              INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language)
              VALUES (p_case_id, p_grounds_code, nullif(p_grounds, ''),
                CASE WHEN nullif(p_grounds, '') IS NOT NULL THEN p_grounds_language END);
            END
            $$
            SQL,

            'GRANT EXECUTE ON FUNCTION citizen.withdraw(uuid, text) TO gms_citizen',
            'GRANT EXECUTE ON FUNCTION citizen.rate(uuid, text, smallint, text, text) TO gms_citizen',
            'GRANT EXECUTE ON FUNCTION citizen.lodge_appeal(uuid, text, text, text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.lodge_appeal(uuid, text, text, text, text)',
            'DROP FUNCTION citizen.rate(uuid, text, smallint, text, text)',
            'DROP FUNCTION citizen.withdraw(uuid, text)',
            'DROP FUNCTION citizen.require_proof(uuid, text)',
            'DROP FUNCTION cases.poor_score()',
            'DROP FUNCTION cases.appeal_window()',
            'DROP FUNCTION cases.rating_window()',
            'DROP TABLE cases.appeals',
            'DROP TABLE cases.ratings',
        ]);
    }
};
