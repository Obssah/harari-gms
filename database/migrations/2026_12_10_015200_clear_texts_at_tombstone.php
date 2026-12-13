<?php

use App\Database\OwnerMigration;

/*
| Texts that outlived the tombstone (issue #621; data-model.md §9 and
| §11 test 11). Module M3, Lane 1.
|
| tests/Database/RetentionLeavesNoTextTest.php writes a mark into every
| free-text column of a table about a case and runs the deletion job. Six
| tables kept their text after the case became a tombstone:
|
| - cases.case_links: reason and remove_reason
| - cases.case_parties: remove_reason
| - cases.conflict_declarations: reason and clear_reason
| - cases.duplicate_suspicions: reason and clear_reason
| - cases.letters: reissue_reason
| - ai.suggestions: output (a suggestion can quote the citizen's text)
|
| Staff write these reasons, and a reason can name a person. Each table
| gains texts_cleared_at. When a case is tombstoned, its texts are set to
| NULL (an AI output to {}) and texts_cleared_at is stamped; the rows, who
| acted, when, and the codes stay. A link or a duplicate suspicion joins
| two cases, so its texts go when either case is tombstoned. Each guard
| trigger lets that one change through, for a tombstoned case only, once.
*/

return new class extends OwnerMigration
{
    /** The guard functions as they were, for down(). */
    private const OLD_GUARDS = [
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.guard_case_link() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'case links are never deleted' USING ERRCODE = '55000';
          END IF;
          IF (NEW.id, NEW.case_id, NEW.linked_case_id, NEW.kind, NEW.reason, NEW.created_by, NEW.created_at)
               IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.linked_case_id, OLD.kind, OLD.reason, OLD.created_by, OLD.created_at)
             OR OLD.removed_at IS NOT NULL THEN
            RAISE EXCEPTION 'a case link is only removed, once' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.keep_split_link() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          RAISE EXCEPTION 'a split is part of the record: its link is never removed' USING ERRCODE = '55000';
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.guard_case_party() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'case parties are never deleted' USING ERRCODE = '55000';
          END IF;
          IF (NEW.id, NEW.case_id, NEW.office_id, NEW.official_id, NEW.added_by, NEW.added_role, NEW.added_at)
               IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.office_id, OLD.official_id, OLD.added_by, OLD.added_role, OLD.added_at)
             OR OLD.removed_at IS NOT NULL THEN
            RAISE EXCEPTION 'a case party is only removed, once' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.guard_conflict_declaration() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'conflict declarations are never deleted' USING ERRCODE = '55000';
          END IF;
          IF (NEW.id, NEW.case_id, NEW.official_id, NEW.staff_id, NEW.reason, NEW.declared_at)
               IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.official_id, OLD.staff_id, OLD.reason, OLD.declared_at)
             OR OLD.cleared_at IS NOT NULL THEN
            RAISE EXCEPTION 'a conflict declaration is only cleared, once' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.guard_duplicate_suspicion() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'duplicate suspicions are never deleted' USING ERRCODE = '55000';
          END IF;
          IF (NEW.id, NEW.case_id, NEW.original_case_id, NEW.reason, NEW.marked_by, NEW.marked_role, NEW.marked_at)
               IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.original_case_id, OLD.reason, OLD.marked_by, OLD.marked_role, OLD.marked_at)
             OR OLD.cleared_at IS NOT NULL THEN
            RAISE EXCEPTION 'a duplicate suspicion is only cleared, once' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION cases.guard_letters() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'letters are kept' USING ERRCODE = '55000';
          END IF;
          IF (to_jsonb(NEW) - 'status' - 'claimed_at' - 'locale' - 'content' - 'content_sha256' - 'verify_code' - 'issued_at' - 'content_cleared_at')
             IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'claimed_at' - 'locale' - 'content' - 'content_sha256' - 'verify_code' - 'issued_at' - 'content_cleared_at') THEN
            RAISE EXCEPTION 'what a letter is for never changes' USING ERRCODE = '55000';
          END IF;
          -- An issued letter changes only when its content is cleared at the tombstone.
          IF OLD.status = 'issued' AND NOT (
               OLD.content IS NOT NULL AND NEW.content IS NULL AND NEW.content_cleared_at IS NOT NULL
               AND (to_jsonb(NEW) - 'content' - 'content_cleared_at') = (to_jsonb(OLD) - 'content' - 'content_cleared_at')
               AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = OLD.case_id AND c.tombstoned_at IS NOT NULL)) THEN
            RAISE EXCEPTION 'an issued letter is never changed' USING ERRCODE = '55000';
          END IF;
          IF OLD.status = 'cancelled' THEN
            RAISE EXCEPTION 'a cancelled letter stays cancelled' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
        <<<'SQL'
        CREATE OR REPLACE FUNCTION ai.guard_suggestion() RETURNS trigger
        LANGUAGE plpgsql
        SET search_path = pg_catalog, pg_temp
        AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'suggestions are never deleted' USING ERRCODE = '55000';
          END IF;
          IF OLD.decision IS NOT NULL
             OR (NEW.id, NEW.case_id, NEW.capability, NEW.locale, NEW.model, NEW.model_version, NEW.input_hash, NEW.output, NEW.created_at)
                IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.capability, OLD.locale, OLD.model, OLD.model_version, OLD.input_hash, OLD.output, OLD.created_at) THEN
            RAISE EXCEPTION 'a suggestion is only decided, and only once' USING ERRCODE = '55000';
          END IF;
          RETURN NEW;
        END
        $$
        SQL,
    ];

    public function up(): void
    {
        $this->asOwner();

        // True when this row change only clears its texts, and a case it
        // belongs to is a tombstone: the one change each guard lets through.
        $cleared = static fn (string $texts, string $cases): string => <<<SQL
            OLD.texts_cleared_at IS NULL AND NEW.texts_cleared_at IS NOT NULL
               AND (to_jsonb(NEW) - {$texts} - 'texts_cleared_at') = (to_jsonb(OLD) - {$texts} - 'texts_cleared_at')
               AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id IN ({$cases}) AND c.tombstoned_at IS NOT NULL)
            SQL;

        $this->run([
            // Each table can say its texts were cleared, and then hold none.
            <<<'SQL'
            ALTER TABLE cases.case_links
                ADD COLUMN texts_cleared_at timestamptz,
                ALTER COLUMN reason DROP NOT NULL,
                ADD CONSTRAINT case_links_texts_cleared CHECK (
                    texts_cleared_at IS NULL AND reason IS NOT NULL
                    OR texts_cleared_at IS NOT NULL AND reason IS NULL AND remove_reason IS NULL),
                DROP CONSTRAINT case_links_removed,
                ADD CONSTRAINT case_links_removed CHECK (
                    (removed_by IS NULL) = (removed_at IS NULL)
                    AND ((removed_at IS NULL) = (remove_reason IS NULL) OR texts_cleared_at IS NOT NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE cases.case_parties
                ADD COLUMN texts_cleared_at timestamptz,
                ADD CONSTRAINT case_parties_texts_cleared CHECK (texts_cleared_at IS NULL OR remove_reason IS NULL),
                DROP CONSTRAINT case_parties_removed,
                ADD CONSTRAINT case_parties_removed CHECK (
                    (removed_by IS NULL) = (removed_at IS NULL)
                    AND ((removed_at IS NULL) = (remove_reason IS NULL) OR texts_cleared_at IS NOT NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE cases.conflict_declarations
                ADD COLUMN texts_cleared_at timestamptz,
                ALTER COLUMN reason DROP NOT NULL,
                ADD CONSTRAINT conflict_declarations_texts_cleared CHECK (
                    texts_cleared_at IS NULL AND reason IS NOT NULL
                    OR texts_cleared_at IS NOT NULL AND reason IS NULL AND clear_reason IS NULL),
                DROP CONSTRAINT conflict_declarations_cleared,
                ADD CONSTRAINT conflict_declarations_cleared CHECK (
                    (cleared_by IS NULL) = (cleared_at IS NULL)
                    AND ((cleared_at IS NULL) = (clear_reason IS NULL) OR texts_cleared_at IS NOT NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE cases.duplicate_suspicions
                ADD COLUMN texts_cleared_at timestamptz,
                ALTER COLUMN reason DROP NOT NULL,
                ADD CONSTRAINT duplicate_suspicions_texts_cleared CHECK (
                    texts_cleared_at IS NULL AND reason IS NOT NULL
                    OR texts_cleared_at IS NOT NULL AND reason IS NULL AND clear_reason IS NULL),
                DROP CONSTRAINT duplicate_suspicions_cleared,
                ADD CONSTRAINT duplicate_suspicions_cleared CHECK (
                    (cleared_by IS NULL) = (cleared_at IS NULL)
                    AND (cleared_at IS NULL) = (cleared_role IS NULL)
                    AND ((cleared_at IS NULL) = (clear_reason IS NULL) OR texts_cleared_at IS NOT NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE cases.letters
                ADD COLUMN texts_cleared_at timestamptz,
                ADD CONSTRAINT letters_texts_cleared CHECK (texts_cleared_at IS NULL OR reissue_reason IS NULL),
                DROP CONSTRAINT letters_reissue,
                ADD CONSTRAINT letters_reissue CHECK (
                    (reissue_of IS NULL) = (requested_by IS NULL)
                    AND ((reissue_of IS NULL) = (reissue_reason IS NULL) OR texts_cleared_at IS NOT NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE ai.suggestions
                ADD COLUMN texts_cleared_at timestamptz,
                ADD CONSTRAINT suggestions_texts_cleared CHECK (texts_cleared_at IS NULL OR output = '{}'::jsonb)
            SQL,
            "COMMENT ON COLUMN cases.case_links.texts_cleared_at IS 'When the reasons were cleared, because either case was tombstoned (#621).'",
            "COMMENT ON COLUMN cases.case_parties.texts_cleared_at IS 'When the removal reason was cleared at the tombstone (#621).'",
            "COMMENT ON COLUMN cases.conflict_declarations.texts_cleared_at IS 'When the reasons were cleared at the case''s tombstone (#621).'",
            "COMMENT ON COLUMN cases.duplicate_suspicions.texts_cleared_at IS 'When the reasons were cleared, because either case was tombstoned (#621).'",
            "COMMENT ON COLUMN cases.letters.texts_cleared_at IS 'When the reissue reason was cleared at the tombstone (#621).'",
            "COMMENT ON COLUMN ai.suggestions.texts_cleared_at IS 'When the output was emptied at the tombstone: a suggestion can quote the citizen (#621).'",

            // The guards let the clearing through, and nothing after it.
            <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_case_link() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'case links are never deleted' USING ERRCODE = '55000';
              END IF;
              IF {$cleared("'reason' - 'remove_reason'", 'OLD.case_id, OLD.linked_case_id')} THEN
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.linked_case_id, NEW.kind, NEW.reason, NEW.created_by, NEW.created_at, NEW.texts_cleared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.linked_case_id, OLD.kind, OLD.reason, OLD.created_by, OLD.created_at, OLD.texts_cleared_at)
                 OR OLD.removed_at IS NOT NULL OR OLD.texts_cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a case link is only removed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,
            // A split's link is still never removed; its reason goes at the tombstone.
            <<<'SQL'
            CREATE OR REPLACE FUNCTION cases.keep_split_link() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.removed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a split is part of the record: its link is never removed' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_case_party() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'case parties are never deleted' USING ERRCODE = '55000';
              END IF;
              -- is_unknown_official is generated, so it is still NULL in NEW here.
              IF {$cleared("'remove_reason' - 'is_unknown_official'", 'OLD.case_id')} THEN
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.office_id, NEW.official_id, NEW.added_by, NEW.added_role, NEW.added_at, NEW.texts_cleared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.office_id, OLD.official_id, OLD.added_by, OLD.added_role, OLD.added_at, OLD.texts_cleared_at)
                 OR OLD.removed_at IS NOT NULL OR OLD.texts_cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a case party is only removed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,
            <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_conflict_declaration() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'conflict declarations are never deleted' USING ERRCODE = '55000';
              END IF;
              IF {$cleared("'reason' - 'clear_reason'", 'OLD.case_id')} THEN
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.official_id, NEW.staff_id, NEW.reason, NEW.declared_at, NEW.texts_cleared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.official_id, OLD.staff_id, OLD.reason, OLD.declared_at, OLD.texts_cleared_at)
                 OR OLD.cleared_at IS NOT NULL OR OLD.texts_cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a conflict declaration is only cleared, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,
            <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_duplicate_suspicion() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'duplicate suspicions are never deleted' USING ERRCODE = '55000';
              END IF;
              IF {$cleared("'reason' - 'clear_reason'", 'OLD.case_id, OLD.original_case_id')} THEN
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.original_case_id, NEW.reason, NEW.marked_by, NEW.marked_role, NEW.marked_at, NEW.texts_cleared_at)
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.original_case_id, OLD.reason, OLD.marked_by, OLD.marked_role, OLD.marked_at, OLD.texts_cleared_at)
                 OR OLD.cleared_at IS NOT NULL OR OLD.texts_cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a duplicate suspicion is only cleared, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,
            <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_letters() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'letters are kept' USING ERRCODE = '55000';
              END IF;
              IF {$cleared("'reissue_reason'", 'OLD.case_id')} THEN
                RETURN NEW;
              END IF;
              IF (to_jsonb(NEW) - 'status' - 'claimed_at' - 'locale' - 'content' - 'content_sha256' - 'verify_code' - 'issued_at' - 'content_cleared_at')
                 IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'claimed_at' - 'locale' - 'content' - 'content_sha256' - 'verify_code' - 'issued_at' - 'content_cleared_at') THEN
                RAISE EXCEPTION 'what a letter is for never changes' USING ERRCODE = '55000';
              END IF;
              -- An issued letter changes only when its content is cleared at the tombstone.
              IF OLD.status = 'issued' AND NOT (
                   OLD.content IS NOT NULL AND NEW.content IS NULL AND NEW.content_cleared_at IS NOT NULL
                   AND (to_jsonb(NEW) - 'content' - 'content_cleared_at') = (to_jsonb(OLD) - 'content' - 'content_cleared_at')
                   AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = OLD.case_id AND c.tombstoned_at IS NOT NULL)) THEN
                RAISE EXCEPTION 'an issued letter is never changed' USING ERRCODE = '55000';
              END IF;
              IF OLD.status = 'cancelled' THEN
                RAISE EXCEPTION 'a cancelled letter stays cancelled' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,
            <<<SQL
            CREATE OR REPLACE FUNCTION ai.guard_suggestion() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'suggestions are never deleted' USING ERRCODE = '55000';
              END IF;
              IF {$cleared("'output'", 'OLD.case_id')} THEN
                RETURN NEW;
              END IF;
              -- Once cleared, it can still be counted as ignored; nothing else changes.
              IF OLD.decision IS NOT NULL
                 OR (NEW.id, NEW.case_id, NEW.capability, NEW.locale, NEW.model, NEW.model_version, NEW.input_hash, NEW.output, NEW.created_at, NEW.texts_cleared_at)
                    IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.capability, OLD.locale, OLD.model, OLD.model_version, OLD.input_hash, OLD.output, OLD.created_at, OLD.texts_cleared_at) THEN
                RAISE EXCEPTION 'a suggestion is only decided, and only once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL,

            // At the tombstone, the texts go.
            <<<'SQL'
            CREATE FUNCTION cases.texts_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              now_at timestamptz := clock_timestamp();
            BEGIN
              UPDATE cases.case_links SET reason = NULL, remove_reason = NULL, texts_cleared_at = now_at
              WHERE (case_id = NEW.id OR linked_case_id = NEW.id) AND texts_cleared_at IS NULL;
              UPDATE cases.case_parties SET remove_reason = NULL, texts_cleared_at = now_at
              WHERE case_id = NEW.id AND remove_reason IS NOT NULL;
              UPDATE cases.conflict_declarations SET reason = NULL, clear_reason = NULL, texts_cleared_at = now_at
              WHERE case_id = NEW.id AND texts_cleared_at IS NULL;
              UPDATE cases.duplicate_suspicions SET reason = NULL, clear_reason = NULL, texts_cleared_at = now_at
              WHERE (case_id = NEW.id OR original_case_id = NEW.id) AND texts_cleared_at IS NULL;
              UPDATE cases.letters SET reissue_reason = NULL, texts_cleared_at = now_at
              WHERE case_id = NEW.id AND reissue_reason IS NOT NULL;
              UPDATE ai.suggestions SET output = '{}'::jsonb, texts_cleared_at = now_at
              WHERE case_id = NEW.id AND texts_cleared_at IS NULL;
              RETURN NULL;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.texts_tombstoned() IS 'At the tombstone: the reasons staff wrote about links, parties, conflicts, duplicates and letter reissues, and the AI outputs (#621).'",
            'REVOKE EXECUTE ON FUNCTION cases.texts_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER texts_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.texts_tombstoned()
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP TRIGGER texts_tombstone ON cases.cases',
            'DROP FUNCTION cases.texts_tombstoned()',
            ...self::OLD_GUARDS,
            'ALTER TABLE ai.suggestions DROP CONSTRAINT suggestions_texts_cleared, DROP COLUMN texts_cleared_at',
            <<<'SQL'
            ALTER TABLE cases.letters
                DROP CONSTRAINT letters_reissue,
                ADD CONSTRAINT letters_reissue CHECK ((reissue_of IS NULL) = (reissue_reason IS NULL) AND (reissue_of IS NULL) = (requested_by IS NULL)),
                DROP CONSTRAINT letters_texts_cleared,
                DROP COLUMN texts_cleared_at
            SQL,
            <<<'SQL'
            ALTER TABLE cases.duplicate_suspicions
                DROP CONSTRAINT duplicate_suspicions_cleared,
                ADD CONSTRAINT duplicate_suspicions_cleared CHECK (
                  (cleared_by IS NULL) = (cleared_at IS NULL) AND (cleared_at IS NULL) = (clear_reason IS NULL) AND (cleared_at IS NULL) = (cleared_role IS NULL)),
                DROP CONSTRAINT duplicate_suspicions_texts_cleared,
                ALTER COLUMN reason SET NOT NULL,
                DROP COLUMN texts_cleared_at
            SQL,
            <<<'SQL'
            ALTER TABLE cases.conflict_declarations
                DROP CONSTRAINT conflict_declarations_cleared,
                ADD CONSTRAINT conflict_declarations_cleared CHECK ((cleared_by IS NULL) = (cleared_at IS NULL) AND (cleared_at IS NULL) = (clear_reason IS NULL)),
                DROP CONSTRAINT conflict_declarations_texts_cleared,
                ALTER COLUMN reason SET NOT NULL,
                DROP COLUMN texts_cleared_at
            SQL,
            <<<'SQL'
            ALTER TABLE cases.case_parties
                DROP CONSTRAINT case_parties_removed,
                ADD CONSTRAINT case_parties_removed CHECK ((removed_by IS NULL) = (removed_at IS NULL) AND (removed_at IS NULL) = (remove_reason IS NULL)),
                DROP CONSTRAINT case_parties_texts_cleared,
                DROP COLUMN texts_cleared_at
            SQL,
            <<<'SQL'
            ALTER TABLE cases.case_links
                DROP CONSTRAINT case_links_removed,
                ADD CONSTRAINT case_links_removed CHECK ((removed_by IS NULL) = (removed_at IS NULL) AND (removed_at IS NULL) = (remove_reason IS NULL)),
                DROP CONSTRAINT case_links_texts_cleared,
                ALTER COLUMN reason SET NOT NULL,
                DROP COLUMN texts_cleared_at
            SQL,
        ]);
    }
};
