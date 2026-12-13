<?php

namespace App\Support\Logging;

use Illuminate\Contracts\Log\ContextLogProcessor;
use Monolog\LogRecord;

/**
 * Runs Laravel's context processor, then the scrubber (ADR-0015; threat
 * model TM-1.1). Laravel pushes the context processor onto every channel
 * it builds, stacks and on-demand channels included, and pushes it last,
 * so Monolog runs it first: before the placeholders of a message are
 * filled in and before any handler or formatter sees the record.
 */
final readonly class ScrubbingLogProcessor implements ContextLogProcessor
{
    public function __construct(private ContextLogProcessor $inner) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record = ($this->inner)($record);

        return $record->with(
            message: LogScrubber::message($record->message, $record->context),
            context: LogScrubber::fields($record->context),
            extra: LogScrubber::fields($record->extra),
        );
    }
}
