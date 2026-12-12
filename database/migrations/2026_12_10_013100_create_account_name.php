<?php

use App\Database\OwnerMigration;

/*
| The name on a citizen account, part g (issue #384; data model §3
| identity.citizen_accounts.display_name_enc; DPIA §4.2, §11 action 3;
| Q151).
|
| - citizen.account_name(session): the signed-in account's own sealed
|   name, or no row with no live sign-in. The name is P2: the app opens
|   it, the database never sees it in the clear.
| - citizen.set_account_name(session, sealed name or NULL): sets or
|   clears the name. False with no live sign-in. Audited as
|   citizen_account.name_set or citizen_account.name_cleared, never with
|   the name. Setting the same state again is still audited: the sealed
|   text differs each time, so the database cannot tell a new name from
|   the old one.
*/
return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE FUNCTION citizen.account_name(p_session_hash text)
            RETURNS TABLE (display_name_enc text)
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
              s identity.citizen_sign_ins;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN;
              END IF;
              RETURN QUERY SELECT a.display_name_enc FROM identity.citizen_accounts a WHERE a.id = s.account_id;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.account_name(text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.account_name(text) TO gms_citizen',

            <<<'SQL'
            CREATE FUNCTION citizen.set_account_name(p_session_hash text, p_display_name_enc text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              s identity.citizen_sign_ins;
            BEGIN
              s := identity.live_citizen_sign_in(p_session_hash);
              IF s.id IS NULL THEN
                RETURN false;
              END IF;
              UPDATE identity.citizen_accounts SET display_name_enc = p_display_name_enc WHERE id = s.account_id;
              PERFORM audit.append('citizen', NULL, NULL,
                CASE WHEN p_display_name_enc IS NULL THEN 'citizen_account.name_cleared' ELSE 'citizen_account.name_set' END,
                NULL, 'identity.citizen_accounts:' || s.account_id::text, '{}'::jsonb, NULL);
              RETURN true;
            END
            $$
            SQL,
            'REVOKE EXECUTE ON FUNCTION citizen.set_account_name(text, text) FROM PUBLIC',
            'GRANT EXECUTE ON FUNCTION citizen.set_account_name(text, text) TO gms_citizen',
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            'DROP FUNCTION citizen.set_account_name(text, text)',
            'DROP FUNCTION citizen.account_name(text)',
        ]);
    }
};
