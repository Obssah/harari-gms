<?php

use App\Database\OwnerMigration;

/*
| The citizen names the official at filing (screen A09; ADR-0035 part a;
| issue #946; domain-model.md §5; Q35, Q81, Q264). Module M3, Lane 1.
|
| - directory.officials.shown_to_citizens: off by default. Only
|   directory.show_official_to_citizens(official, shown, ip) changes it:
|   an administrator, audited as directory.official_shown. Listing one
|   publishes a name, so it takes a step-up (directory.official_shown)
|   and the official must be active; taking one off the list takes none.
|   A content owner cannot write the column.
| - cases.case_parties: a party is added either by a staff account (as
|   before) or by the filer at T1 (added_by_citizen, added_by NULL,
|   added_role 'citizen'), never both. A filer who does not know the name
|   may leave a hint of up to 300 characters, for an unknown-official
|   party only. The hint is a case text: it is cleared at the tombstone
|   with the case's other texts, and the guard lets only that through.
| - intake.name_filing_party(case, party, actor...): the submission's
|   optional "party", {office_id, official_id?, hint?}, becomes the
|   case's first party, in the same transaction as the case, and the
|   exclusions are worked out before anyone can read it. The office is
|   active; the official is active, listed and holds a position in an
|   active unit of that office. Any other official, listed or not, gets
|   the same "no such official", so filing cannot find unlisted ones.
|   Audited as case.party_added, by the citizen (or the desk's clerk),
|   with no names. At most one party a filing; triage adds more.
| - citizen.register_case, citizen.register_identified_case and
|   intake.register_assisted_case call it after intake.create_case.
*/

return new class extends OwnerMigration
{
    private const UUID = "'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'";

    /** The citizen site's filing, with or without the party (012900 for down()). */
    private static function registerCase(string $party): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION citizen.register_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb DEFAULT NULL)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
              made record;
            BEGIN
              -- An identified filing names its account only through a live sign-in (#378).
              IF p_submission->>'identity_mode' = 'identified' THEN
                RAISE EXCEPTION 'identified filing needs a signed-in account' USING ERRCODE = 'feature_not_supported';
              END IF;
              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['web', 'app', 'sms', 'telegram'], 'citizen', NULL, NULL, NULL);{$party}
              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag,
                identity.make_proof(made.receipt_id, made.case_id, expiry), expiry;
            END
            \$\$
            SQL;
    }

    private static function registerAssistedCase(string $party): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION intake.register_assisted_case(p_submission jsonb, p_lookup_hash text, p_pin_hash text, p_vault jsonb,
                p_office_id uuid, p_free_notice_given boolean, p_source_ip inet)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              staff uuid := access.current_staff_id();
              clerk_role text := sla.staff_acts_as(ARRAY['intake_clerk']);
              made record;
            BEGIN
              IF staff IS NULL OR clerk_role IS NULL THEN
                RAISE EXCEPTION 'only an intake clerk files at a desk' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_office_id IS NULL OR NOT EXISTS (SELECT 1 FROM directory.offices o WHERE o.id = p_office_id) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = staff AND (s.office_id IS NULL OR s.office_id = p_office_id)) THEN
                RAISE EXCEPTION 'this desk is outside your scope' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF p_free_notice_given IS NOT TRUE THEN
                RAISE EXCEPTION 'the citizen is first told that the service is free' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- A desk files for no account (#378).
              IF p_submission->>'identity_mode' = 'identified' THEN
                RAISE EXCEPTION 'identified filing comes with citizen accounts' USING ERRCODE = 'feature_not_supported';
              END IF;
              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash, p_vault,
                ARRAY['assisted', 'paper'], 'staff', staff, clerk_role, p_source_ip);
              INSERT INTO intake.assisted_intakes (case_id, clerk_id, clerk_role, office_id, free_notice_given)
              VALUES (made.case_id, staff, clerk_role, p_office_id, p_free_notice_given);{$party}

              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag;
            END
            \$\$
            SQL;
    }

    private static function registerIdentifiedCase(string $party): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION citizen.register_identified_case(p_session_hash text, p_submission jsonb, p_lookup_hash text, p_pin_hash text)
            RETURNS TABLE (case_id uuid, reference text, notice_tag text, proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              s identity.citizen_sign_ins;
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
              made record;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RAISE EXCEPTION 'sign in first' USING ERRCODE = 'invalid_authorization_specification';
              END IF;
              IF p_submission->>'identity_mode' IS DISTINCT FROM 'identified' THEN
                RAISE EXCEPTION 'a signed-in filing is identified' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT * INTO made FROM intake.create_case(p_submission, p_lookup_hash, p_pin_hash,
                jsonb_build_object('account_id', s.account_id), ARRAY['web', 'app'], 'citizen', NULL, NULL, NULL);{$party}
              RETURN QUERY SELECT made.case_id, made.reference, made.notice_tag,
                identity.make_account_proof(s.account_id, made.case_id, expiry), expiry;
            END
            \$\$
            SQL;
    }

    /** The case parties guard: $hint adds the filer's columns (015200 for down()). */
    private static function guard(bool $hint): string
    {
        $cleared = $hint ? "'remove_reason' - 'official_hint'" : "'remove_reason'";
        $columns = $hint ? ', NEW.added_by_citizen, NEW.official_hint' : '';
        $old = $hint ? ', OLD.added_by_citizen, OLD.official_hint' : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION cases.guard_case_party() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'case parties are never deleted' USING ERRCODE = '55000';
              END IF;
              -- is_unknown_official is generated, so it is still NULL in NEW here.
              IF OLD.texts_cleared_at IS NULL AND NEW.texts_cleared_at IS NOT NULL
                 AND (to_jsonb(NEW) - {$cleared} - 'is_unknown_official' - 'texts_cleared_at') = (to_jsonb(OLD) - {$cleared} - 'is_unknown_official' - 'texts_cleared_at')
                 AND EXISTS (SELECT 1 FROM cases.cases c WHERE c.id IN (OLD.case_id) AND c.tombstoned_at IS NOT NULL) THEN
                RETURN NEW;
              END IF;
              IF (NEW.id, NEW.case_id, NEW.office_id, NEW.official_id, NEW.added_by, NEW.added_role, NEW.added_at, NEW.texts_cleared_at{$columns})
                   IS DISTINCT FROM (OLD.id, OLD.case_id, OLD.office_id, OLD.official_id, OLD.added_by, OLD.added_role, OLD.added_at, OLD.texts_cleared_at{$old})
                 OR OLD.removed_at IS NOT NULL OR OLD.texts_cleared_at IS NOT NULL THEN
                RAISE EXCEPTION 'a case party is only removed, once' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            \$\$
            SQL;
    }

    /** At the tombstone, the texts go: $hint adds the filer's hint (015200 for down()). */
    private static function tombstoned(bool $hint): string
    {
        $parties = $hint
            ? "UPDATE cases.case_parties SET remove_reason = NULL, official_hint = NULL, texts_cleared_at = now_at\n              WHERE case_id = NEW.id AND (remove_reason IS NOT NULL OR official_hint IS NOT NULL);"
            : "UPDATE cases.case_parties SET remove_reason = NULL, texts_cleared_at = now_at\n              WHERE case_id = NEW.id AND remove_reason IS NOT NULL;";

        return <<<SQL
            CREATE OR REPLACE FUNCTION cases.texts_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              now_at timestamptz := clock_timestamp();
            BEGIN
              UPDATE cases.case_links SET reason = NULL, remove_reason = NULL, texts_cleared_at = now_at
              WHERE (case_id = NEW.id OR linked_case_id = NEW.id) AND texts_cleared_at IS NULL;
              {$parties}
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
            \$\$
            SQL;
    }

    public function up(): void
    {
        $this->asOwner();
        $uuid = self::UUID;
        $party = "\n              PERFORM intake.name_filing_party(made.case_id, p_submission->'party', %s);";

        $this->run([
            // Who is listed: off by default; no column grant, so only the function writes it.
            'ALTER TABLE directory.officials ADD COLUMN shown_to_citizens boolean NOT NULL DEFAULT false',
            "COMMENT ON COLUMN directory.officials.shown_to_citizens IS 'Offered to filers by name (A09; ADR-0035; Q264). Set only by directory.show_official_to_citizens (an administrator).'",

            <<<'SQL'
            CREATE FUNCTION directory.show_official_to_citizens(p_official uuid, p_shown boolean, p_source_ip inet) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              o directory.officials;
            BEGIN
              IF actor IS NULL OR NOT directory.staff_acts_as('administrator') THEN
                RAISE EXCEPTION 'only an administrator lists an official for citizens' USING ERRCODE = '42501';
              END IF;
              IF p_shown IS NULL THEN
                RAISE EXCEPTION 'say whether the official is listed' USING ERRCODE = '22023';
              END IF;
              SELECT * INTO o FROM directory.officials WHERE id = p_official FOR UPDATE;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'no such official' USING ERRCODE = 'P0002';
              END IF;
              IF o.shown_to_citizens = p_shown THEN
                RETURN false;
              END IF;
              -- Listing publishes a name: a step-up. Taking it off the list never waits for one.
              IF p_shown THEN
                IF NOT o.active THEN
                  RAISE EXCEPTION 'only an active official is listed' USING ERRCODE = '22023';
                END IF;
                PERFORM access.use_step_up('directory.official_shown', NULL);
              END IF;

              UPDATE directory.officials SET shown_to_citizens = p_shown, updated_at = now() WHERE id = o.id;
              PERFORM audit.append('staff', actor, 'administrator', 'directory.official_shown', NULL,
                'directory.officials:' || o.id::text, jsonb_build_object('shown', p_shown), p_source_ip);
              RETURN true;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION directory.show_official_to_citizens(uuid, boolean, inet) IS 'D01: an administrator lists an official for filers (step-up) or takes them off the list (ADR-0035).'",
            'REVOKE EXECUTE ON FUNCTION directory.show_official_to_citizens(uuid, boolean, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION directory.show_official_to_citizens(uuid, boolean, inet) TO gms_staff',

            // The filer's party.
            <<<'SQL'
            ALTER TABLE cases.case_parties
                ALTER COLUMN added_by DROP NOT NULL,
                ADD COLUMN added_by_citizen boolean NOT NULL DEFAULT false,
                ADD COLUMN official_hint text CHECK (char_length(official_hint) BETWEEN 1 AND 300),
                ADD CONSTRAINT case_parties_added_once CHECK ((added_by IS NULL) = added_by_citizen),
                ADD CONSTRAINT case_parties_citizen_role CHECK ((added_role = 'citizen') = added_by_citizen),
                ADD CONSTRAINT case_parties_hint CHECK (official_hint IS NULL OR (added_by_citizen AND official_id IS NULL)),
                DROP CONSTRAINT case_parties_texts_cleared,
                ADD CONSTRAINT case_parties_texts_cleared CHECK (texts_cleared_at IS NULL OR (remove_reason IS NULL AND official_hint IS NULL))
            SQL,
            "COMMENT ON COLUMN cases.case_parties.added_by_citizen IS 'Added by the filer at T1 (A09; ADR-0035), not by a staff account.'",
            "COMMENT ON COLUMN cases.case_parties.official_hint IS 'The filer''s words about an official they cannot name, up to 300 characters. A case text: cleared at the tombstone.'",
            self::guard(true),
            self::tombstoned(true),

            <<<'SQL'
            CREATE FUNCTION intake.listed_official(p_office_id uuid, p_official_id uuid) RETURNS boolean
            LANGUAGE sql STABLE
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT EXISTS (
                SELECT 1 FROM directory.officials o
                JOIN directory.positions pos ON pos.id = o.position_id
                JOIN directory.units u ON u.id = pos.unit_id
                JOIN directory.offices f ON f.id = u.office_id
                WHERE o.id = p_official_id AND f.id = p_office_id
                  AND o.active AND o.shown_to_citizens AND pos.active AND u.active AND f.active)
            $$
            SQL,
            "COMMENT ON FUNCTION intake.listed_official(uuid, uuid) IS 'True when the official is offered to filers in that office (ADR-0035).'",
            'REVOKE EXECUTE ON FUNCTION intake.listed_official(uuid, uuid) FROM PUBLIC',

            <<<SQL
            CREATE FUNCTION intake.name_filing_party(p_case_id uuid, p_party jsonb, p_actor_kind text, p_actor_ref uuid,
                p_actor_role text, p_source_ip inet) RETURNS void
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS \$\$
            DECLARE
              office uuid;
              official uuid;
              hint text;
              party uuid;
            BEGIN
              IF p_party IS NULL OR jsonb_typeof(p_party) = 'null' THEN
                RETURN;
              END IF;
              IF jsonb_typeof(p_party) <> 'object'
                 OR EXISTS (SELECT 1 FROM jsonb_object_keys(p_party) k WHERE k NOT IN ('office_id', 'official_id', 'hint')) THEN
                RAISE EXCEPTION 'the party is an office, and an official or a hint' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              IF jsonb_typeof(p_party->'office_id') IS DISTINCT FROM 'string' OR (p_party->>'office_id') !~ {$uuid} THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              office := (p_party->>'office_id')::uuid;
              IF NOT EXISTS (SELECT 1 FROM directory.offices f WHERE f.id = office AND f.active) THEN
                RAISE EXCEPTION 'no such office' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- Unlisted, inactive, elsewhere or unknown: the same answer.
              IF coalesce(jsonb_typeof(p_party->'official_id'), 'null') <> 'null' THEN
                IF jsonb_typeof(p_party->'official_id') <> 'string' OR (p_party->>'official_id') !~ {$uuid}
                   OR NOT intake.listed_official(office, (p_party->>'official_id')::uuid) THEN
                  RAISE EXCEPTION 'no such official' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                official := (p_party->>'official_id')::uuid;
              END IF;

              IF coalesce(jsonb_typeof(p_party->'hint'), 'null') <> 'null' THEN
                IF jsonb_typeof(p_party->'hint') <> 'string' THEN
                  RAISE EXCEPTION 'the hint is text' USING ERRCODE = 'invalid_parameter_value';
                END IF;
                hint := nullif(btrim(p_party->>'hint', E' \\t\\r\\n'), '');
              END IF;
              IF hint IS NOT NULL AND official IS NOT NULL THEN
                RAISE EXCEPTION 'a hint is only for an official the filer cannot name' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF char_length(hint) > 300 THEN
                RAISE EXCEPTION 'the hint has at most 300 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_by_citizen, added_role, official_hint)
              VALUES (p_case_id, office, official, NULL, true, 'citizen', hint)
              RETURNING id INTO party;
              PERFORM cases.refresh_exclusions(p_case_id);

              PERFORM audit.append(p_actor_kind, p_actor_ref, p_actor_role, 'case.party_added', p_case_id,
                'cases.case_parties:' || party::text, jsonb_build_object('at_filing', true), p_source_ip);
            END
            \$\$
            SQL,
            "COMMENT ON FUNCTION intake.name_filing_party(uuid, jsonb, text, uuid, text, inet) IS 'A09: the filer''s optional party becomes the case''s first, with its exclusions, in the filing''s transaction (ADR-0035).'",
            'REVOKE EXECUTE ON FUNCTION intake.name_filing_party(uuid, jsonb, text, uuid, text, inet) FROM PUBLIC',

            self::registerCase(sprintf($party, "'citizen', NULL, NULL, NULL")),
            self::registerIdentifiedCase(sprintf($party, "'citizen', NULL, NULL, NULL")),
            self::registerAssistedCase(sprintf($party, "'staff', staff, clerk_role, p_source_ip")),
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            self::registerAssistedCase(''),
            self::registerIdentifiedCase(''),
            self::registerCase(''),
            'DROP FUNCTION intake.name_filing_party(uuid, jsonb, text, uuid, text, inet)',
            'DROP FUNCTION intake.listed_official(uuid, uuid)',
            self::tombstoned(false),
            self::guard(false),
            // A filer's party has no staff account to give back: it goes with this migration.
            'ALTER TABLE cases.case_parties DISABLE TRIGGER guard_case_party',
            'DELETE FROM cases.case_parties WHERE added_by_citizen',
            'ALTER TABLE cases.case_parties ENABLE TRIGGER guard_case_party',
            'SELECT cases.refresh_exclusions(c.id) FROM cases.cases c',
            <<<'SQL'
            ALTER TABLE cases.case_parties
                DROP CONSTRAINT case_parties_texts_cleared,
                ADD CONSTRAINT case_parties_texts_cleared CHECK (texts_cleared_at IS NULL OR remove_reason IS NULL),
                DROP CONSTRAINT case_parties_hint,
                DROP CONSTRAINT case_parties_citizen_role,
                DROP CONSTRAINT case_parties_added_once,
                DROP COLUMN official_hint,
                DROP COLUMN added_by_citizen,
                ALTER COLUMN added_by SET NOT NULL
            SQL,
            'DROP FUNCTION directory.show_official_to_citizens(uuid, boolean, inet)',
            'ALTER TABLE directory.officials DROP COLUMN shown_to_citizens',
        ]);
    }
};
