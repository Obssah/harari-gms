<?php

use App\Database\OwnerMigration;

/*
| DOCX and XLSX files get a safe copy without their document properties
| (issue #697; threat model TM-6.2; ADR-0011 step 4; Q194).
|
| - evidence.evidence_items.safe_mime_type took images only; it now also
|   takes the two Office types, which OfficeMetadataStripper writes in
|   the same type as the original.
| - Nothing else changes: record_scan already keeps whichever safe copy
|   the worker gives it, and a view opens the safe copy.
*/

return new class extends OwnerMigration
{
    private const OFFICE = "'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'";

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_safe_mime_type_check',
            "ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('image/jpeg', 'image/png', 'image/webp', ".self::OFFICE.'))',
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded, or the DOCX or XLSX emptied of its properties and authors (TM-6.2). Staff view only this copy.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_safe_mime_type_check',
            "ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('image/jpeg', 'image/png', 'image/webp'))",
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded without metadata. Staff view only this copy.'",
        ]);
    }
};
