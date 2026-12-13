<?php

namespace App\Actions\Analytics;

use App\Domain\Analytics\ReportNotFound;
use App\Domain\Analytics\ReportScheduleRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Scheduled reports, part a (staff-console-map.md C19, ScheduleReport;
 * screen-index.md C19; issue #313; Q117). The President's Office viewer
 * schedules a monthly report for the region, and the viewer or an office
 * head schedules one for an office, in one language and one or both
 * formats. The owner keeps a distribution list of staff who can read that
 * scope. The worker builds each month's run as a snapshot of the office
 * scorecards (C18), counts only. The rules are in the analytics.*report*
 * functions.
 */
final class ScheduledReports
{
    public const LOCALES = ['har', 'om', 'am', 'en'];

    public const FORMATS = ['pdf', 'docx'];

    /**
     * The person's own schedules, live ones first, newest first.
     *
     * @return list<array{id: string, office_id: ?string, office_name: ?string, locale: string, formats: list<string>, created_at: string, stopped_at: ?string, recipients: list<array{id: string, name: string}>}>
     */
    public function schedules(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{schedule_id: string, office_id: ?string, office_name: ?string, locale: string, formats: string, created_at: string, stopped_at: ?string, recipient_ids: string, recipient_names: string}> $rows */
            $rows = DB::select(
                'SELECT schedule_id, office_id, office_name, locale, to_json(formats) AS formats, created_at, stopped_at,
                        to_json(recipient_ids) AS recipient_ids, to_json(recipient_names) AS recipient_names
                 FROM analytics.my_report_schedules()',
            );

            $schedules = [];
            foreach ($rows as $row) {
                $ids = self::strings($row->recipient_ids);
                $names = self::strings($row->recipient_names);
                $recipients = [];
                foreach ($ids as $i => $id) {
                    $recipients[] = ['id' => $id, 'name' => $names[$i] ?? ''];
                }
                $schedules[] = [
                    'id' => $row->schedule_id,
                    'office_id' => $row->office_id,
                    'office_name' => $row->office_name,
                    'locale' => $row->locale,
                    'formats' => self::strings($row->formats),
                    'created_at' => $row->created_at,
                    'stopped_at' => $row->stopped_at,
                    'recipients' => $recipients,
                ];
            }

            return $schedules;
        });
    }

    /**
     * Where the person may schedule a report now: the region when they are
     * the President's Office viewer, and the active offices they may
     * schedule for (every one for the viewer, their own for an office
     * head), by name. analytics.schedule_report decides again on each call.
     *
     * @return array{region: bool, offices: array<string, string>}
     */
    public function scopes(StaffUser $user): array
    {
        /** @var list<object{id: ?string, name: ?string, region: bool}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "WITH mine AS (
                 SELECT coalesce(bool_or(a.role = 'president_office_viewer' AND a.scope_kind = 'region'), false) AS region,
                        coalesce(array_agg(a.scope_id) FILTER (WHERE a.role = 'office_head' AND a.scope_kind = 'office'), '{}') AS offices
                   FROM access.role_assignments a
                  WHERE a.staff_user_id = access.current_staff_id()
                    AND now() <@ tstzrange(a.valid_from, a.valid_to)
             )
             SELECT o.id, o.name, m.region
               FROM mine m
               LEFT JOIN directory.offices o ON o.active AND (m.region OR o.id = ANY (m.offices))
              ORDER BY o.name, o.id",
        ));

        $offices = [];
        foreach ($rows as $row) {
            if ($row->id !== null) {
                $offices[$row->id] = (string) $row->name;
            }
        }

        return ['region' => $rows !== [] && $rows[0]->region, 'offices' => $offices];
    }

    /**
     * Schedules a monthly report for the region ($officeId null) or one office.
     *
     * @param  list<string>  $formats  'pdf', 'docx' or both
     * @return string the schedule's id
     *
     * @throws ReportScheduleRefused|ReportNotFound|InvalidArgumentException
     */
    public function schedule(StaffUser $user, ?string $officeId, string $locale, array $formats, ?string $sourceIp = null): string
    {
        if ($officeId !== null && ! self::isUuid($officeId)) {
            throw new ReportNotFound('No office has that id.');
        }

        return $this->call($user, fn (): string => (string) DB::scalar(
            'SELECT analytics.schedule_report(?::uuid, ?, ?::text[], ?::inet)',
            [$officeId, $locale, self::formatList($formats), $sourceIp],
        ));
    }

    /**
     * Changes a live schedule's language and formats.
     *
     * @param  list<string>  $formats
     *
     * @throws ReportScheduleRefused|ReportNotFound|InvalidArgumentException
     */
    public function change(StaffUser $owner, string $scheduleId, string $locale, array $formats, ?string $sourceIp = null): void
    {
        $this->requireUuid($scheduleId);
        $list = self::formatList($formats);
        $this->call($owner, fn () => DB::select(
            'SELECT analytics.change_report_schedule(?::uuid, ?, ?::text[], ?::inet)',
            [$scheduleId, $locale, $list, $sourceIp],
        ));
    }

    /**
     * Stops a schedule; a stopped one never changes again.
     *
     * @throws ReportScheduleRefused|ReportNotFound
     */
    public function stop(StaffUser $owner, string $scheduleId, ?string $sourceIp = null): void
    {
        $this->requireUuid($scheduleId);
        $this->call($owner, fn () => DB::select('SELECT analytics.stop_report_schedule(?::uuid, ?::inet)', [$scheduleId, $sourceIp]));
    }

    /**
     * @throws ReportScheduleRefused|ReportNotFound|InvalidArgumentException
     */
    public function addRecipient(StaffUser $owner, string $scheduleId, string $staffId, ?string $sourceIp = null): void
    {
        $this->requireUuid($scheduleId);
        if (! self::isUuid($staffId)) {
            throw new InvalidArgumentException('A recipient must be able to read the report\'s scope themselves.');
        }
        $this->call($owner, fn () => DB::select(
            'SELECT analytics.add_report_recipient(?::uuid, ?::uuid, ?::inet)',
            [$scheduleId, $staffId, $sourceIp],
        ));
    }

    /**
     * @throws ReportScheduleRefused|ReportNotFound
     */
    public function removeRecipient(StaffUser $owner, string $scheduleId, string $staffId, ?string $sourceIp = null): void
    {
        $this->requireUuid($scheduleId);
        if (! self::isUuid($staffId)) {
            throw new ReportNotFound('That person is not on the distribution list.');
        }
        $this->call($owner, fn () => DB::select(
            'SELECT analytics.remove_report_recipient(?::uuid, ?::uuid, ?::inet)',
            [$scheduleId, $staffId, $sourceIp],
        ));
    }

    /**
     * The runs the person reads now, newest month first: their own
     * schedules' runs (skipped ones too) and the built runs they receive.
     *
     * @return list<array{id: string, schedule_id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: list<string>, status: string, built_at: string, owned: bool}>
     */
    public function reports(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{run_id: string, schedule_id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: string, status: string, built_at: string, owned: bool}> $rows */
            $rows = DB::select(
                'SELECT run_id, schedule_id, office_id, office_name, month::text AS month, locale, to_json(formats) AS formats,
                        status, built_at, owned
                 FROM analytics.my_reports()',
            );

            return array_map(fn (object $row): array => [
                'id' => $row->run_id,
                'schedule_id' => $row->schedule_id,
                'office_id' => $row->office_id,
                'office_name' => $row->office_name,
                'month' => $row->month,
                'locale' => $row->locale,
                'formats' => self::strings($row->formats),
                'status' => $row->status,
                'built_at' => $row->built_at,
                'owned' => $row->owned,
            ], $rows);
        });
    }

    /**
     * One built report with its snapshot: per office, the C18 figures for
     * the month (null when hidden) and the corrective-action counts.
     *
     * @return array{id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: list<string>, built_at: string, body: array<string, mixed>}
     *
     * @throws ReportNotFound
     */
    public function open(StaffUser $user, string $runId): array
    {
        if (! self::isUuid($runId)) {
            throw new ReportNotFound('No report has that id.');
        }

        /** @var list<object{run_id: string, office_id: ?string, office_name: ?string, month: string, locale: string, formats: string, built_at: string, body: string}> $rows */
        $rows = $this->call($user, fn (): array => DB::select(
            'SELECT run_id, office_id, office_name, month::text AS month, locale, to_json(formats) AS formats, built_at, body
             FROM analytics.report_run(?::uuid)',
            [$runId],
        ), 'No report has that id.');
        $row = $rows[0];

        /** @var array<string, mixed> $body */
        $body = json_decode($row->body, true, flags: JSON_THROW_ON_ERROR);

        return [
            'id' => $row->run_id,
            'office_id' => $row->office_id,
            'office_name' => $row->office_name,
            'month' => $row->month,
            'locale' => $row->locale,
            'formats' => self::strings($row->formats),
            'built_at' => $row->built_at,
            'body' => $body,
        ];
    }

    /**
     * @param  list<string>  $formats
     */
    private static function formatList(array $formats): string
    {
        if ($formats === [] || array_diff($formats, self::FORMATS) !== []) {
            throw new InvalidArgumentException('A report needs a language (har, om, am or en) and PDF, DOCX or both.');
        }

        return '{'.implode(',', $formats).'}';
    }

    /**
     * @return list<string>
     */
    private static function strings(string $json): array
    {
        /** @var list<string> $values */
        $values = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $values;
    }

    private function requireUuid(string $scheduleId): void
    {
        if (! self::isUuid($scheduleId)) {
            throw new ReportNotFound('No report schedule has that id.');
        }
    }

    private static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function call(StaffUser $user, Closure $callback, string $notFound = 'No report schedule has that id.'): mixed
    {
        try {
            return StaffContext::run($user->id, $callback);
        } catch (QueryException $e) {
            $message = $e->errorInfo[2] ?? '';

            throw match ($e->getCode()) {
                '42501' => new ReportScheduleRefused('Only the President\'s Office viewer, or an office head for their office, schedules or changes this report.', previous: $e),
                'P0002' => new ReportNotFound(match (true) {
                    str_contains($message, 'no such office') => 'No office has that id.',
                    str_contains($message, 'no such recipient') => 'That person is not on the distribution list.',
                    default => $notFound,
                }, previous: $e),
                '55000' => new ReportScheduleRefused(match (true) {
                    str_contains($message, 'owner always') => 'The owner always receives the report.',
                    default => 'This report schedule is stopped.',
                }, previous: $e),
                '23505' => new ReportScheduleRefused(str_contains($message, 'report_recipients')
                    ? 'That person is already on the distribution list.'
                    : 'You already have a live report for this scope; change it instead.', previous: $e),
                '22023' => new InvalidArgumentException(str_contains($message, 'recipient')
                    ? 'A recipient must be able to read the report\'s scope themselves.'
                    : 'Give a new language or new formats.', previous: $e),
                '23514' => new InvalidArgumentException('A report needs a language (har, om, am or en) and PDF, DOCX or both.', previous: $e),
                default => $e,
            };
        }
    }
}
