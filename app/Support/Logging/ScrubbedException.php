<?php

namespace App\Support\Logging;

use JsonSerializable;

/**
 * An exception as the scrubber writes it (LogScrubber::exception). Its own
 * type lets a second pass of the scrubber, as a stack channel makes, keep
 * it, while any other array or object in a record is still refused.
 */
final readonly class ScrubbedException implements JsonSerializable
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(public array $fields) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->fields;
    }
}
