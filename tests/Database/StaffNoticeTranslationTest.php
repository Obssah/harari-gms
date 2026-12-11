<?php

use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Translator queue items in the staff notification centre (issue #212;
| notifications.md §6; Q66, Q74). Synthetic staff, cases and texts only;
| the "Harari" texts are placeholders, not real translations.
*/

const STN_OFFICE = '00000000-0000-7000-8000-000000000de1';

function stnTranslator(string $name, string $locale): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', ?, ?, ?)",
        [$id, $locale, test()->granter, test()->approver],
    );

    return $id;
}

function stnCase(string $reference, string $language = 'har'): string
{
    $id = test()->case($reference, STN_OFFICE);
    DB::update("UPDATE cases.cases SET description = 'Synthetic placeholder: the clinic opens late.', description_language = ? WHERE id = ?", [$language, $id]);

    return $id;
}

/** A request to translate $case's description into $target, made $daysAgo days ago, done if $done. */
function stnRequest(string $case, string $target = 'am', int $daysAgo = 0, bool $done = false): string
{
    return (string) DB::scalar(
        "INSERT INTO cases.translation_requests (case_id, source_kind, source_id, source_language, target_locale, requested_by, requested_role, requested_at, done_at)
         SELECT c.id, 'case_description', c.id, c.description_language, ?, ?, 'case_officer', r.at, CASE WHEN ? THEN r.at END
         FROM cases.cases c, (SELECT now() - make_interval(days => ?) AS at) r WHERE c.id = ?
         RETURNING id",
        [$target, test()->officer, $done, $daysAgo, $case],
    );
}

/** @return list<string> "kind case reference" of $staffId's items through the staff role, with "-" for none */
function stnItems(string $staffId): array
{
    return test()->asRole('gms_staff', $staffId, fn (): array => array_map(
        fn (object $r): string => $r->kind.' '.($r->case_id ?? '-').' '.($r->reference ?? '-'),
        DB::select("SELECT kind, case_id, reference FROM messaging.staff_notice_items((now() AT TIME ZONE 'Africa/Addis_Ababa')::date) ORDER BY at, kind"),
    ));
}

/** Queues $staffId's alert tomorrow at 07:30 in Harar, with a choice of $cadence; returns "status count". */
function stnQueue(string $staffId, string $cadence = 'daily', string $at = "((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa'"): string
{
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', ?, 'am') ON CONFLICT (staff_user_id) DO NOTHING",
        [$staffId, $cadence],
    );
    DB::scalar("SELECT messaging.queue_staff_alerts_at({$at})");
    $row = DB::selectOne('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at DESC, id DESC LIMIT 1', [$staffId]);

    return $row === null ? 'none' : "{$row->status} {$row->case_count}";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Stn');
    $this->approver = $this->staff('Approver Stn');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'OFF-STN', 'Synthetic office')", [STN_OFFICE]);
    $this->officer = $this->staff('Officer Stn');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$this->officer, STN_OFFICE, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$this->officer, STN_OFFICE]);
    $this->case = stnCase('GMS-2019-008001');
    $this->translator = stnTranslator('Translator Har Stn', 'har');
});

it('lists an open request to a translator of the text\'s language, with no case and no reference', function () {
    stnRequest($this->case);
    $amharic = stnTranslator('Translator Am Stn', 'am');

    expect(stnItems($this->translator))->toBe(['translation_waiting - -'])
        ->and(stnItems($amharic))->toBe([])
        ->and(stnItems($this->officer))->toBe([]);
});

it('lists each open request, however old, and none once done', function () {
    stnRequest($this->case, 'am', 40);
    stnRequest($this->case, 'om', 2, done: true);
    stnRequest(stnCase('GMS-2019-008002'), 'en');

    expect(stnItems($this->translator))->toBe(['translation_waiting - -', 'translation_waiting - -']);
});

it('leaves out a translator excluded from the case, one whose account is disabled, and a text that is gone', function () {
    stnRequest($this->case);
    $excluded = stnTranslator('Excluded Translator Stn', 'har');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded]);
    $disabled = stnTranslator('Disabled Translator Stn', 'har');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled]);
    $empty = stnCase('GMS-2019-008003');
    stnRequest($empty);
    DB::update('UPDATE cases.cases SET description = NULL, description_language = NULL WHERE id = ?', [$empty]);

    expect(stnItems($excluded))->toBe([])
        ->and(stnItems($disabled))->toBe([])
        ->and(stnItems($this->translator))->toBe(['translation_waiting - -']);
});

it('shows it in the centre as a translation waiting, at the time of the request', function () {
    $request = stnRequest($this->case, 'am', 3);
    $list = (new ListStaffNotices)->handle(StaffUser::query()->findOrFail($this->translator));

    expect($list['unread'])->toBe(1)
        ->and($list['items'])->toHaveCount(1)
        ->and($list['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::TranslationWaiting,
            'case_id' => null,
            'reference' => null,
            'level' => null,
            'unread' => true,
        ])
        ->and($list['items'][0]['at'])->toBe((string) DB::scalar('SELECT requested_at::text FROM cases.translation_requests WHERE id = ?', [$request]));
});

it('counts each waiting text as one in a translator\'s daily digest, even once seen', function () {
    stnRequest($this->case, 'am', 1);
    stnRequest($this->case, 'om', 1);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now())', [$this->translator]);

    expect(stnQueue($this->translator))->toBe('queued 2');
});

it('adds the waiting texts to the distinct cases of someone who is also a case officer', function () {
    stnRequest($this->case, 'am');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, 'translator', 'locale', 'har', ?, ?)",
        [$this->officer, $this->granter, $this->approver],
    );
    // Two escalation alerts on one case count once; the officer asked for this translation, but translates Harari too.
    foreach ([1 => ['threshold', 'at_risk'], 2 => ['breach', 'breach_with_reply']] as $level => [$trigger, $reason]) {
        $event = (string) DB::scalar(
            'INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at) VALUES (?, ?, ?, ?, ?, now()) RETURNING id',
            [$this->case, $level - 1, $level, $trigger, $reason],
        );
        DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, ?)', [$event, $this->officer, $level]);
    }

    $kinds = array_count_values(array_map(fn (string $i): string => explode(' ', $i)[0], stnItems($this->officer)));
    ksort($kinds);
    expect($kinds)->toBe(['escalation' => 2, 'translation_waiting' => 1])
        ->and(stnQueue($this->officer))->toBe('queued 2');
});

it('sends an immediate alert for a new request, and not again for the same one', function () {
    stnRequest($this->case, 'am', 1);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now() - interval \'2 days\')', [$this->translator]);
    $at = "now() + interval '1 minute'";

    expect(stnQueue($this->translator, 'immediate', $at))->toBe('queued 1')
        ->and(stnQueue($this->translator, 'immediate', "now() + interval '2 hours'"))->toBe('queued 1')
        ->and((int) DB::scalar('SELECT count(*) FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->translator]))->toBe(1);
});
