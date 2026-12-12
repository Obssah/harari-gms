<?php

use App\Database\OwnerMigration;

/*
| Sign-in with Fayda, part h (issue #386; port list §7; domain model §4.1;
| DPIA §4.2; threat model §5.3 pathway 3, TM-3.4; Q152).
|
| - citizen.sign_in_fayda(sub lookup, sealed sub, sealed name or NULL,
|   language, session): the citizen site has checked the eSignet tokens
|   (EsignetClient); this finds the account by the pairwise sub's blind
|   index, or makes a fayda account, and starts a session like a right
|   phone code does (identity.start_citizen_sign_in, Q147).
| - The verified name is kept only when the citizen asked to use it (the
|   site passes NULL otherwise); an existing name is then left as it is.
| - Audit: fayda.verified for every sign-in, citizen_account.created for a
|   new account, citizen_account.name_set when the verified name is kept.
|   Never the sub or the name.
|
| The database cannot check an eSignet signature, so it trusts the
| citizen site for the sub, as it trusts it to have sealed the fields.
*/
return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.sign_in_fayda(p_sub_lookup text, p_sub_enc text, p_name_enc text, p_locale text, p_session_hash text)
            RETURNS TABLE (account_id uuid, session_id uuid, expires_at timestamptz)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              account uuid;
              started record;
            BEGIN
              IF p_session_hash IS NULL OR p_session_hash !~ '^[0-9a-f]{64}$' THEN
                RAISE EXCEPTION 'a session is the SHA-256 of its token' USING ERRCODE = 'invalid_parameter_value';
              END IF;
              IF coalesce(p_sub_lookup, '') = '' OR coalesce(p_sub_enc, '') = '' THEN
                RAISE EXCEPTION 'a Fayda sign-in needs the sub' USING ERRCODE = 'invalid_parameter_value';
              END IF;

              SELECT a.id INTO account FROM identity.citizen_accounts a WHERE a.fayda_sub_lookup = p_sub_lookup FOR UPDATE;
              IF account IS NULL THEN
                INSERT INTO identity.citizen_accounts (kind, fayda_sub_lookup, fayda_sub_enc, preferred_locale, verified_at)
                VALUES ('fayda', p_sub_lookup, p_sub_enc, p_locale, clock_timestamp())
                RETURNING id INTO account;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.created', NULL,
                  'identity.citizen_accounts:' || account::text, jsonb_build_object('kind', 'fayda'), NULL);
              ELSE
                UPDATE identity.citizen_accounts
                SET verified_at = clock_timestamp(), last_sign_in_at = clock_timestamp()
                WHERE id = account;
              END IF;

              IF p_name_enc IS NOT NULL THEN
                UPDATE identity.citizen_accounts SET display_name_enc = p_name_enc WHERE id = account;
                PERFORM audit.append('citizen', NULL, NULL, 'citizen_account.name_set', NULL,
                  'identity.citizen_accounts:' || account::text, jsonb_build_object('source', 'fayda'), NULL);
              END IF;

              PERFORM audit.append('citizen', NULL, NULL, 'fayda.verified', NULL,
                'identity.citizen_accounts:' || account::text, '{}'::jsonb, NULL);

              SELECT * INTO started FROM identity.start_citizen_sign_in(account, p_session_hash);
              RETURN QUERY SELECT account, started.session_id, started.expires_at;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.sign_in_fayda(text, text, text, text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.sign_in_fayda(text, text, text, text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.sign_in_fayda(text, text, text, text, text)',
        ]);
    }
};
