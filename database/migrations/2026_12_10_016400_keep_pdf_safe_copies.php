<?php

use App\Database\OwnerMigration;

/*
| PDFs get a safe copy without their metadata (issue #705; threat model
| TM-6.2 and §10 item 2; ADR-0011 step 4; Q194, Q197).
|
| - evidence.evidence_items.safe_mime_type took images, DOCX and XLSX;
|   it now also takes application/pdf, which QpdfMetadataStripper writes
|   in the same type as the original.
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
            "ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('image/jpeg', 'image/png', 'image/webp', ".self::OFFICE.", 'application/pdf'))",
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded, the DOCX or XLSX emptied of its properties and authors, or the PDF without its metadata and comment authors (TM-6.2). Staff view only this copy.'",
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_safe_mime_type_check',
            "ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('image/jpeg', 'image/png', 'image/webp', ".self::OFFICE.'))',
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded, or the DOCX or XLSX emptied of its properties and authors (TM-6.2). Staff view only this copy.'",
        ]);
    }
};
