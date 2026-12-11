<?php

namespace App\Domain\Messaging;

/**
 * One claimed notice, as messaging.claim_notices gives it (issue #146):
 * what the sender needs to render and send it, and nothing more.
 */
final readonly class Notice
{
    public function __construct(
        public string $id,
        public string $caseId,
        public string $channel,
        public string $templateKey,
        public string $locale,
        public ?string $noticeTag,
        public int $attempts,
    ) {}

    public function discreet(): bool
    {
        return $this->templateKey === 'citizen.notice.discreet';
    }
}
