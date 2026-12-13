<?php

use App\Database\OwnerMigration;

/*
| Asking for an unseal again once an approval has run out (screen C12;
| issue #546; threat-model.md §6.4). Module M2, Lane 1.
|
| - Nothing set an unseal request to `expired`: an approval left unused
|   for 24 hours stayed `approved`, and unseal_requests_one_open_per_case
|   then refused every later request on the case.
| - identity.request_unseal now first marks the case's approved request
|   `expired` once identity.unseal_window() has passed since the second
|   approval. identity.unseal_read already refuses such a request.
*/

return new class extends OwnerMigration
{
    public function up(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.request_unseal(p_case_id uuid, p_reason_code text, p_reason text, p_legal_basis text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              request uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'confidential' THEN
                RAISE EXCEPTION 'only a confidential filer can be unsealed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              -- An approval left unused past its window has ended (#546).
              UPDATE identity.unseal_requests
              SET status = 'expired'
              WHERE case_id = c.id AND status = 'approved'
                AND approved_at + identity.unseal_window() < clock_timestamp();

              INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
              VALUES (c.id, staff, p_reason_code, p_reason, p_legal_basis)
              RETURNING id INTO request;

              PERFORM audit.append('staff', staff, NULL, 'identity.unseal_requested', c.id, 'identity.unseal_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
        ]);
    }

    public function down(): void
    {
        $this->asOwner();

        $this->run([
            <<<'SQL'
            CREATE OR REPLACE FUNCTION identity.request_unseal(p_case_id uuid, p_reason_code text, p_reason text, p_legal_basis text, p_source_ip inet)
            RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
              staff uuid := access.current_staff_id();
              c cases.cases;
              request uuid;
            BEGIN
              SELECT * INTO c FROM cases.cases WHERE id = p_case_id;
              IF c.id IS NULL OR staff IS NULL OR NOT cases.staff_can_see(c) THEN
                RAISE EXCEPTION 'no such case' USING ERRCODE = 'no_data_found';
              END IF;
              IF c.identity_mode IS DISTINCT FROM 'confidential' THEN
                RAISE EXCEPTION 'only a confidential filer can be unsealed' USING ERRCODE = 'object_not_in_prerequisite_state';
              END IF;

              INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis)
              VALUES (c.id, staff, p_reason_code, p_reason, p_legal_basis)
              RETURNING id INTO request;

              PERFORM audit.append('staff', staff, NULL, 'identity.unseal_requested', c.id, 'identity.unseal_requests:' || request::text,
                jsonb_build_object('reason_code', p_reason_code), p_source_ip);

              RETURN request;
            END
            $$
            SQL,
        ]);
    }
};
