<?php

namespace App\Adapters\NoticeGateway;

use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\NoticeMessage;
use App\Ports\NoticeGateway;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Message;

/**
 * Email notices through the configured mailer, an in-country mail server
 * (notifications.md §2). Plain text only. A discreet notice comes from a
 * neutral sender name, "Harari Service" (notifications.md §3; Q37
 * working assumption). The subject is the text itself: no other words,
 * unless the message gives its own (a staff invitation, Q225).
 */
final class MailNoticeGateway implements NoticeGateway
{
    public const NAME_GENERIC = 'Harari GMS';

    public const NAME_DISCREET = 'Harari Service';

    public function __construct(private readonly Mailer $mailer, private readonly string $fromAddress) {}

    public function provider(): string
    {
        return 'mail';
    }

    public function send(NoticeMessage $message): DeliveryResult
    {
        $sent = $this->mailer->raw($message->text, function (Message $mail) use ($message): void {
            $mail->from($this->fromAddress, $message->discreet ? self::NAME_DISCREET : self::NAME_GENERIC)
                ->to($message->to)
                ->subject($message->subject ?? $message->text);
            $mail->getSymfonyMessage()->getHeaders()->addTextHeader('X-GMS-Reference', $message->reference);
        });

        return $sent === null ? DeliveryResult::failed('mail_not_sent') : DeliveryResult::accepted($sent->getMessageId());
    }
}
