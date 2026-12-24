<?php

namespace App\Actions\Citizen;

use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use Illuminate\Support\Facades\DB;

/**
 * What the citizen site offers by SMS follows the SMS pause on the staff
 * site's Channels page (D16; issue #1108; Q100), through citizen.sms_open.
 * While an administrator has paused SMS, the site offers no sign-in by a
 * phone code, no receipt copy by SMS and no SMS for a case's updates, and
 * refuses them, so no citizen waits for a text that will not come. Email,
 * sign-in with a password (ADR-0046) and the receipt code and PIN are
 * unchanged. Asked once per instance.
 */
final class CitizenChannels
{
    private ?bool $smsOpen = null;

    private ?bool $emailOpen = null;

    public function smsOpen(): bool
    {
        return $this->smsOpen ??= DB::scalar('SELECT citizen.sms_open()') === true;
    }

    /**
     * @throws ChannelPaused while SMS is paused
     */
    public function assertSmsOpen(): void
    {
        if (! $this->smsOpen()) {
            throw new ChannelPaused('An administrator has paused sms; the citizen site sends nothing by it.');
        }
    }

    /** Whether email is open: not paused on the Channels page (citizen.email_open; ADR-0046; issue #1127). */
    public function emailOpen(): bool
    {
        return $this->emailOpen ??= DB::scalar('SELECT citizen.email_open()') === true;
    }

    /**
     * @throws ChannelPaused while email is paused: no code by e-mail is promised
     */
    public function assertEmailOpen(): void
    {
        if (! $this->emailOpen()) {
            throw new ChannelPaused('An administrator has paused email; the citizen site sends no code by it.');
        }
    }

    /**
     * The channels a citizen may choose for a receipt copy or for updates.
     *
     * @return list<string>
     */
    public function contactChannels(): array
    {
        return $this->smsOpen() ? ContactAddress::CHANNELS : array_values(array_diff(ContactAddress::CHANNELS, ['sms']));
    }

    /**
     * Whether $channel is SMS while SMS is paused. Asks the database only
     * for SMS, so a form without it is checked as before.
     */
    public function refuses(?string $channel): bool
    {
        return $channel === 'sms' && ! $this->smsOpen();
    }

    /**
     * Whether there is any way to sign in on the web. Always, since an
     * account has a password (ADR-0046; issue #1118): before that it was a
     * phone code or Fayda, and the links went away with SMS.
     */
    public function signInOffered(): bool
    {
        return true;
    }
}
