<?php

namespace App\Actions\Citizen;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The citizen's notice choices for a case, with the case's proof (screen
 * A26; issue #144). The rules are in citizen.notice_preferences and
 * citizen.set_notice_preferences (issue #141): every channel is off until
 * chosen, SMS and email need a sealed contact for the case, and discreet
 * mode follows the case's sensitivity until the citizen chooses. No answer
 * names a contact.
 */
final class NoticeChoices
{
    public const CHANNELS = ['sms', 'email', 'push'];

    /**
     * @return array{channels: list<string>, discreet: bool, available: list<string>}
     *
     * @throws CaseNotFound for an unknown case or a proof that does not open it, alike
     */
    public function get(string $caseId, string $proof): array
    {
        /** @var object{channels: string, discreet: bool, available: string}|null $row */
        $row = $this->run(fn (): ?object => DB::selectOne(
            'SELECT array_to_json(channels) AS channels, discreet, array_to_json(available) AS available FROM citizen.notice_preferences(?::uuid, ?)',
            [$caseId, $proof],
        ));
        if ($row === null) {
            throw new CaseNotFound('No such case.');
        }

        return [
            'channels' => self::list($row->channels),
            'discreet' => $row->discreet,
            'available' => self::list($row->available),
        ];
    }

    /**
     * Sets the channels and, when given, discreet mode; null keeps it.
     * Queued notices the new choice no longer allows are cancelled.
     *
     * @param  list<string>  $channels
     * @return array{channels: list<string>, discreet: bool, available: list<string>}
     *
     * @throws CaseNotFound|InvalidArgumentException for a channel this case cannot use
     */
    public function set(string $caseId, string $proof, array $channels, ?bool $discreet): array
    {
        $this->run(fn (): array => DB::select(
            'SELECT citizen.set_notice_preferences(?::uuid, ?, ?::text[], ?)',
            [$caseId, $proof, '{'.implode(',', $channels).'}', $discreet],
        ));

        return $this->get($caseId, $proof);
    }

    /**
     * @return list<string>
     */
    private static function list(string $json): array
    {
        /** @var list<string> $values */
        $values = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $values;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $call
     * @return T
     */
    private function run(\Closure $call): mixed
    {
        try {
            return DB::transaction($call);
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'notice_preferences');
        }
    }
}
