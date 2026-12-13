<?php

use App\Actions\Cases\CheckExclusions;
use App\Actions\Messaging\ListSystemAlerts;
use App\Domain\Messaging\SystemAlertKind;
use App\Filament\Pages\NotificationsPage;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| System alerts in the staff notification centre (issue #208;
| notifications.md §6; sla-escalation.md §6, §7; Q72). Synthetic staff,
| holidays, shutdowns and notices only.
|
| The fixed time is 1 July 2027, 10:00 in Addis Ababa: Ethiopian year 2019,
| whose next Meskerem 1 is 12 September 2027, so the next year is checked
| from 14 July 2027.
*/

const SYS_AT = '2027-07-01 10:00:00+03';

function sysStaff(string $name, string ...$roles): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return $id;
}

/**
 * The alerts for $staffId at $at, as "kind year/days/channel tries failed @ at" lines.
 *
 * @return list<string>
 */
function sysAlerts(string $staffId, string $at = SYS_AT): array
{
    DB::beginTransaction();
    try {
        DB::select("SELECT set_config('app.staff_id', ?, true), set_config('TimeZone', 'Africa/Addis_Ababa', true)", [$staffId]);
        $rows = DB::select(
            'SELECT kind, at::text AS at, eth_year, days, channel, tries, failed
             FROM messaging.staff_system_alerts_at(?::timestamptz) ORDER BY kind, at, eth_year, channel',
            [$at],
        );
    } finally {
        DB::rollBack();
    }

    return array_map(fn (object $r): string => trim(implode(' ', array_filter(
        [$r->kind, $r->eth_year, $r->days === null ? null : $r->days.'d', $r->channel, $r->tries, $r->failed === null ? null : '/'.$r->failed, '@ '.$r->at],
        fn (mixed $v): bool => $v !== null,
    ))), $rows);
}

function sysHoliday(int $year, string $date, bool $confirmed = true, bool $removed = false): void
{
    DB::insert(
        "INSERT INTO sla.holidays (name_key, gregorian_date, eth_year, entered_by, confirmed_by, confirmed_at, removed_by, removed_at)
         VALUES ('sla.holiday.fasika', ?::date, ?, ?, ?, CASE WHEN ? THEN now() END, ?, CASE WHEN ? THEN now() END)",
        [$date, $year, test()->granter, $confirmed ? test()->approver : null, $confirmed, $removed ? test()->granter : null, $removed],
    );
}

/** A shutdown that started at $from (an SQL time) and was declared $backdatedHours later, ended at $to if given. */
function sysShutdown(string $from, ?string $to = null, int $backdatedHours = 0): void
{
    $head = test()->granter;
    $from = DB::getPdo()->quote((string) DB::scalar("SELECT ({$from})::text"));
    $declared = "({$from}::timestamptz + make_interval(hours => {$backdatedHours}))";
    $id = (string) DB::scalar(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                    VALUES (?, 'sla.shutdown_declare', {$declared}, {$declared} + interval '5 minutes') RETURNING id)
         INSERT INTO sla.shutdown_declarations (kind, declared_by, declared_at, started_at, reason, public_note_key, declare_step_up_id)
         SELECT 'internet', ?, {$declared}, {$from}, 'Synthetic: mobile internet is off.', 'sla.shutdown.internet', g.id FROM g RETURNING id",
        [$head, $head],
    );
    if ($to !== null) {
        $to = DB::getPdo()->quote((string) DB::scalar("SELECT ({$to})::text"));
        DB::update(
            "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at)
                        VALUES (?, 'sla.shutdown_end', {$to}, {$to}::timestamptz + interval '5 minutes') RETURNING id)
             UPDATE sla.shutdown_declarations SET ended_at = {$to}, ended_by = ?, end_recorded_at = {$to},
                    end_reason = 'Synthetic: it is back.', end_step_up_id = (SELECT id FROM g) WHERE id = ?",
            [$head, $head, $id],
        );
    }
}

/** $tries tries on $channel, the first $failed of them failed, each $minutesAgo before SYS_AT. */
function sysAttempts(string $channel, int $tries, int $failed, int $minutesAgo = 10): void
{
    static $n = 0;
    $outbox = (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, status, created_at, available_at)
         VALUES (?, ?, 'citizen.notice.generic', 'om', '{t3}', 'sending', ?::timestamptz - interval '2 hours', ?::timestamptz - interval '2 hours') RETURNING id",
        [test()->case('GMS-2019-0091'.str_pad((string) ++$n, 2, '0', STR_PAD_LEFT), null), $channel, SYS_AT, SYS_AT],
    );
    for ($i = 1; $i <= $tries; $i++) {
        $fail = $i <= $failed;
        DB::insert(
            "INSERT INTO messaging.delivery_attempts (outbox_id, attempt_no, provider, outcome, error_code, created_at)
             VALUES (?, ?, 'test_gateway', ?, ?, ?::timestamptz - make_interval(mins => ?) + make_interval(secs => ?))",
            [$outbox, $i, $fail ? 'failed' : 'accepted', $fail ? 'timeout' : null, SYS_AT, $minutesAgo, $i],
        );
    }
}

/** $count contact reads by the sender, the first at $first (an SQL time) and then one every $everySeconds. */
function sysReads(string $first, int $count, int $everySeconds = 0): void
{
    $outbox = (string) DB::scalar(
        "INSERT INTO messaging.notification_outbox (case_id, channel, template_key, locale, events, status, created_at, available_at)
         VALUES (?, 'sms', 'citizen.notice.generic', 'om', '{t3}', 'sending', ?::timestamptz - interval '2 days', ?::timestamptz - interval '2 days') RETURNING id",
        [test()->case('GMS-2019-0092'.str_pad((string) DB::scalar('SELECT count(*) + 1 FROM messaging.notification_outbox'), 3, '0', STR_PAD_LEFT), null), SYS_AT, SYS_AT],
    );
    DB::insert(
        "INSERT INTO messaging.contact_reads (outbox_id, created_at)
         SELECT ?, ({$first})::timestamptz + make_interval(secs => i * ?) FROM generate_series(0, ? - 1) AS i",
        [$outbox, $everySeconds, $count],
    );
}

/** A file of $bytes uploaded on $case by $actor at $at (an SQL time). */
/**
 * $cases openings of the case workspace by $staffId, $everySeconds apart from $from (an SQL time), each of a
 * different case unless $case is given, put in with the chain trigger off as the audit writer would date them.
 */
function sysViews(string $staffId, int $cases, string $from, int $everySeconds = 60, ?string $case = null, string $action = 'case.viewed'): void
{
    DB::statement('ALTER TABLE audit.events DISABLE TRIGGER events_chain');
    DB::insert(
        "INSERT INTO audit.events (id, occurred_at, actor_kind, actor_ref, actor_role, action, case_id, prev_hash, hash)
         SELECT (SELECT coalesce(max(id), 0) FROM audit.events) + 1 + g, ({$from})::timestamptz + make_interval(secs => g * ?),
                'staff', ?, 'grievance_officer', ?, coalesce(?::uuid, gen_random_uuid()),
                decode(repeat('ab', 32), 'hex'), decode(repeat('ab', 32), 'hex')
         FROM generate_series(0, ? - 1) AS g",
        [$everySeconds, $staffId, $action, $case, $cases],
    );
    DB::statement('ALTER TABLE audit.events ENABLE TRIGGER events_chain');
}

/** The receipt guesses counted in the 5 minutes from $bucket (an SQL time on a 5-minute mark). */
function sysGuesses(string $bucket, int $wrongPins, int $unknown): void
{
    DB::insert(
        "INSERT INTO identity.receipt_guesses (bucket, wrong_pins, unknown_lookups) VALUES (({$bucket})::timestamptz, ?, ?)",
        [$wrongPins, $unknown],
    );
}

function sysUpload(string $case, int $bytes, string $at, string $actor = 'citizen'): void
{
    $item = (string) DB::scalar(
        "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek)
         VALUES (?, 'file', ?, 'p2v1.synthetic', 'application/pdf', ?, decode(repeat('ab', 32), 'hex'), 'evidence-kek', 'synthetic') RETURNING id",
        [$case, bin2hex(random_bytes(32)), $bytes],
    );
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, occurred_at) VALUES (?, 'uploaded', ?, ?, ({$at})::timestamptz)",
        [$item, $actor, $actor === 'staff' ? test()->granter : null],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sys');
    $this->approver = $this->staff('Approver Sys');
    // The current year's calendar, so only what a test leaves out is missing.
    sysHoliday(2019, '2027-05-02');
});

it('tells administrators and content owners when a year has no confirmed movable holiday', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $owner = sysStaff('Content Owner Sys', 'content_owner');
    $officer = sysStaff('Officer Sys', 'case_officer');
    DB::delete('DELETE FROM sla.holidays');

    expect(sysAlerts($admin))->toBe(['holiday_calendar_missing 2019 @ 2026-09-11 00:00:00+03'])
        ->and(sysAlerts($owner))->toBe(['holiday_calendar_missing 2019 @ 2026-09-11 00:00:00+03'])
        ->and(sysAlerts($officer))->toBe([]);

    // The next year from 60 days before its Meskerem 1 (12 September 2027), not before.
    sysHoliday(2019, '2027-05-02');
    expect(sysAlerts($admin, '2027-07-13 23:59:59+03'))->toBe([])
        ->and(sysAlerts($admin, '2027-07-14 00:00:00+03'))->toBe(['holiday_calendar_missing 2020 @ 2027-07-14 00:00:00+03'])
        ->and(sysAlerts($admin, '2027-09-11 23:59:59+03'))->toBe(['holiday_calendar_missing 2020 @ 2027-07-14 00:00:00+03']);

    // On Meskerem 1, 2020 is the current year, and 2021 is far off.
    expect(sysAlerts($admin, '2027-09-12 00:00:00+03'))->toBe(['holiday_calendar_missing 2020 @ 2027-09-12 00:00:00+03']);
});

it('counts only a confirmed movable holiday of that year that was not removed', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $at = '2027-08-01 10:00:00+03';
    $missing = ['holiday_calendar_missing 2020 @ 2027-07-14 00:00:00+03'];

    sysHoliday(2020, '2028-04-16', confirmed: false);
    sysHoliday(2020, '2028-04-17', removed: true);
    DB::insert("INSERT INTO sla.holidays (name_key, eth_month, eth_day, entered_by, confirmed_by, confirmed_at) VALUES ('sla.holiday.meskel', 1, 17, ?, ?, now())", [$this->granter, $this->approver]);
    sysHoliday(2021, '2029-04-08');
    expect(sysAlerts($admin, $at))->toBe($missing);

    sysHoliday(2020, '2028-04-18');
    expect(sysAlerts($admin, $at))->toBe([]);
});

it('reminds the Grievance Office head and deputies each day of a shutdown declared 7 or more days ago', function () {
    $head = sysStaff('Head Sys', 'grievance_office_head');
    $deputy = sysStaff('Deputy Sys', 'shutdown_deputy');
    $admin = sysStaff('Administrator Sys', 'administrator');

    sysShutdown("'".SYS_AT."'::timestamptz - interval '6 days 23 hours 59 minutes'");
    expect(sysAlerts($head))->toBe([]);
    expect(sysAlerts($head, '2027-07-01 10:01:00+03'))->toBe(['shutdown_still_declared 7d @ 2027-07-01 10:01:00+03'])
        ->and(sysAlerts($deputy, '2027-07-03 22:00:00+03'))->toBe(['shutdown_still_declared 9d @ 2027-07-03 10:01:00+03'])
        ->and(sysAlerts($admin, '2027-07-03 22:00:00+03'))->toBe([]);
});

it('counts a backdated shutdown from its start, not from when it was declared', function () {
    $head = sysStaff('Head Sys', 'grievance_office_head');
    sysShutdown("'".SYS_AT."'::timestamptz - interval '7 days'", backdatedHours: 72);

    expect(sysAlerts($head))->toBe(['shutdown_still_declared 7d @ 2027-07-01 10:00:00+03']);
});

it('stops reminding once the shutdown has ended', function () {
    $head = sysStaff('Head Sys', 'grievance_office_head');
    sysShutdown("'".SYS_AT."'::timestamptz - interval '20 days'", "'".SYS_AT."'::timestamptz - interval '1 hour'");

    expect(sysAlerts($head))->toBe([]);
});

it('tells administrators when a quarter or more of at least 10 tries on a channel failed in the past hour', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $head = sysStaff('Head Sys', 'grievance_office_head');

    sysAttempts('sms', 12, 3);
    sysAttempts('email', 9, 9);
    expect(sysAlerts($admin))->toBe(['delivery_failures sms 12 /3 @ 2027-07-01 09:50:03+03'])
        ->and(sysAlerts($head))->toBe([]);

    // A tenth email try, and the email line counts too.
    sysAttempts('email', 1, 0, 5);
    expect(sysAlerts($admin))->toBe([
        'delivery_failures sms 12 /3 @ 2027-07-01 09:50:03+03',
        'delivery_failures email 10 /9 @ 2027-07-01 09:50:09+03',
    ]);
});

it('does not alert below a quarter, or for tries outside the past hour', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');

    sysAttempts('sms', 10, 2);
    sysAttempts('push', 10, 10, 61);
    expect(sysAlerts($admin))->toBe([]);

    // Ten tries that start just inside the hour; the tries after the time do not count.
    sysAttempts('email', 10, 10, 60);
    sysAttempts('email', 5, 5, -1);
    expect(sysAlerts($admin))->toBe(['delivery_failures email 10 /10 @ 2027-07-01 09:00:10+03'])
        ->and(sysAlerts($admin, '2027-07-01 10:00:01+03'))->toBe([]);
});

it('tells the DPO of each exclusion re-check in the past 7 days that repaired a case, and nobody else (threat model §6.8; Q188)', function () {
    $dpo = sysStaff('Dpo Sys', 'dpo');
    $admin = sysStaff('Administrator Sys', 'administrator');
    DB::insert(
        "INSERT INTO cases.exclusion_checks (checked_at, cases_checked, cases_repaired, missing, extra) VALUES
           ('2027-06-24 10:00:00+03', 39, 2, 2, 0), ('2027-06-24 10:00:01+03', 40, 1, 1, 0), ('2027-06-30 02:25:00+03', 41, 0, 0, 0),
           ('2027-07-01 02:25:00+03', 42, 3, 1, 4), ('2027-07-01 10:00:01+03', 42, 2, 2, 0)",
    );
    $drift = fn (string $staffId): array => array_values(array_filter(sysAlerts($staffId), fn (string $line): bool => str_starts_with($line, 'exclusion_drift')));

    expect(sysAlerts($dpo))->toBe(['exclusion_drift 40 /1 @ 2027-06-24 10:00:01+03', 'exclusion_drift 42 /3 @ 2027-07-01 02:25:00+03'])
        ->and($drift($admin))->toBe([])
        ->and(sysAlerts($dpo, '2027-07-08 02:25:00+03'))->toBe(['exclusion_drift 42 /2 @ 2027-07-01 10:00:01+03']);
});

it('shows the DPO a real run that repaired a case, without naming it', function () {
    $dpo = StaffUser::query()->findOrFail(sysStaff('Dpo Sys', 'dpo'));
    $case = $this->case('HR-2026-SYS01', null);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'line_manager')", [$case, $this->granter]);

    app(CheckExclusions::class)->handle();
    $items = (new ListSystemAlerts)->handle($dpo)['items'];
    $cases = (int) DB::scalar('SELECT count(*) FROM cases.cases');

    expect(array_column($items, 'kind'))->toBe([SystemAlertKind::ExclusionDrift])
        ->and($items[0])->toMatchArray(['tries' => $cases, 'failed' => 1, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe("The nightly check repaired the exclusions of 1 of {$cases} cases. The audit log lists them as case.exclusions_repaired.");
});

it('tells administrators and the DPO for 24 hours when the sender read 600 contacts within an hour (threat model §6.7; Q189)', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $dpo = sysStaff('Dpo Sys', 'dpo');
    $head = sysStaff('Head Sys', 'grievance_office_head');

    // One read exactly an hour before 09:30, 598 in between, one at 09:30: the hour up to 09:30 holds 599, as the cap counts.
    sysReads("'2027-07-01 08:30:00+03'", 1);
    sysReads("'2027-07-01 08:31:00+03'", 598, 5);
    sysReads("'2027-07-01 09:30:00+03'", 1);
    expect(sysAlerts($admin))->toBe([])
        ->and(sysAlerts($dpo))->toBe([]);

    // One more a second later reaches 600.
    sysReads("'2027-07-01 09:30:01+03'", 1);
    expect(sysAlerts($admin))->toBe(['contact_reads_capped 601 @ 2027-07-01 09:30:01+03'])
        ->and(sysAlerts($dpo))->toBe(['contact_reads_capped 601 @ 2027-07-01 09:30:01+03'])
        ->and(sysAlerts($head))->toBe([])
        // Reads after the time asked do not count.
        ->and(sysAlerts($admin, '2027-07-01 09:30:00+03'))->toBe([])
        // A day later it still shows, counting only that day's reads, and then it is gone.
        ->and(sysAlerts($admin, '2027-07-02 09:30:00+03'))->toBe(['contact_reads_capped 1 @ 2027-07-01 09:30:01+03'])
        ->and(sysAlerts($admin, '2027-07-02 09:30:01+03'))->toBe([]);

    // Reaching it again later moves the alert on, so it is unread again.
    sysReads("'2027-07-01 10:30:00+03'", 600, 1);
    expect(sysAlerts($admin, '2027-07-01 11:00:00+03'))->toBe(['contact_reads_capped 1201 @ 2027-07-01 10:39:59+03']);
});

it('shows administrators the cap reached by the sender, without naming a case or contact', function () {
    $admin = StaffUser::query()->findOrFail(sysStaff('Administrator Sys', 'administrator'));
    sysReads("now() - interval '50 minutes'", 600, 1);

    $items = array_values(array_filter(
        (new ListSystemAlerts)->handle($admin)['items'],
        fn (array $item): bool => $item['kind'] === SystemAlertKind::ContactReadsCapped,
    ));

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['tries' => 600, 'failed' => null, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe('The notice sender reached its limit of 600 citizen contacts in an hour and stopped until the hour has room. It read 600 contacts in the past 24 hours. The audit log lists each as contact.resolved.');
});

it('tells administrators when citizen uploads since midnight in Addis Ababa reach 90% of the day\'s quota (TM-6.4; Q193, Q196)', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $dpo = sysStaff('Dpo Sys', 'dpo');
    $case = test()->case('GMS-2019-009301', null);

    // Yesterday's uploads and staff uploads do not count.
    sysUpload($case, 104857600, "'2027-06-30 23:59:59+03'");
    sysUpload($case, 104857600, "'2027-07-01 08:00:00+03'", 'staff');
    // 18 files of 100 MiB and one of 45298483 bytes: one byte short of 90% of 2 GiB.
    for ($i = 0; $i < 18; $i++) {
        sysUpload($case, 104857600, "'2027-07-01 00:00:00+03'::timestamptz + make_interval(mins => {$i})");
    }
    sysUpload($case, 45298483, "'2027-07-01 09:00:00+03'");
    expect(sysAlerts($admin))->toBe([]);

    // One byte more reaches it; the alert is dated at that upload and counts the day's citizen files up to the time asked.
    sysUpload($case, 1, "'2027-07-01 09:30:00+03'");
    sysUpload($case, 5, "'2027-07-01 09:45:00+03'");
    expect(sysAlerts($admin))->toBe(['evidence_quota_near 21 @ 2027-07-01 09:30:00+03'])
        ->and(sysAlerts($dpo))->toBe([])
        // Uploads after the time asked do not count.
        ->and(sysAlerts($admin, '2027-07-01 09:29:59+03'))->toBe([])
        // The next day starts again.
        ->and(sysAlerts($admin, '2027-07-02 00:00:00+03'))->toBe([]);
});

it('shows administrators today\'s near quota, without naming a case or file', function () {
    $admin = StaffUser::query()->findOrFail(sysStaff('Administrator Sys', 'administrator'));
    $case = test()->case('GMS-2019-009302', null);
    // From midnight today in Addis Ababa, a second apart, but never after now: the test may run just after midnight.
    $midnight = "date_trunc('day', now() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa'";
    for ($i = 0; $i < 19; $i++) {
        sysUpload($case, 104857600, "least(now(), {$midnight} + make_interval(secs => {$i}))");
    }

    $items = array_values(array_filter(
        (new ListSystemAlerts)->handle($admin)['items'],
        fn (array $item): bool => $item['kind'] === SystemAlertKind::EvidenceQuotaNear,
    ));

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['tries' => 19, 'failed' => null, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe('Citizens uploaded 19 files today, 90% of the day\'s quota. Past the quota, citizens cannot add files until midnight; their cases are not affected. The audit log lists each as evidence.uploaded.');
});

it('tells the DPO when a staff member opens 50 different cases in a day with no usual day to compare (TM-5.4; Q198)', function () {
    $dpo = sysStaff('Dpo Sys', 'dpo');
    $admin = sysStaff('Administrator Sys', 'administrator');
    $officer = test()->staff('Officer Sys');
    $other = test()->staff('Other Sys');
    $case = test()->case('GMS-2019-009303', null);

    // 48 different cases since midnight and one opened ten times make 49; other actions on 20 more do not count: not yet.
    sysViews($officer, 48, "'2027-07-01 00:30:00+03'");
    sysViews($officer, 10, "'2027-07-01 02:00:00+03'", 60, $case);
    sysViews($officer, 20, "'2027-07-01 03:00:00+03'", 60, null, 'case.note_added');
    // Yesterday evening's openings are not today's.
    sysViews($other, 49, "'2027-07-01 05:00:00+03'");
    sysViews($other, 30, "'2027-06-30 23:00:00+03'");
    expect(sysAlerts($dpo))->toBe([]);

    // The 50th different case reaches it; the alert is dated there and names nobody.
    sysViews($officer, 1, "'2027-07-01 09:00:00+03'");
    sysViews($officer, 5, "'2027-07-01 09:40:00+03'");
    expect(sysAlerts($dpo))->toBe(['case_views_unusual 1 /55 @ 2027-07-01 09:00:00+03'])
        ->and(sysAlerts($admin))->toBe([])
        // Openings after the time asked do not count.
        ->and(sysAlerts($dpo, '2027-07-01 08:59:59+03'))->toBe([])
        // The next day starts again.
        ->and(sysAlerts($dpo, '2027-07-02 00:00:00+03'))->toBe([]);
});

it('tells the DPO only when the day is three times the person\'s average over the 7 days before (TM-5.4; Q198)', function () {
    $dpo = sysStaff('Dpo Sys', 'dpo');
    $busy = test()->staff('Busy Sys');
    $new = test()->staff('New Sys');

    // 30 different cases on each of the 7 days before, an average of 30: the line is 90 today.
    for ($day = 1; $day <= 7; $day++) {
        sysViews($busy, 30, "'2027-07-01 08:00:00+03'::timestamptz - interval '{$day} days'");
    }
    // Eight days before is not part of the average.
    sysViews($busy, 700, "'2027-06-23 08:00:00+03'", 1);
    sysViews($busy, 89, "'2027-07-01 00:30:00+03'");
    sysViews($new, 60, "'2027-07-01 01:00:00+03'");
    expect(sysAlerts($dpo))->toBe(['case_views_unusual 1 /60 @ 2027-07-01 01:49:00+03']);

    // The 90th: two people over the line, dated at the later of them.
    sysViews($busy, 1, "'2027-07-01 09:15:00+03'");
    expect(sysAlerts($dpo))->toBe(['case_views_unusual 2 /90 @ 2027-07-01 09:15:00+03']);
});

it('shows the DPO today\'s unusual case openings, without naming the staff member or a case', function () {
    $dpo = StaffUser::query()->findOrFail(sysStaff('Dpo Sys', 'dpo'));
    $officer = test()->staff('Officer Sys');
    // All at midnight today in Addis Ababa, never after now: the test may run just after midnight.
    sysViews($officer, 52, "date_trunc('day', now() AT TIME ZONE 'Africa/Addis_Ababa') AT TIME ZONE 'Africa/Addis_Ababa'", 0);

    $items = array_values(array_filter(
        (new ListSystemAlerts)->handle($dpo)['items'],
        fn (array $item): bool => $item['kind'] === SystemAlertKind::CaseViewsUnusual,
    ));

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['tries' => 1, 'failed' => 52, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe('Staff members over the line today: 1. Each opened at least 50 cases, three times their usual day or more; the most by one person was 52. The audit log lists each opening as case.viewed.');
});

it('tells administrators when receipts are guessed in 5 minutes, with no usual to compare (§6.1 control 5; Q199)', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $dpo = sysStaff('Dpo Sys', 'dpo');

    sysGuesses("'2027-07-01 09:50:00+03'", 12, 7);
    expect(sysAlerts($admin))->toBe([]);

    // 20 in one bucket reaches it; the alert is dated at the bucket.
    sysGuesses("'2027-07-01 09:55:00+03'", 15, 5);
    expect(sysAlerts($admin))->toBe(['receipt_guessing 15 /5 @ 2027-07-01 09:55:00+03'])
        ->and(sysAlerts($dpo))->toBe([])
        // A bucket after the time asked does not count.
        ->and(sysAlerts($admin, '2027-07-01 09:54:59+03'))->toBe([])
        // An hour later it is gone.
        ->and(sysAlerts($admin, '2027-07-01 10:55:00+03'))->toBe([]);
});

it('tells administrators only at five times the usual 5 minutes of the 7 days before (§6.1 control 5; Q199)', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');

    // 20040 guesses in the 7 days up to an hour ago, 2004 buckets: 10 a bucket is usual, so the line is 50.
    sysGuesses("'2027-06-28 10:00:00+03'", 19040, 0);
    sysGuesses("'2027-07-01 09:00:00+03'", 0, 1000);
    // More than 7 days ago is not part of the usual.
    sysGuesses("'2027-06-24 10:00:00+03'", 1000000, 0);
    sysGuesses("'2027-07-01 09:30:00+03'", 30, 19);
    expect(sysAlerts($admin))->toBe([]);

    sysGuesses("'2027-07-01 09:45:00+03'", 25, 25);
    expect(sysAlerts($admin))->toBe(['receipt_guessing 25 /25 @ 2027-07-01 09:45:00+03']);

    // The latest bucket over the line is the one shown, so the alert is unread again.
    sysGuesses("'2027-07-01 09:50:00+03'", 0, 60);
    expect(sysAlerts($admin))->toBe(['receipt_guessing 0 /60 @ 2027-07-01 09:50:00+03']);
});

it('shows administrators the guessing, without a receipt or an address', function () {
    $admin = StaffUser::query()->findOrFail(sysStaff('Administrator Sys', 'administrator'));
    sysGuesses("date_bin('5 minutes', now(), timestamptz '2000-01-01 00:00:00+00')", 20, 3);

    $items = array_values(array_filter(
        (new ListSystemAlerts)->handle($admin)['items'],
        fn (array $item): bool => $item['kind'] === SystemAlertKind::ReceiptGuessing,
    ));

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray(['tries' => 20, 'failed' => 3, 'eth_year' => null, 'days' => null, 'channel' => null, 'unread' => true])
        ->and(NotificationsPage::alertLabel($items[0]))
        ->toBe('Receipts may be being guessed: in the 5 minutes from the time shown, 20 wrong PINs and 3 receipts that do not exist were tried, five times the usual or more. Each receipt locks after 5 wrong PINs; the hosting team can look at the traffic at the edge.');
});

it('shows nothing to a disabled administrator or someone without a staff id', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    DB::delete('DELETE FROM sla.holidays');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$admin]);

    expect(sysAlerts($admin))->toBe([])
        ->and(sysAlerts(''))->toBe([]);
});

it('lets only staff ask for the alerts, and nobody call the version at a given time', function () {
    $callers = fn (string $signature): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_function_privilege(r.rolname, ?, 'EXECUTE') ORDER BY r.rolname",
        [$signature],
    ), 'rolname');

    expect($callers('messaging.staff_system_alerts()'))->toBe(['gms_staff'])
        ->and($callers('messaging.staff_system_alerts_at(timestamptz)'))->toBe([]);
});

it('gives staff their own alerts through the staff role', function () {
    $admin = sysStaff('Administrator Sys', 'administrator');
    $officer = sysStaff('Officer Sys', 'case_officer');
    DB::delete('DELETE FROM sla.holidays');
    $kinds = fn (string $staffId): array => $this->asRole('gms_staff', $staffId, fn (): array => array_column(
        DB::select('SELECT kind FROM messaging.staff_system_alerts()'),
        'kind',
    ));

    expect($kinds($admin))->toBe(['holiday_calendar_missing'])
        ->and($kinds($officer))->toBe([]);
});

it('lists the alerts newest first with the unread ones marked', function () {
    $id = sysStaff('Administrator Head Sys', 'administrator', 'grievance_office_head');
    $user = StaffUser::query()->findOrFail($id);
    DB::delete('DELETE FROM sla.holidays');
    sysHoliday((int) DB::scalar('SELECT cases.ethiopian_year(now()) + 1'), '2030-01-01');
    sysShutdown("now() - interval '8 days 1 hour'");

    $list = (new ListSystemAlerts)->handle($user);
    expect($list['unread'])->toBe(2)
        ->and(array_column($list['items'], 'kind'))->toBe([SystemAlertKind::ShutdownStillDeclared, SystemAlertKind::HolidayCalendarMissing])
        ->and($list['items'][0])->toMatchArray(['days' => 8, 'eth_year' => null, 'channel' => null, 'unread' => true])
        ->and($list['items'][1]['eth_year'])->toBe((int) DB::scalar('SELECT cases.ethiopian_year(now())'));

    // Seen since today's reminder: both read. Seen before it: the reminder is unread again.
    DB::insert("INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now() - interval '30 minutes')", [$id]);
    expect((new ListSystemAlerts)->handle($user)['unread'])->toBe(0);
    DB::update("UPDATE access.staff_notice_reads SET seen_until = now() - interval '2 hours' WHERE staff_user_id = ?", [$id]);
    expect(array_column((new ListSystemAlerts)->handle($user)['items'], 'unread'))->toBe([true, false]);
});
