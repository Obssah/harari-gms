<?php

use App\Database\OwnerMigration;

/*
| Adding your identity to an anonymous case, part a: identified (issue
| #398; screen A23; domain-model.md §4.1 identity modes; Q158).
|
| - cases.guard_identity: a case's identity mode only moves forward
|   (unset to any mode; anonymous to confidential or identified;
|   confidential to identified; domain-model.md §4.1) and never back. A
|   filer, once set, never changes or clears, except when the retention
|   job tombstones the case.
| - citizen.add_identity(session hash, case, proof), for gms_citizen: with
|   a live sign-in and a proof for an anonymous case that is neither closed
|   nor tombstoned, the case becomes identified and its filer is the
|   signed-in account. Audited as case.identity_added, with no data. It
|   returns an account proof, as identified filing does (#378).
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION cases.guard_identity() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
              IF NEW.identity_mode IS DISTINCT FROM OLD.identity_mode
                 AND NOT (OLD.identity_mode IS NULL
                          OR (OLD.identity_mode = 'anonymous' AND COALESCE(NEW.identity_mode IN ('confidential', 'identified'), false))
                          OR (OLD.identity_mode = 'confidential' AND NEW.identity_mode IS NOT DISTINCT FROM 'identified')) THEN
                RAISE EXCEPTION 'an identity, once given, is never taken back' USING ERRCODE = '55000';
              END IF;
              IF NEW.filer_ref IS DISTINCT FROM OLD.filer_ref
                 AND NOT (OLD.filer_ref IS NULL
                          OR (NEW.filer_ref IS NULL AND NEW.tombstoned_at IS NOT NULL)) THEN
                RAISE EXCEPTION 'a filer never changes' USING ERRCODE = '55000';
              END IF;
              RETURN NEW;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION cases.guard_identity() FROM PUBLIC',
            'CREATE TRIGGER guard_identity BEFORE UPDATE OF identity_mode, filer_ref ON cases.cases FOR EACH ROW EXECUTE FUNCTION cases.guard_identity()',

            <<<'SQL'
            CREATE FUNCTION citizen.add_identity(p_session_hash text, p_case_id uuid, p_proof text)
            RETURNS TABLE (proof text, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s identity.citizen_sign_ins;
              c cases.cases;
              expiry timestamptz := date_trunc('second', clock_timestamp()) + interval '15 minutes';
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RAISE EXCEPTION 'sign in first' USING ERRCODE = 'invalid_authorization_specification';
              END IF;
              PERFORM citizen.require_proof(p_case_id, p_proof);

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'anonymous' OR c.state = 'closed' THEN
                RAISE EXCEPTION 'only an open anonymous case takes an identity' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              UPDATE cases.cases SET identity_mode = 'identified', filer_ref = s.account_id, updated_at = clock_timestamp()
              WHERE id = c.id;
              PERFORM audit.append('citizen', NULL, NULL, 'case.identity_added', c.id,
                'cases.cases:' || c.id::text, '{}'::jsonb, NULL);

              RETURN QUERY SELECT identity.make_account_proof(s.account_id, c.id, expiry), expiry;
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.add_identity(text, uuid, text) IS 'A23: the signed-in citizen adds their identity to an open anonymous case; one-way (Q158).'",
            'REVOKE EXECUTE ON FUNCTION citizen.add_identity(text, uuid, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.add_identity(text, uuid, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.add_identity(text, uuid, text)',
            'DROP TRIGGER guard_identity ON cases.cases',
            'DROP FUNCTION cases.guard_identity()',
        ]);
    }
};
