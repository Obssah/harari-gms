<?php

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/*
| The full "cannot" matrix for the runtime database roles (data-model.md
| §11 test 1; architecture.md §11 test 3, the database part). Every table
| and sequence right a runtime role holds is in RMX_GRANTS, reviewed. A
| grant added or dropped by a migration fails the first test until this
| list says so. The second test runs, as each role, a statement for every
| table right and every column right it does not hold, and each must fail
| with a permission error. Function rights are the roles' way in; they
| are checked where each function is tested.
*/

/**
 * Each line: role, right, table, and the columns when the right is given
 * column by column. A right on the whole table also covers columns added
 * later.
 */
const RMX_GRANTS = [
    'gms_audit INSERT audit.events (action, actor_kind, actor_ref, actor_role, case_id, data, source_ip, subject)',
    'gms_staff DELETE access.mfa_recovery_codes',
    'gms_staff INSERT access.mfa_recovery_codes',
    'gms_staff INSERT config.categories (active, default_sensitivity, key, name, parent_id, questionnaire_id, routing_office_id, sort_order)',
    'gms_staff INSERT config.root_causes (active, code, kind, label)',
    'gms_staff INSERT directory.kebeles (active, code, name, woreda_id)',
    'gms_staff INSERT directory.offices (active, code, name, woreda_id)',
    'gms_staff INSERT directory.officials (active, display_name, position_id)',
    'gms_staff INSERT directory.positions (active, code, parent_position_id, rank, title, unit_id)',
    'gms_staff INSERT directory.referral_destinations (active, code, contact, hours, kind, name)',
    'gms_staff INSERT directory.units (active, code, name, office_id)',
    'gms_staff INSERT directory.walk_in_points (active, closes, days, kebele_id, office_id, opens)',
    'gms_staff INSERT directory.woredas (active, code, kind, name)',
    'gms_staff SELECT access.account_requests',
    'gms_staff SELECT access.factor_resets',
    'gms_staff SELECT access.mfa_recovery_codes',
    'gms_staff SELECT access.role_assignments',
    'gms_staff SELECT access.role_catalogue',
    'gms_staff SELECT access.role_ends',
    'gms_staff SELECT access.role_requests',
    'gms_staff SELECT access.staff_alert_choices',
    'gms_staff SELECT access.staff_notice_reads',
    'gms_staff SELECT access.staff_scopes',
    'gms_staff SELECT access.staff_users',
    'gms_staff SELECT access.step_up_grants',
    'gms_staff SELECT ai.capability_switch_changes',
    'gms_staff SELECT ai.capability_switches',
    'gms_staff SELECT ai.suggestions',
    'gms_staff SELECT audit.breaches',
    'gms_staff SELECT audit.chain_anchors',
    'gms_staff SELECT audit.chain_checks',
    'gms_staff SELECT audit.data_subject_requests',
    'gms_staff SELECT audit.deletion_certificates',
    'gms_staff SELECT audit.events',
    'gms_staff SELECT audit.legal_holds',
    'gms_staff SELECT cases.appeals',
    'gms_staff SELECT cases.assignments',
    'gms_staff SELECT cases.case_answers',
    'gms_staff SELECT cases.case_links',
    'gms_staff SELECT cases.case_parties',
    'gms_staff SELECT cases.case_text_translations',
    'gms_staff SELECT cases.cases',
    'gms_staff SELECT cases.category_changes',
    'gms_staff SELECT cases.conflict_declarations',
    'gms_staff SELECT cases.corrective_action_cases',
    'gms_staff SELECT cases.corrective_actions',
    'gms_staff SELECT cases.duplicate_suspicions',
    'gms_staff SELECT cases.early_closures',
    'gms_staff SELECT cases.help_requests',
    'gms_staff SELECT cases.hold_requests',
    'gms_staff SELECT cases.holds',
    'gms_staff SELECT cases.internal_notes',
    'gms_staff SELECT cases.letters',
    'gms_staff SELECT cases.no_response_requests',
    'gms_staff SELECT cases.officer_handovers',
    'gms_staff SELECT cases.ratings',
    'gms_staff SELECT cases.resolution_proposals',
    'gms_staff SELECT cases.root_cause_tags',
    'gms_staff SELECT cases.sensitivity_changes',
    'gms_staff SELECT cases.tasks',
    'gms_staff SELECT cases.transition_rules',
    'gms_staff SELECT cases.translation_requests',
    'gms_staff SELECT cases.urgency_changes',
    'gms_staff SELECT config.categories',
    'gms_staff SELECT config.channel_setting_changes',
    'gms_staff SELECT config.channel_settings',
    'gms_staff SELECT config.citizen_pages',
    'gms_staff SELECT config.feature_flag_changes',
    'gms_staff SELECT config.feature_flags',
    'gms_staff SELECT config.glossary_entries',
    'gms_staff SELECT config.glossary_terms',
    'gms_staff SELECT config.hotline_changes',
    'gms_staff SELECT config.hotlines',
    'gms_staff SELECT config.message_templates',
    'gms_staff SELECT config.questionnaire_texts',
    'gms_staff SELECT config.questionnaire_versions',
    'gms_staff SELECT config.questionnaires',
    'gms_staff SELECT config.reference_translations',
    'gms_staff SELECT config.retention_policies',
    'gms_staff SELECT config.root_causes',
    'gms_staff SELECT config.translation_imports',
    'gms_staff SELECT config.ui_source_strings',
    'gms_staff SELECT config.ui_translation_revisions',
    'gms_staff SELECT config.ui_translations',
    'gms_staff SELECT directory.kebeles',
    'gms_staff SELECT directory.offices',
    'gms_staff SELECT directory.officials',
    'gms_staff SELECT directory.positions',
    'gms_staff SELECT directory.referral_destinations',
    'gms_staff SELECT directory.units',
    'gms_staff SELECT directory.walk_in_points',
    'gms_staff SELECT directory.woredas',
    'gms_staff SELECT evidence.custody_events',
    'gms_staff SELECT evidence.evidence_items',
    'gms_staff SELECT identity.unseal_approvals',
    'gms_staff SELECT identity.unseal_requests',
    'gms_staff SELECT intake.assisted_intakes',
    'gms_staff SELECT messaging.information_requests',
    'gms_staff SELECT messaging.messages',
    'gms_staff SELECT messaging.threads',
    'gms_staff SELECT sla.case_clocks',
    'gms_staff SELECT sla.clock_pauses',
    'gms_staff SELECT sla.escalation_alerts',
    'gms_staff SELECT sla.escalation_events',
    'gms_staff SELECT sla.escalation_skips',
    'gms_staff SELECT sla.extensions',
    'gms_staff SELECT sla.holidays',
    'gms_staff SELECT sla.interim_replies',
    'gms_staff SELECT sla.manual_escalations',
    'gms_staff SELECT sla.policy_changes',
    'gms_staff SELECT sla.shutdown_declarations',
    'gms_staff SELECT sla.sla_policies',
    'gms_staff SELECT sla.sla_policy_versions',
    'gms_staff UPDATE access.mfa_recovery_codes (used_at)',
    'gms_staff UPDATE access.staff_users (app_authentication_secret_enc, mfa_confirmed_at, password_hash, updated_at)',
    'gms_staff UPDATE config.categories (active, default_sensitivity, name, parent_id, questionnaire_id, routing_office_id, sort_order)',
    'gms_staff UPDATE config.root_causes (active, kind, label)',
    'gms_staff UPDATE directory.kebeles (active, name)',
    'gms_staff UPDATE directory.offices (active, name)',
    'gms_staff UPDATE directory.officials (active, display_name, position_id)',
    'gms_staff UPDATE directory.positions (active, parent_position_id, rank, title)',
    'gms_staff UPDATE directory.referral_destinations (active, contact, hours, kind, name)',
    'gms_staff UPDATE directory.units (active, name)',
    'gms_staff UPDATE directory.walk_in_points (active, closes, days, opens)',
    'gms_staff UPDATE directory.woredas (active, kind, name)',
    'gms_worker DELETE public.failed_jobs',
    'gms_worker INSERT public.failed_jobs',
    'gms_worker SELECT audit.chain_anchors',
    'gms_worker SELECT cases.transition_rules',
    'gms_worker SELECT config.categories',
    'gms_worker SELECT config.channel_settings',
    'gms_worker SELECT config.glossary_entries',
    'gms_worker SELECT config.glossary_terms',
    'gms_worker SELECT config.message_templates',
    'gms_worker SELECT config.questionnaire_texts',
    'gms_worker SELECT config.questionnaire_versions',
    'gms_worker SELECT config.questionnaires',
    'gms_worker SELECT config.reference_translations',
    'gms_worker SELECT config.retention_policies',
    'gms_worker SELECT config.translation_imports',
    'gms_worker SELECT config.ui_source_strings',
    'gms_worker SELECT config.ui_translation_revisions',
    'gms_worker SELECT config.ui_translations',
    'gms_worker SELECT directory.kebeles',
    'gms_worker SELECT directory.offices',
    'gms_worker SELECT directory.officials',
    'gms_worker SELECT directory.positions',
    'gms_worker SELECT directory.referral_destinations',
    'gms_worker SELECT directory.units',
    'gms_worker SELECT directory.walk_in_points',
    'gms_worker SELECT directory.woredas',
    'gms_worker SELECT public.failed_jobs',
    'gms_worker SELECT sla.case_clocks',
    'gms_worker SELECT sla.clock_pauses',
    'gms_worker SELECT sla.escalation_alerts',
    'gms_worker SELECT sla.escalation_events',
    'gms_worker SELECT sla.holidays',
    'gms_worker SELECT sla.shutdown_declarations',
    'gms_worker SELECT sla.sla_policies',
    'gms_worker SELECT sla.sla_policy_versions',
];

/** @return list<string> the rights the runtime roles hold now, in the RMX_GRANTS form */
function rmxGrants(): array
{
    return array_column(DB::select(<<<'SQL'
        WITH roles(r) AS (VALUES ('gms_citizen'),('gms_staff'),('gms_worker'),('gms_report'),('gms_audit'),('gms_migrator')),
        privs(p) AS (VALUES ('SELECT'),('INSERT'),('UPDATE'),('DELETE'),('TRUNCATE'),('REFERENCES'),('TRIGGER')),
        rels AS (
          SELECT c.oid, format('%I.%I', n.nspname, c.relname) AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
          WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
        )
        SELECT r || ' ' || p || ' ' || rels.name || CASE WHEN has_table_privilege(r, rels.oid, p) THEN '' ELSE ' (' || (
          SELECT string_agg(quote_ident(a.attname), ', ' ORDER BY a.attname) FROM pg_attribute a
          WHERE a.attrelid = rels.oid AND a.attnum > 0 AND NOT a.attisdropped AND has_column_privilege(r, rels.oid, a.attnum, p)) || ')' END AS grant_line
        FROM roles, privs, rels
        WHERE has_table_privilege(r, rels.oid, p)
           OR (p IN ('SELECT', 'INSERT', 'UPDATE', 'REFERENCES') AND has_any_column_privilege(r, rels.oid, p))
        UNION ALL
        SELECT r || ' ' || p || ' ' || format('%I.%I', n.nspname, c.relname) FROM roles, (VALUES ('USAGE'),('SELECT'),('UPDATE')) sp(p), pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE c.relkind = 'S' AND n.nspname !~ '^pg_' AND has_sequence_privilege(r, c.oid, p)
        ORDER BY 1
        SQL), 'grant_line');
}

/** @return list<string> one statement for each table and column right $role does not hold */
function rmxRefused(string $role): array
{
    $rows = DB::select(<<<'SQL'
        SELECT format('%I.%I', n.nspname, c.relname) AS name, c.oid,
               (SELECT array_agg(quote_ident(a.attname) ORDER BY a.attnum) FROM pg_attribute a
                 WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped) AS columns
        FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE c.relkind IN ('r', 'p') AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
        ORDER BY 1
        SQL);

    $statements = [];
    foreach ($rows as $row) {
        $columns = DB::select(
            "SELECT quote_ident(a.attname) AS name, has_column_privilege(?, a.attrelid, a.attnum, 'SELECT') AS can_select,
                    has_column_privilege(?, a.attrelid, a.attnum, 'INSERT') AS can_insert,
                    has_column_privilege(?, a.attrelid, a.attnum, 'UPDATE') AS can_update
             FROM pg_attribute a WHERE a.attrelid = ? AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum",
            [$role, $role, $role, $row->oid],
        );
        foreach ($columns as $column) {
            if (! $column->can_select) {
                $statements[] = "SELECT {$column->name} FROM {$row->name} WHERE false";
            }
            if (! $column->can_insert) {
                $statements[] = "INSERT INTO {$row->name} ({$column->name}) VALUES (DEFAULT)";
            }
            if (! $column->can_update) {
                $statements[] = "UPDATE {$row->name} SET {$column->name} = DEFAULT WHERE false";
            }
        }
        $table = DB::selectOne(
            "SELECT has_table_privilege(?, ?::oid, 'DELETE') AS can_delete, has_table_privilege(?, ?::oid, 'TRUNCATE') AS can_truncate",
            [$role, $row->oid, $role, $row->oid],
        );
        if (! $table->can_delete) {
            $statements[] = "DELETE FROM {$row->name} WHERE false";
        }
        if (! $table->can_truncate) {
            $statements[] = "TRUNCATE {$row->name}";
        }
    }

    return $statements;
}

it('grants each runtime role exactly the reviewed table and sequence rights, column by column', function () {
    $now = rmxGrants();

    expect(array_values(array_diff($now, RMX_GRANTS)))->toBe([], 'granted, not in RMX_GRANTS')
        ->and(array_values(array_diff(RMX_GRANTS, $now)))->toBe([], 'in RMX_GRANTS, not granted')
        ->and(DatabaseTestCase::RUNTIME_ROLES)->toBe(['gms_citizen', 'gms_staff', 'gms_worker', 'gms_report', 'gms_audit', 'gms_migrator']);
});

it('refuses, with a permission error, every read and write a role is not given', function (string $role) {
    $statements = rmxRefused($role);
    $list = implode(',', array_map(fn (string $s): string => DB::getPdo()->quote($s), $statements));

    // One block, as the role, so the thousands of statements stay quick. Each
    // runs in its own subtransaction; any that does not fail with 42501 is
    // kept, with what happened instead.
    $wrong = '';
    DB::transaction(function () use ($role, $list, &$wrong): void {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::unprepared(<<<SQL
            DO \$rmx\$
            DECLARE s text; wrong text[] := '{}';
            BEGIN
              FOREACH s IN ARRAY ARRAY[{$list}]::text[] LOOP
                BEGIN
                  EXECUTE s;
                  wrong := wrong || (s || ' -> ran');
                EXCEPTION
                  WHEN insufficient_privilege THEN NULL;
                  WHEN OTHERS THEN wrong := wrong || (s || ' -> ' || SQLSTATE);
                END;
              END LOOP;
              PERFORM set_config('rmx.wrong', array_to_string(wrong, E'\\n'), true);
            END
            \$rmx\$
            SQL);
        $wrong = (string) DB::scalar("SELECT current_setting('rmx.wrong')");
        DB::statement('RESET ROLE');
    });

    expect(count($statements))->toBeGreaterThan(500)
        ->and($wrong)->toBe('');
})->with(DatabaseTestCase::RUNTIME_ROLES);
