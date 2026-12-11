<?php

use App\Database\OwnerMigration;

/*
| Letters, part a: the database side (C15, E04; issue #272;
| notifications.md §8; staff-console-map.md C15; FM-059; Q102).
| Module M3, Lane 1.
|
| - cases.letters: one letter for each decision the citizen is told of:
|   T4 (closed early), T12 (decision made), T17 and T18 (appeal upheld or
|   dismissed) and T20 (closed for no response). A trigger on the case's
|   state queues it as due. The worker claims it, reads the facts of the
|   case, composes it from the D08 templates and issues it. Its content
|   is then frozen, with the SHA-256 of that content and a verification
|   code of 20 hexadecimal characters (80 random bits).
| - A supervisor may ask for a letter again, with a reason and a step-up.
|   The old letter is kept; the new one replaces it once issued. A
|   letter is reissued once; ask again from the newest.
| - citizen.case_letters(case, proof): the filer's own letters, with their
|   content. citizen.verify_letter(code): anyone may check a code; it
|   answers the date, the hash and whether the letter is still current,
|   never the content or the case.
| - No row is deleted, and an issued letter never changes. When the case
|   is tombstoned, the content is cleared (the hash, code and dates stay)
|   and letters not yet issued are cancelled.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE TABLE cases.letters (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                case_id uuid NOT NULL REFERENCES cases.cases (id),
                kind text NOT NULL CHECK (kind IN ('t4', 't12', 't17', 't18', 't20')),
                occasion_at timestamptz NOT NULL,
                status text NOT NULL DEFAULT 'due' CHECK (status IN ('due', 'composing', 'issued', 'cancelled')),
                claimed_at timestamptz,
                locale text CHECK (locale IN ('har', 'om', 'am', 'en')),
                content jsonb CHECK (jsonb_typeof(content) = 'object'),
                content_sha256 text CHECK (content_sha256 ~ '^[0-9a-f]{64}$'),
                verify_code text UNIQUE CHECK (verify_code ~ '^[0-9A-F]{20}$'),
                issued_at timestamptz,
                content_cleared_at timestamptz,
                reissue_of uuid UNIQUE REFERENCES cases.letters (id),
                reissue_reason text CHECK (char_length(btrim(reissue_reason)) BETWEEN 10 AND 2000),
                requested_by uuid REFERENCES access.staff_users (id),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT letters_claimed CHECK ((status = 'composing') = (claimed_at IS NOT NULL)),
                CONSTRAINT letters_issued CHECK ((status = 'issued') = (issued_at IS NOT NULL)
                    AND (status = 'issued') = (locale IS NOT NULL)
                    AND (status = 'issued') = (content_sha256 IS NOT NULL)
                    AND (status = 'issued') = (verify_code IS NOT NULL)),
                CONSTRAINT letters_content CHECK ((status = 'issued' AND content_cleared_at IS NULL) = (content IS NOT NULL)),
                CONSTRAINT letters_cleared_when_issued CHECK (content_cleared_at IS NULL OR status = 'issued'),
                CONSTRAINT letters_reissue CHECK ((reissue_of IS NULL) = (reissue_reason IS NULL) AND (reissue_of IS NULL) = (requested_by IS NULL))
            )
            SQL,
            "COMMENT ON TABLE cases.letters IS 'C15/E04: the letters of a case (Q102). Queued by a trigger, issued by the worker, never changed once issued.'",
            'CREATE UNIQUE INDEX letters_one_per_occasion ON cases.letters (case_id, kind, occasion_at) WHERE reissue_of IS NULL',
            "CREATE INDEX letters_waiting ON cases.letters (created_at) WHERE status IN ('due', 'composing')",
            'ALTER TABLE cases.letters ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE cases.letters FORCE ROW LEVEL SECURITY',
            <<<'SQL'
            CREATE POLICY staff_read ON cases.letters FOR SELECT TO gms_staff
                USING (EXISTS (SELECT 1 FROM cases.cases c WHERE c.id = letters.case_id))
            SQL,
            'GRANT SELECT ON cases.letters TO gms_staff',

            <<<'SQL'
            CREATE FUNCTION cases.guard_letters() RETURNS trigger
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
            'CREATE TRIGGER guard_letters BEFORE UPDATE OR DELETE ON cases.letters FOR EACH ROW EXECUTE FUNCTION cases.guard_letters()',

            // The decisions the citizen is told of by letter (notifications.md §8).
            <<<'SQL'
            CREATE FUNCTION cases.queue_letter() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              letter_kind text := CASE
                WHEN NEW.state = 'resolved' THEN 't12'
                WHEN OLD.state = 'appeal' AND NEW.state = 'assigned' THEN 't17'
                WHEN NEW.state = 'closed' THEN CASE NEW.closure_reason
                  WHEN 'redirected' THEN 't4' WHEN 'not_accepted' THEN 't4'
                  WHEN 'appeal_dismissed' THEN 't18' WHEN 'no_response' THEN 't20'
                END
              END;
            BEGIN
              IF letter_kind IS NOT NULL THEN
                INSERT INTO cases.letters (case_id, kind, occasion_at) VALUES (NEW.id, letter_kind, NEW.state_changed_at);
              END IF;
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.queue_letter() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER cases_queue_letter AFTER UPDATE OF state ON cases.cases FOR EACH ROW
            WHEN (OLD.state IS DISTINCT FROM NEW.state)
            EXECUTE FUNCTION cases.queue_letter()
            SQL,

            <<<'SQL'
            CREATE FUNCTION cases.letters_tombstoned() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              UPDATE cases.letters SET content = NULL, content_cleared_at = clock_timestamp()
              WHERE case_id = NEW.id AND status = 'issued' AND content IS NOT NULL;
              UPDATE cases.letters SET status = 'cancelled', claimed_at = NULL
              WHERE case_id = NEW.id AND status IN ('due', 'composing');
              RETURN NULL;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.letters_tombstoned() FROM PUBLIC',
            <<<'SQL'
            CREATE TRIGGER letters_tombstone AFTER UPDATE OF tombstoned_at ON cases.cases FOR EACH ROW
            WHEN (OLD.tombstoned_at IS NULL AND NEW.tombstoned_at IS NOT NULL)
            EXECUTE FUNCTION cases.letters_tombstoned()
            SQL,

            // The worker: claim, read the facts, issue.
            <<<'SQL'
            CREATE FUNCTION cases.claim_letters(p_limit integer)
            RETURNS TABLE (id uuid, case_id uuid, kind text, reissue_of uuid)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              moment timestamptz := clock_timestamp();
            BEGIN
              IF p_limit IS NULL OR p_limit < 1 OR p_limit > 100 THEN
                RAISE EXCEPTION 'claim 1 to 100 letters' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              RETURN QUERY
                WITH due AS (
                  SELECT l.id FROM cases.letters l
                  WHERE l.status = 'due' OR (l.status = 'composing' AND l.claimed_at < moment - interval '15 minutes')
                  ORDER BY l.created_at, l.id
                  LIMIT p_limit
                  FOR UPDATE SKIP LOCKED
                ), claimed AS (
                  UPDATE cases.letters l SET status = 'composing', claimed_at = moment
                  FROM due WHERE l.id = due.id
                  RETURNING l.id, l.case_id, l.kind, l.reissue_of, l.created_at
                )
                SELECT k.id, k.case_id, k.kind, k.reissue_of FROM claimed k ORDER BY k.created_at, k.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.claim_letters(integer) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.claim_letters(integer) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION cases.letter_facts(p_letter uuid, p_locales text[] DEFAULT '{}') RETURNS jsonb
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              l cases.letters;
              c cases.cases;
              e cases.early_closures;
              d directory.referral_destinations;
              p cases.resolution_proposals;
              a cases.appeals;
              facts jsonb;
            BEGIN
              SELECT * INTO l FROM cases.letters WHERE id = p_letter;
              IF l.id IS NULL OR l.status <> 'composing' THEN
                RAISE EXCEPTION 'this letter is not being composed' USING ERRCODE = '55000';
              END IF;
              SELECT * INTO c FROM cases.cases WHERE id = l.case_id;

              facts := jsonb_build_object('reference', c.reference, 'kind', l.kind, 'locale', coalesce(c.locale, 'en'),
                                          'dated', sla.local_day(l.occasion_at));
              CASE l.kind
                WHEN 't4' THEN
                  SELECT * INTO e FROM cases.early_closures WHERE case_id = c.id AND closed_at = l.occasion_at;
                  SELECT * INTO d FROM directory.referral_destinations WHERE id = e.referral_destination_id;
                  facts := facts || jsonb_build_object(
                    'closure_reason', e.closure_reason, 'reason_code', e.reason_code, 'explanation', e.citizen_explanation,
                    'appeal_by', sla.local_day(l.occasion_at + cases.appeal_window(c)),
                    'referral', CASE WHEN d.id IS NOT NULL THEN jsonb_build_object(
                      'code', d.code, 'kind', d.kind,
                      'name', (config.translated('directory.referral_destinations', d.id, 'name', d.name, p_locales)).text,
                      'contact', d.contact,
                      'hours', (config.translated('directory.referral_destinations', d.id, 'hours', d.hours, p_locales)).text) END);
                WHEN 't12' THEN
                  SELECT * INTO p FROM cases.resolution_proposals
                    WHERE case_id = c.id AND decision = 'approved' ORDER BY decided_at DESC, id DESC LIMIT 1;
                  facts := facts || jsonb_build_object(
                    'outcome', p.outcome_code, 'explanation', p.citizen_explanation, 'corrective_action', p.corrective_action,
                    'rate_by', sla.local_day(l.occasion_at + cases.rating_window(c)));
                WHEN 't17', 't18' THEN
                  SELECT * INTO a FROM cases.appeals WHERE case_id = c.id;
                  facts := facts || jsonb_build_object('decision', a.decision, 'reasons', a.decision_reasons, 'reasons_language', a.decision_language);
                ELSE
                  -- T20: the date says it all.
                  NULL;
              END CASE;
              RETURN facts;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION cases.letter_facts(uuid, text[]) IS 'What a letter being composed may say: the facts of its decision, never staff names (Q102).'",
            'REVOKE EXECUTE ON FUNCTION cases.letter_facts(uuid, text[]) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.letter_facts(uuid, text[]) TO gms_worker',

            <<<'SQL'
            CREATE FUNCTION cases.issue_letter(p_letter uuid, p_locale text, p_content jsonb) RETURNS text
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              l cases.letters;
              c cases.cases;
              random_hex text := replace(gen_random_uuid()::text, '-', '');
              code text;
              digest text;
            BEGIN
              SELECT * INTO l FROM cases.letters WHERE id = p_letter FOR UPDATE;
              IF l.id IS NULL OR l.status <> 'composing' THEN
                RAISE EXCEPTION 'this letter is not being composed' USING ERRCODE = '55000';
              END IF;
              SELECT * INTO c FROM cases.cases WHERE id = l.case_id;
              IF p_content IS NULL OR jsonb_typeof(p_content) <> 'object'
                 OR p_content->>'reference' IS DISTINCT FROM c.reference OR p_content->>'kind' IS DISTINCT FROM l.kind THEN
                RAISE EXCEPTION 'a letter names its case and kind' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              -- In the case language, or in English on request.
              IF p_locale IS NULL OR p_locale NOT IN (coalesce(c.locale, 'en'), 'en') THEN
                RAISE EXCEPTION 'a letter is in the case language or in English' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- 80 random bits: the version and variant digits of the UUID are left out.
              code := upper(substr(random_hex, 1, 12) || substr(random_hex, 18, 8));
              digest := encode(sha256(convert_to(p_content::text, 'UTF8')), 'hex');
              UPDATE cases.letters SET status = 'issued', claimed_at = NULL, locale = p_locale, content = p_content,
                content_sha256 = digest, verify_code = code, issued_at = clock_timestamp()
              WHERE id = l.id;

              PERFORM audit.append('system', NULL, NULL, 'case.letter_issued', c.id, 'cases.letters:' || l.id,
                jsonb_build_object('kind', l.kind, 'locale', p_locale, 'sha256', digest, 'reissue_of', l.reissue_of), NULL);
              RETURN code;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.issue_letter(uuid, text, jsonb) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.issue_letter(uuid, text, jsonb) TO gms_worker',

            // A supervisor asks for a letter again (C15 ReissueLetter).
            <<<'SQL'
            CREATE FUNCTION cases.reissue_letter(p_letter uuid, p_reason text, p_source_ip inet) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              actor uuid := access.current_staff_id();
              l cases.letters;
              c cases.cases;
              grant_id uuid;
              again uuid;
            BEGIN
              SELECT * INTO l FROM cases.letters WHERE id = p_letter FOR UPDATE;
              SELECT * INTO c FROM cases.cases WHERE id = l.case_id;
              IF l.id IS NULL OR actor IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such letter' USING ERRCODE = 'no_data_found';
              END IF;
              IF NOT directory.staff_acts_as('supervisor') THEN
                RAISE EXCEPTION 'only a supervisor asks for a letter again' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF l.status <> 'issued' OR c.tombstoned_at IS NOT NULL
                 OR EXISTS (SELECT 1 FROM cases.letters x WHERE x.reissue_of = l.id) THEN
                RAISE EXCEPTION 'a letter is asked for again once, from its newest issued copy' USING ERRCODE = '55000';
              END IF;
              IF p_reason IS NULL OR char_length(btrim(p_reason)) NOT BETWEEN 10 AND 2000 THEN
                RAISE EXCEPTION 'the reason is 10 to 2000 characters' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              grant_id := access.use_step_up('case.reissue_letter', c.id);

              INSERT INTO cases.letters (case_id, kind, occasion_at, reissue_of, reissue_reason, requested_by)
              VALUES (c.id, l.kind, l.occasion_at, l.id, btrim(p_reason), actor)
              RETURNING id INTO again;
              PERFORM audit.append('staff', actor, 'supervisor', 'case.letter_reissue_requested', c.id, 'cases.letters:' || again,
                jsonb_build_object('reissue_of', l.id, 'kind', l.kind, 'step_up_grant_id', grant_id), p_source_ip);
              RETURN again;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.reissue_letter(uuid, text, inet) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION cases.reissue_letter(uuid, text, inet) TO gms_staff',

            // The filer's letters, and the public check.
            <<<'SQL'
            CREATE FUNCTION citizen.case_letters(p_case_id uuid, p_proof text)
            RETURNS TABLE (id uuid, kind text, locale text, issued_on date, verify_code text, content_sha256 text, current boolean, content jsonb)
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF identity.check_proof(p_proof, p_case_id) IS NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;

              RETURN QUERY
                SELECT l.id, l.kind, l.locale, sla.local_day(l.issued_at), l.verify_code, l.content_sha256,
                       NOT EXISTS (SELECT 1 FROM cases.letters x WHERE x.reissue_of = l.id AND x.status = 'issued'),
                       l.content
                FROM cases.letters l
                WHERE l.case_id = p_case_id AND l.status = 'issued'
                ORDER BY l.issued_at, l.id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.case_letters(uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.case_letters(uuid, text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.verify_letter(p_code text)
            RETURNS TABLE (issued_on date, content_sha256 text, current boolean)
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
              SELECT sla.local_day(l.issued_at), l.content_sha256,
                     NOT EXISTS (SELECT 1 FROM cases.letters x WHERE x.reissue_of = l.id AND x.status = 'issued')
              FROM cases.letters l
              WHERE l.verify_code = upper(btrim(p_code)) AND l.status = 'issued'
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.verify_letter(text) IS 'E04 QR check: the date, the hash and whether the letter is current; never its content or case (Q102).'",
            'REVOKE EXECUTE ON FUNCTION citizen.verify_letter(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.verify_letter(text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.verify_letter(text)',
            'DROP FUNCTION citizen.case_letters(uuid, text)',
            'DROP FUNCTION cases.reissue_letter(uuid, text, inet)',
            'DROP FUNCTION cases.issue_letter(uuid, text, jsonb)',
            'DROP FUNCTION cases.letter_facts(uuid, text[])',
            'DROP FUNCTION cases.claim_letters(integer)',
            'DROP TRIGGER letters_tombstone ON cases.cases',
            'DROP FUNCTION cases.letters_tombstoned()',
            'DROP TRIGGER cases_queue_letter ON cases.cases',
            'DROP FUNCTION cases.queue_letter()',
            'DROP TABLE cases.letters',
            'DROP FUNCTION cases.guard_letters()',
        ]);
    }
};
