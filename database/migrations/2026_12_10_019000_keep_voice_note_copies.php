<?php

use App\Database\OwnerMigration;

/*
| Voice notes part a (issue #968; ADR-0038 points 3 and 4; Q283).
|
| - evidence.evidence_items.mime_type also takes audio/webm: audio-only
|   WebM with Opus, as browsers record it (EvidenceType checks the bytes).
| - safe_mime_type also takes audio/ogg: the cleaned Ogg/Opus copy the
|   worker makes of a sound file with FFmpeg.
| - evidence.scan_input also returns the item's kind, so the worker can
|   refuse a voice note that is not sound or plays for more than 5
|   minutes. Only gms_worker runs it, as before.
*/

return new class extends OwnerMigration
{
    private const OFFICE = "'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'";

    private const TYPES = "'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'video/mp4', ".self::OFFICE;

    private const SAFE_TYPES = "'image/jpeg', 'image/png', 'image/webp', ".self::OFFICE.", 'application/pdf'";

    public function up(): void
    {
        $this->asOwner();

        $this->run([
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_mime_type_check',
            'ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_mime_type_check CHECK (mime_type IN ('.self::TYPES.", 'audio/webm'))",
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_safe_mime_type_check',
            'ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('.self::SAFE_TYPES.", 'audio/ogg'))",
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded, the DOCX or XLSX emptied of its properties and authors, or the PDF without its metadata and comment authors (TM-6.2); ADR-0038: the sound re-encoded to Ogg/Opus without metadata. Staff view only this copy.'",

            'DROP FUNCTION evidence.scan_input(uuid)',
            self::scanInput(true),
            'REVOKE ALL ON FUNCTION evidence.scan_input(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION evidence.scan_input(uuid) TO gms_worker',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION evidence.scan_input(uuid)',
            self::scanInput(false),
            'REVOKE ALL ON FUNCTION evidence.scan_input(uuid) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION evidence.scan_input(uuid) TO gms_worker',

            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_safe_mime_type_check',
            'ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_safe_mime_type_check CHECK (safe_mime_type IN ('.self::SAFE_TYPES.'))',
            'ALTER TABLE evidence.evidence_items DROP CONSTRAINT evidence_items_mime_type_check',
            'ALTER TABLE evidence.evidence_items ADD CONSTRAINT evidence_items_mime_type_check CHECK (mime_type IN ('.self::TYPES.'))',
            "COMMENT ON COLUMN evidence.evidence_items.safe_object_key IS 'ADR-0011 step 4: the image re-encoded, the DOCX or XLSX emptied of its properties and authors, or the PDF without its metadata and comment authors (TM-6.2). Staff view only this copy.'",
        ]);
    }

    /** What the worker needs to scan a pending item; with its kind from issue #968 on. */
    private static function scanInput(bool $withKind): string
    {
        $returns = $withKind ? ', kind text' : '';
        $select = $withKind ? ', e.kind' : '';

        return <<<SQL
            CREATE FUNCTION evidence.scan_input(p_evidence_id uuid)
            RETURNS TABLE (object_key text, wrapped_dek text, mime_type text, sha256 bytea{$returns})
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              e evidence.evidence_items;
            BEGIN
              SELECT * INTO e FROM evidence.evidence_items WHERE id = p_evidence_id;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such evidence' USING ERRCODE = 'no_data_found';
              END IF;
              IF e.scan_status <> 'pending' THEN
                RAISE EXCEPTION 'this item was already scanned' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              RETURN QUERY SELECT e.object_key, e.wrapped_dek, e.mime_type, e.sha256{$select};
            END
            \$\$
            SQL;
    }
};
