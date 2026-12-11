<?php

namespace App\Domain\Messaging;

/**
 * One rendered notice to one contact. The text is content-free by rule
 * (notifications.md §1, §5); the contact is opened only to send this and
 * is never kept or logged.
 */
final readonly class NoticeMessage
{
    public function __construct(
        public string $reference,
        #[\SensitiveParameter] public string $to,
        public string $text,
        public bool $discreet,
    ) {}
}
