<?php

namespace App\Ports;

use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\NoticeMessage;

/**
 * One outside channel for citizen notices (notifications.md §2, §7): an
 * SMS aggregator or the mail server. The notice id goes to the provider
 * as the client reference, so a retry never sends twice.
 *
 * A provider's refusal is a failed result, not an exception. The sender
 * records an exception as a failed try too.
 */
interface NoticeGateway
{
    /**
     * The provider's name for the delivery record: lower case, digits and
     * underscores, at most 40 characters.
     */
    public function provider(): string;

    public function send(NoticeMessage $message): DeliveryResult;
}
