<?php

namespace App\Domain\Messaging;

/**
 * What a gateway said about one try (notifications.md §7): accepted is
 * queued at the provider, not delivered. The error code is the
 * provider's, or one of ours; never a text or a contact.
 */
final readonly class DeliveryResult
{
    private function __construct(
        public bool $accepted,
        public ?string $providerMessageId,
        public ?string $errorCode,
    ) {}

    public static function accepted(?string $providerMessageId): self
    {
        return new self(true, $providerMessageId, null);
    }

    public static function failed(string $errorCode, ?string $providerMessageId = null): self
    {
        return new self(false, $providerMessageId, $errorCode);
    }
}
