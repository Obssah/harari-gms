<?php

use App\Database\OwnerMigration;

/*
| A duplicate hint never names the other case (issue #721; threat model
| TM-7.3; Q177, Q200).
|
| - ai.suggestions is readable by staff who see the suggestion's case.
|   A 'duplicate' output that named the other case (its reference or id)
|   would tell someone excluded from that case that it exists, which RLS
|   on cases cannot stop, because the row belongs to the case they see.
| - So a 'duplicate' output holds at most a numeric score. The officer
|   finds the other case by search, under the cases' own RLS, and marks
|   it as a suspected duplicate (cases.duplicate_suspicions), which only
|   staff who see both cases read.
| - No model runs yet (ADR-0012), so no stored row breaks the check.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            "ALTER TABLE ai.suggestions ADD CONSTRAINT suggestions_duplicate_output_check CHECK (capability <> 'duplicate' OR ((output - 'score') = '{}'::jsonb AND (output->'score' IS NULL OR jsonb_typeof(output->'score') = 'number')))",
            "COMMENT ON CONSTRAINT suggestions_duplicate_output_check ON ai.suggestions IS 'TM-7.3: a duplicate hint holds at most a numeric score and never names the other case; staff find it by search.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE ai.suggestions DROP CONSTRAINT suggestions_duplicate_output_check',
        ]);
    }
};
