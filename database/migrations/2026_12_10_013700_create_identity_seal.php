<?php

use App\Database\OwnerMigration;

/*
| Adding your identity to an anonymous case, part b: confidential (issue
| #400; screen A23; domain-model.md §4.1, §4.2; Q159).
|
| - citizen.seal_identity(case, proof, sealed values), for gms_citizen:
|   the holder of the proof for an anonymous case that is neither closed
|   nor tombstoned seals a name (and the represented person, when a
|   representative filed the case) under vault-kek and, optionally, a
|   contact under contact-kek, as confidential filing does at T1 (#74).
|   The case becomes confidential, with a new random vault pointer as its
|   filer; cases.guard_identity (#398) lets anonymous move to
|   confidential. No sign-in is needed, as for confidential filing.
|   Audited as case.identity_sealed, recording only whether a contact was
|   given.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.seal_identity(p_case_id uuid, p_proof text, p_vault jsonb)
            RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              c cases.cases;
              contact jsonb;
              filer uuid;
            BEGIN
              PERFORM citizen.require_proof(p_case_id, p_proof);

              SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;
              IF c.tombstoned_at IS NOT NULL THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'anonymous' OR c.state = 'closed' THEN
                RAISE EXCEPTION 'only an open anonymous case takes an identity' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- The same sealed values as a confidential filing (#74).
              IF jsonb_typeof(p_vault) IS DISTINCT FROM 'object'
                 OR coalesce(p_vault->>'name_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                 OR coalesce(p_vault->>'wrapped_dek', '') = '' THEN
                RAISE EXCEPTION 'the sealed name is needed' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF c.filed_by = 'representative' AND p_vault->'represented_person_enc' IS NULL THEN
                RAISE EXCEPTION 'a representative names the person they file for' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              contact := p_vault->'contact';
              IF contact IS NOT NULL AND (jsonb_typeof(contact) <> 'object'
                 OR coalesce(contact->>'channel', '') NOT IN ('sms', 'email')
                 OR coalesce(contact->>'contact_enc', '') !~ '^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$'
                 OR coalesce(contact->>'wrapped_dek', '') = '') THEN
                RAISE EXCEPTION 'the sealed contact is malformed' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              -- Random (v4), not time-ordered: the pointer reveals nothing.
              filer := gen_random_uuid();
              UPDATE cases.cases SET identity_mode = 'confidential', filer_ref = filer, updated_at = clock_timestamp()
              WHERE id = c.id;
              INSERT INTO identity.vault_entries (id, case_id, name_enc, represented_person_enc, key_id, wrapped_dek)
              VALUES (filer, c.id, p_vault->>'name_enc', p_vault->>'represented_person_enc', 'vault-kek', p_vault->>'wrapped_dek');
              IF contact IS NOT NULL THEN
                INSERT INTO identity.vault_contacts (case_id, channel, contact_enc, key_id, wrapped_dek)
                VALUES (c.id, contact->>'channel', contact->>'contact_enc', 'contact-kek', contact->>'wrapped_dek');
              END IF;

              PERFORM audit.append('citizen', NULL, NULL, 'case.identity_sealed', c.id,
                'cases.cases:' || c.id::text, jsonb_build_object('contact', contact IS NOT NULL), NULL);
            END
            $$
            SQL,
            "COMMENT ON FUNCTION citizen.seal_identity(uuid, text, jsonb) IS 'A23: the proof holder seals a name (and contact) on an open anonymous case, which becomes confidential; one-way (Q159).'",
            'REVOKE EXECUTE ON FUNCTION citizen.seal_identity(uuid, text, jsonb) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.seal_identity(uuid, text, jsonb) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.seal_identity(uuid, text, jsonb)',
        ]);
    }
};
