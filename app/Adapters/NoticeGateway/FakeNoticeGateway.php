<?php

namespace App\Adapters\NoticeGateway;

use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\NoticeMessage;
use App\Ports\NoticeGateway;
use RuntimeException;

/**
 * Tests and staging: keeps what it was given in memory, and answers as
 * told. Staging holds synthetic contacts only.
 */
final class FakeNoticeGateway implements NoticeGateway
{
    /** @var list<NoticeMessage> */
    public array $sent = [];

    /** @var list<DeliveryResult|RuntimeException> answers to give, in order; then accepted */
    public array $answers = [];

    public function provider(): string
    {
        return 'fake';
    }

    public function send(NoticeMessage $message): DeliveryResult
    {
        $this->sent[] = $message;
        $answer = array_shift($this->answers) ?? DeliveryResult::accepted('fake-'.count($this->sent));

        if ($answer instanceof RuntimeException) {
            throw $answer;
        }

        return $answer;
    }
}
