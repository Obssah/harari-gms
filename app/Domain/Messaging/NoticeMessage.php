<?php

namespace App\Domain\Messaging;

/**
 * One rendered notice to one contact. The text is content-free by rule
 * (notifications.md §1, §5); the contact is opened only to send this and
 * is never kept or logged. A subject, for email, replaces the text as the
 * subject line; only a staff invitation gives one, so its link stays out
 * of the subject (Q225).
 */
final readonly class NoticeMessage
{
    public function __construct(
        public string $reference,
        #[\SensitiveParameter] public string $to,
        public string $text,
        public bool $discreet,
        public ?string $subject = null,
    ) {}
}
