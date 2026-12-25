<?php

use App\Actions\Audit\ApplyRetention;
use Illuminate\Support\Facades\DB;

/*
| Retention leaves no text (data-model.md §11 test 11; §9; issue #621).
| Every free-text column of a table about a case is listed here: the text
| a citizen or staff member writes, which can name people. A test fills
| each one with its own mark, closes the case past its period and runs the
| deletion job. Afterwards no row of any table in any schema holds a mark.
| A column found by the rule and not listed fails the first test, so a new
| table cannot be forgotten. Synthetic data only.
*/

/**
 * The free-text columns and the row that carries each, as a superuser
 * statement with :case for the case. Guard triggers are off while they
 * are written (session_replication_role = replica); the tombstone
 * triggers run as usual afterwards. PostgreSQL checks the foreign keys of
 * a row written in the same transaction again when a trigger changes it,
 * so they point at real rows ($r).
 *
 * @param  array<string, string>  $r
 * @return array<string, array{0: string, 1: list<string>}>
 */
function rtxRows(array $r = []): array
{
    $r += ['staff' => '', 'office' => '', 'other' => '', 'request' => '', 'from' => '', 'to' => '', 'thread' => '', 'clock' => '', 'version' => '', 'letter' => '', 'second' => '', 'office2' => '', 'version2' => '', 'category' => ''];
    // The first person acting on a row, and another (a clearer, a decider).
    $u = "'{$r['staff']}'";
    $v = "'{$r['second']}'";
    $t = "clock_timestamp() + interval '1 minute'";

    return [
        'cases.cases' => ["UPDATE cases.cases SET description = :description, description_language = 'en' WHERE id = :case", ['description']],
        'cases.appeals' => ["INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language, appellate_officer_id, decision, decided_at, decision_reasons, decision_language) VALUES (:case, 'unfair', :grounds, 'en', {$u}, 'dismissed', {$t}, :decision_reasons, 'en')", ['grounds', 'decision_reasons']],
        'cases.category_changes' => ["INSERT INTO cases.category_changes (case_id, from_category_id, to_category_id, changed_by, changed_role, reason) VALUES (:case, NULL, '{$r['category']}', {$u}, 'supervisor', :reason)", ['reason']],
        'cases.case_answers' => ["INSERT INTO cases.case_answers (case_id, question_key, value, language) VALUES (:case, 'what.happened', to_jsonb(CAST(:value AS text)), 'en')", ['value']],
        'cases.case_links' => ["INSERT INTO cases.case_links (case_id, linked_case_id, reason, created_by, removed_by, removed_at, remove_reason) VALUES (:case, '{$r['other']}', :reason, {$u}, {$v}, {$t}, :remove_reason)", ['reason', 'remove_reason']],
        'cases.case_parties' => ["INSERT INTO cases.case_parties (case_id, office_id, added_by, added_by_citizen, added_role, official_hint, removed_by, removed_at, remove_reason) VALUES (:case, '{$r['office']}', NULL, true, 'citizen', :official_hint, {$v}, {$t}, :remove_reason)", ['official_hint', 'remove_reason']],
        'cases.case_text_translations' => ["INSERT INTO cases.case_text_translations (request_id, case_id, translated_by, text) VALUES ('{$r['request']}', :case, {$u}, :text)", ['text']],
        'cases.conflict_declarations' => ["INSERT INTO cases.conflict_declarations (case_id, staff_id, reason, cleared_by, cleared_at, clear_reason) VALUES (:case, {$u}, :reason, {$v}, {$t}, :clear_reason)", ['reason', 'clear_reason']],
        'cases.duplicate_suspicions' => ["INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role, cleared_by, cleared_at, cleared_role, clear_reason) VALUES (:case, '{$r['other']}', :reason, {$u}, 'triage_officer', {$v}, {$t}, 'triage_officer', :clear_reason)", ['reason', 'clear_reason']],
        'cases.early_closures' => ["INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, closed_by, closed_at, citizen_explanation, explanation_locale) VALUES (:case, 'not_accepted', 'out_of_mandate', {$u}, {$t}, :citizen_explanation, 'en')", ['citizen_explanation']],
        'cases.help_requests' => ["INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, due_on, asked_by, asked_role, question, status, reply, closed_by, closed_at, closed_role) VALUES (:case, '{$r['office']}', '{$r['office2']}', current_date, {$u}, 'case_officer', :question, 'answered', :reply, {$v}, {$t}, 'case_officer')", ['question', 'reply']],
        'cases.hold_requests' => ["INSERT INTO cases.hold_requests (case_id, reason_code, language, review_on, requested_by, public_reason, decision, decided_at, decided_by, decline_reason) VALUES (:case, 'court_case', 'en', current_date, {$u}, :public_reason, 'declined', {$t}, {$v}, :decline_reason)", ['public_reason', 'decline_reason']],
        'cases.internal_notes' => ["INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language) VALUES (:case, {$u}, 'case_officer', :body, 'en')", ['body']],
        'cases.letters' => ["INSERT INTO cases.letters (case_id, kind, occasion_at, status, locale, content, content_sha256, verify_code, issued_at, reissue_of, requested_by, reissue_reason) VALUES (:case, 't12', {$t}, 'issued', 'en', jsonb_build_object('body', CAST(:content AS text)), repeat('a', 64), repeat('A', 20), {$t}, '{$r['letter']}', {$u}, :reissue_reason)", ['content', 'reissue_reason']],
        'cases.no_response_requests' => ["INSERT INTO cases.no_response_requests (case_id, requested_by, decision, decided_at, decided_by, decline_reason) VALUES (:case, {$u}, 'declined', {$t}, {$v}, :decline_reason)", ['decline_reason']],
        'cases.officer_handovers' => ["INSERT INTO cases.officer_handovers (case_id, from_assignment_id, to_assignment_id, handed_by, handed_role, reason) VALUES (:case, '{$r['from']}', '{$r['to']}', {$u}, 'supervisor', :reason)", ['reason']],
        'cases.ratings' => ["INSERT INTO cases.ratings (case_id, score, comment, comment_language) VALUES (:case, 2, :comment, 'en')", ['comment']],
        'cases.resolution_proposals' => ["INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, citizen_explanation, explanation_locale, corrective_action) VALUES (:case, 'remedied', {$u}, :citizen_explanation, 'en', :corrective_action)", ['citizen_explanation', 'corrective_action']],
        'cases.sensitivity_changes' => ["INSERT INTO cases.sensitivity_changes (case_id, from_sensitivity, to_sensitivity, changed_by, changed_role, reason) VALUES (:case, 'normal', 'sensitive', {$u}, 'supervisor', :reason)", ['reason']],
        'cases.tasks' => ["INSERT INTO cases.tasks (case_id, kind, assignee_staff_id, due_on, created_by, created_role, title, place, status, outcome, closed_by, closed_at, closed_role) VALUES (:case, 'field_visit', {$u}, current_date, {$v}, 'case_officer', :title, :place, 'done', :outcome, {$v}, {$t}, 'case_officer')", ['title', 'place', 'outcome']],
        'cases.urgency_changes' => ["INSERT INTO cases.urgency_changes (case_id, urgent, changed_by, changed_role, reason) VALUES (:case, true, {$u}, 'supervisor', :reason)", ['reason']],
        'ai.suggestions' => ["INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output) VALUES (:case, 'redaction', 'en', 'synthetic-model', '1', repeat('b', 64), jsonb_build_object('text', CAST(:output AS text)))", ['output']],
        'identity.unseal_requests' => ["INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis) VALUES (:case, {$u}, 'investigation', :reason, :legal_basis)", ['reason', 'legal_basis']],
        'messaging.messages' => ["INSERT INTO messaging.messages (thread_id, case_id, author_kind, body, language) VALUES ('{$r['thread']}', :case, 'citizen', :body, 'en')", ['body']],
        'sla.interim_replies' => ["INSERT INTO sla.interim_replies (case_id, clock_id, reason_code, new_due_date, sent_by, explanation, explanation_language) VALUES (:case, '{$r['clock']}', 'waiting_other_office', current_date, {$u}, :explanation, 'en')", ['explanation']],
        'sla.policy_changes' => ["INSERT INTO sla.policy_changes (case_id, from_version_id, to_version_id, confirmed_by, confirmed_role, reason) VALUES (:case, '{$r['version']}', '{$r['version2']}', {$u}, 'supervisor', :reason)", ['reason']],
    ];
}

/** Columns the rule finds that hold no one's words: model names and scanner findings. */
const RTX_KEPT = ['ai.suggestions.model', 'ai.suggestions.model_version', 'evidence.evidence_items.scan_finding'];

function rtxMark(string $column): string
{
    return "rtx-mark {$column}";
}

/**
 * Free text, by the schema's own rule: a jsonb column, or a text column
 * with a length check, in cases.cases or in a table with a case_id.
 *
 * @return list<string>
 */
function rtxFreeTextColumns(): array
{
    return array_map(fn (object $row): string => $row->col, DB::select(<<<'SQL'
        SELECT n.nspname || '.' || k.relname || '.' || a.attname AS col
        FROM pg_attribute a
        JOIN pg_class k ON k.oid = a.attrelid
        JOIN pg_namespace n ON n.oid = k.relnamespace
        WHERE a.attnum > 0 AND NOT a.attisdropped AND k.relkind IN ('r', 'p') AND NOT k.relispartition
          AND n.nspname NOT IN ('audit', 'pg_catalog', 'information_schema', 'pg_toast')
          AND n.nspname NOT LIKE 'pg_temp%'
          AND ((n.nspname = 'cases' AND k.relname = 'cases')
               OR EXISTS (SELECT 1 FROM pg_attribute x WHERE x.attrelid = k.oid AND x.attname = 'case_id' AND NOT x.attisdropped))
          AND (a.atttypid = 'jsonb'::regtype
               OR (a.atttypid = 'text'::regtype AND EXISTS (
                   SELECT 1 FROM pg_constraint co
                   WHERE co.conrelid = k.oid AND co.contype = 'c' AND a.attnum = ANY (co.conkey)
                     AND pg_get_constraintdef(co.oid) LIKE '%char_length(%' || a.attname || '%')))
        ORDER BY 1
        SQL));
}

/**
 * The marks still found in any row of any table, as "schema.table: column".
 *
 * @param  list<string>  $columns
 * @return list<string>
 */
function rtxFound(array $columns): array
{
    $tables = DB::select(<<<'SQL'
        SELECT n.nspname AS s, k.relname AS t
        FROM pg_class k JOIN pg_namespace n ON n.oid = k.relnamespace
        WHERE k.relkind IN ('r', 'p') AND NOT k.relispartition
          AND n.nspname NOT IN ('pg_catalog', 'information_schema', 'pg_toast')
          AND n.nspname NOT LIKE 'pg_temp%'
        ORDER BY 1, 2
        SQL);
    $found = [];
    foreach ($tables as $table) {
        foreach ($columns as $column) {
            if (DB::scalar("SELECT EXISTS (SELECT 1 FROM \"{$table->s}\".\"{$table->t}\" r WHERE r::text LIKE ?)", ['%'.rtxMark($column).'%']) === true) {
                $found[] = "{$table->s}.{$table->t}: {$column}";
            }
        }
    }

    return $found;
}

beforeEach(function () {
    $this->case = $this->case('HR-2019-RTX01', null);
});

it('lists every free-text column of a table about a case', function () {
    $listed = [...RTX_KEPT];
    foreach (rtxRows() as $table => [, $columns]) {
        foreach ($columns as $column) {
            $listed[] = "{$table}.{$column}";
        }
    }
    sort($listed);

    expect(rtxFreeTextColumns())->toBe($listed);
});

it('leaves none of their text in any table once the case is reduced to a tombstone', function () {
    $staff = $this->staff('Staff Rtx');
    $office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RTX', 'Synthetic office') RETURNING id");
    $version = (string) DB::scalar('SELECT id FROM sla.sla_policy_versions ORDER BY id LIMIT 1');
    $insert = fn (string $sql, array $bindings = []): string => (string) DB::scalar($sql.' RETURNING id', $bindings);

    $columns = [];
    DB::statement('SET LOCAL session_replication_role = replica');
    $refs = [
        'staff' => $staff,
        'second' => $this->staff('Second Rtx'),
        'office' => $office,
        'office2' => (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RTX2', 'Synthetic office two') RETURNING id"),
        'other' => $this->case('HR-2019-RTX02', null),
        'request' => $insert("INSERT INTO cases.translation_requests (case_id, source_kind, source_id, source_language, target_locale, requested_by, requested_role) VALUES (?, 'case_description', ?, 'en', 'am', ?, 'case_officer')", [$this->case, $this->case, $staff]),
        'from' => $insert("INSERT INTO cases.assignments (case_id, office_id, ended_at) VALUES (?, ?, clock_timestamp() + interval '1 minute')", [$this->case, $office]),
        'to' => $insert('INSERT INTO cases.assignments (case_id, office_id) VALUES (?, ?)', [$this->case, $office]),
        'thread' => $insert('INSERT INTO messaging.threads (case_id) VALUES (?)', [$this->case]),
        'clock' => (string) DB::scalar('SELECT id FROM sla.case_clocks WHERE case_id = ? ORDER BY started_at LIMIT 1', [$this->case]),
        'version' => $version,
        'version2' => (string) DB::scalar('SELECT id FROM sla.sla_policy_versions WHERE id <> ? ORDER BY id LIMIT 1', [$version]),
        'letter' => $insert("INSERT INTO cases.letters (case_id, kind, occasion_at) VALUES (?, 't12', now() - interval '1 day')", [$this->case]),
        'category' => (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('rtx_category', 'Synthetic category') RETURNING id"),
    ];
    foreach (rtxRows($refs) as $table => [$sql, $names]) {
        $bindings = ['case' => $this->case];
        foreach ($names as $name) {
            $bindings[$name] = rtxMark("{$table}.{$name}");
            $columns[] = "{$table}.{$name}";
        }
        DB::statement($sql, $bindings);
    }
    DB::statement('SET LOCAL session_replication_role = origin');

    // Every mark is in place before the run.
    expect(count(rtxFound($columns)))->toBe(count($columns));

    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() - interval '6 years', state_changed_at = now() - interval '6 years' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(app(ApplyRetention::class)->handle()['cases'])->toBe(1)
        ->and(DB::scalar('SELECT tombstoned_at IS NOT NULL FROM cases.cases WHERE id = ?', [$this->case]))->toBeTrue()
        ->and(rtxFound($columns))->toBe([]);
});
