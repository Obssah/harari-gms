<?php

namespace App\Actions\Config;

use App\Domain\Config\ChannelChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The D16 page (issue #268; notifications.md §2, §7; Q100). An
 * administrator pauses an outside channel at once, with a reason, and
 * resumes it after a fresh step-up; the senders claim nothing on a paused
 * channel. The SMS sender ID and short code are set with a reason and a
 * step-up, for the aggregator adapter (Q13). Telegram stays off (ADR-0016)
 * and there is no USSD.
 */
final class ChannelSettings
{
    public const RESUME_STEP_UP = 'config.channel_resume';

    public const SMS_SENDER_STEP_UP = 'config.channel_sms_sender';

    /**
     * Any staff member may read the settings; they hold no case data.
     *
     * @return list<array{channel: string, paused: bool, sms_sender_id: ?string, sms_short_code: ?string, changed_by_name: ?string, changed_at: ?string}>
     */
    public function list(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{channel: string, paused: bool, sms_sender_id: ?string, sms_short_code: ?string, changed_by_name: ?string, changed_at: ?string}> $rows */
            $rows = DB::select(
                'SELECT c.channel, c.paused, c.sms_sender_id, c.sms_short_code, s.name AS changed_by_name, c.changed_at
                 FROM config.channel_settings c LEFT JOIN access.staff_users s ON s.id = c.changed_by
                 ORDER BY c.channel DESC',
            );

            return array_map(fn (object $r): array => [
                'channel' => $r->channel, 'paused' => (bool) $r->paused, 'sms_sender_id' => $r->sms_sender_id,
                'sms_short_code' => $r->sms_short_code, 'changed_by_name' => $r->changed_by_name, 'changed_at' => $r->changed_at,
            ], $rows);
        });
    }

    /**
     * @return bool false when the channel was already paused
     *
     * @throws ChannelChangeRefused|InvalidArgumentException
     */
    public function pause(StaffUser $administrator, string $channel, string $reason, ?string $sourceIp = null): bool
    {
        return $this->paused($administrator, $channel, true, $reason, $sourceIp);
    }

    /**
     * @return bool false when the channel was not paused
     *
     * @throws ChannelChangeRefused|StepUpRequired|InvalidArgumentException
     */
    public function resume(StaffUser $administrator, string $channel, string $reason, ?string $sourceIp = null): bool
    {
        return $this->paused($administrator, $channel, false, $reason, $sourceIp);
    }

    /**
     * Sets both; an empty value clears one.
     *
     * @return bool false when nothing changed
     *
     * @throws ChannelChangeRefused|StepUpRequired|InvalidArgumentException
     */
    public function setSmsSender(StaffUser $administrator, ?string $senderId, ?string $shortCode, string $reason, ?string $sourceIp = null): bool
    {
        try {
            return StaffContext::run($administrator->id, fn (): bool => (bool) DB::scalar(
                'SELECT config.set_sms_sender(?, ?, ?, ?::inet)',
                [$senderId, $shortCode, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw $this->error($e, self::SMS_SENDER_STEP_UP);
        }
    }

    private function paused(StaffUser $administrator, string $channel, bool $paused, string $reason, ?string $sourceIp): bool
    {
        try {
            return StaffContext::run($administrator->id, fn (): bool => (bool) DB::scalar(
                'SELECT config.set_channel_paused(?, ?, ?, ?::inet)',
                [$channel, $paused, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw $this->error($e, self::RESUME_STEP_UP);
        }
    }

    private function error(QueryException $e, string $stepUpAction): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, null)
                : new ChannelChangeRefused('Only an administrator changes the channel settings.', previous: $e),
            'P0002' => new InvalidArgumentException('Only SMS and email have settings.', previous: $e),
            '22023', '23514', '23502' => new InvalidArgumentException(
                'A change needs a reason of 10 to 2000 characters; a sender ID has 3 to 11 letters, digits or spaces with at least one letter, and a short code 3 to 6 digits.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
