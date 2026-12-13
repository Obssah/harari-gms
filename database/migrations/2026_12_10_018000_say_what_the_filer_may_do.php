<?php

use App\Database\OwnerMigration;

/*
| What the filer may do with their case now (screens A17, A21, A22; issue
| #850; Q240), so the citizen site offers only the choices the case takes:
|
| - citizen.case_choices(case, proof): with the case's proof, whether the
|   filer may withdraw it (T19, from any state but closed), rate the
|   decision (a decided case, not yet rated, within its rating window) and
|   appeal (T14 after a Poor rating within the rating window, or T16 after
|   a redirected or not-accepted closure within the appeal window; one
|   appeal per case), the score already given, and when the rating and
|   appeal windows end. It reads only; citizen.withdraw, citizen.rate and
|   citizen.lodge_appeal keep every rule, and this function only mirrors
|   them so a choice that would be refused is not offered.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.case_choices(p_case_id uuid, p_proof text)
            RETURNS TABLE (can_withdraw boolean, can_rate boolean, score smallint, can_appeal boolean, rate_until timestamptz, appeal_until timestamptz)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              given smallint;
              rating_ends timestamptz;
              appeal_ends timestamptz;
              moment timestamptz := clock_timestamp();
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              SELECT r.score INTO given FROM cases.ratings r WHERE r.case_id = p_case_id;

              IF c.state = 'resolved' THEN
                rating_ends := c.state_changed_at + cases.rating_window(c);
              ELSIF c.state = 'closed' AND c.closure_reason IN ('redirected', 'not_accepted') THEN
                appeal_ends := c.closed_at + cases.appeal_window(c);
              END IF;

              RETURN QUERY SELECT
                EXISTS (SELECT 1 FROM cases.transition_rules t WHERE t.action = 'withdraw_case' AND t.from_state = c.state),
                c.state = 'resolved' AND given IS NULL AND moment <= rating_ends,
                given,
                c.appeal_count < 1
                  AND EXISTS (SELECT 1 FROM cases.transition_rules t WHERE t.action = 'lodge_appeal' AND t.from_state = c.state)
                  AND CASE
                        WHEN c.state = 'resolved' THEN given IS NOT NULL AND given <= cases.poor_score() AND moment <= rating_ends
                        WHEN c.state = 'closed' THEN appeal_ends IS NOT NULL AND moment <= appeal_ends
                        ELSE false
                      END,
                CASE WHEN c.state = 'resolved' AND moment <= rating_ends THEN rating_ends END,
                CASE WHEN c.state = 'resolved' AND given <= cases.poor_score() AND moment <= rating_ends THEN rating_ends
                     WHEN moment <= appeal_ends THEN appeal_ends END;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_choices(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_choices(uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.case_choices(uuid, text)',
        ]);
    }
};
