<?php

namespace App\Actions\Intake;

use App\Domain\Intake\DeskDisplayNotFound;
use App\Domain\Intake\DeskDisplayRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Crypto\DisplayCode;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * An administrator registers, lists and retires the citizen displays of
 * the walk-in points (C14; ADR-0030, proposed; issue #623; Q184). A
 * registration makes a one-time enrolment code; the code is returned once,
 * to be shown to that administrator, and only its SHA-256 is stored. The
 * rules are in intake.register_desk_display, intake.retire_desk_display and
 * intake.list_desk_displays.
 */
final class ManageDeskDisplays
{
    public const STEP_UP_REGISTER = 'intake.display_register';

    public const STEP_UP_RETIRE = 'intake.display_retire';

    /**
     * Every display, those not retired first, newest first.
     *
     * @return list<array{id: string, walk_in_point_id: string, name: string, state: 'enrolled'|'waiting_for_enrolment'|'code_expired'|'retired', registered_at: string, enrolled_at: ?string, last_seen_on: ?string, retired_at: ?string}>
     */
    public function list(StaffUser $administrator): array
    {
        /** @var list<object{id: string, walk_in_point_id: string, name: string, state: 'enrolled'|'waiting_for_enrolment'|'code_expired'|'retired', registered_at: string, enrolled_at: ?string, last_seen_on: ?string, retired_at: ?string}> $rows */
        $rows = $this->run($administrator, self::STEP_UP_REGISTER, fn (): array => DB::select(
            "SELECT id, walk_in_point_id, name, state,
                    to_char(registered_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS registered_at,
                    to_char(enrolled_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS enrolled_at,
                    to_char(last_seen_on, 'YYYY-MM-DD') AS last_seen_on,
                    to_char(retired_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') AS retired_at
               FROM intake.list_desk_displays()",
        ));

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'walk_in_point_id' => $row->walk_in_point_id,
            'name' => $row->name,
            'state' => $row->state,
            'registered_at' => $row->registered_at,
            'enrolled_at' => $row->enrolled_at,
            'last_seen_on' => $row->last_seen_on,
            'retired_at' => $row->retired_at,
        ], $rows);
    }

    /**
     * Registers a display for an active walk-in point, with a fresh step-up.
     *
     * @return array{id: string, code: string} the code is shown once and kept nowhere
     *
     * @throws DeskDisplayRefused|DeskDisplayNotFound|StepUpRequired|InvalidArgumentException
     */
    public function register(StaffUser $administrator, string $walkInPointId, string $name, ?string $sourceIp): array
    {
        self::uuid($walkInPointId, 'No such walk-in location.');
        $code = DisplayCode::make();

        $id = $this->run($administrator, self::STEP_UP_REGISTER, fn (): mixed => DB::scalar(
            "SELECT intake.register_desk_display(?::uuid, ?, decode(?, 'hex'), ?::inet)",
            [$walkInPointId, $name, bin2hex(DisplayCode::hash($code)), $sourceIp],
        ));

        return ['id' => (string) $id, 'code' => $code];
    }

    /**
     * Retires a display, with a fresh step-up: its token stops working and a waiting receipt is wiped.
     *
     * @throws DeskDisplayRefused|DeskDisplayNotFound|StepUpRequired
     */
    public function retire(StaffUser $administrator, string $displayId, ?string $sourceIp): void
    {
        self::uuid($displayId, 'No such display.');

        $this->run($administrator, self::STEP_UP_RETIRE, fn (): array => DB::select(
            'SELECT intake.retire_desk_display(?::uuid, ?::inet)', [$displayId, $sourceIp],
        ));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $query
     * @return T
     */
    private function run(StaffUser $administrator, string $stepUpAction, Closure $query): mixed
    {
        try {
            return StaffContext::run($administrator->id, $query);
        } catch (QueryException $e) {
            throw self::map($e, $stepUpAction);
        }
    }

    private static function map(QueryException $e, string $stepUpAction): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, null)
                : new DeskDisplayRefused('Only an administrator keeps the citizen displays.', previous: $e),
            'P0002' => new DeskDisplayNotFound('No such display, or no such active walk-in location.', previous: $e),
            '55000' => new DeskDisplayRefused('This display is already retired.', previous: $e),
            '22023', '23514' => new InvalidArgumentException('A display needs a name of 1 to 80 characters.', previous: $e),
            default => $e,
        };
    }

    private static function uuid(string $id, string $message): void
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw new DeskDisplayNotFound($message);
        }
    }
}
