<?php

namespace App\Support\Logging;

use App\Domain\Intake\ReceiptCode;
use App\Support\Health\RecentErrors;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * The application log's scrubber (ADR-0015; threat model TM-1.1 and §9).
 *
 * The log may hold errors, warnings, request ids and job ids, never a
 * citizen's address, user agent, receipt, PIN, code, name, phone number,
 * email address or case text. Context and extra fields are an allow-list:
 * a field not on it is replaced by "[scrubbed]", whatever it holds, and
 * an array or object is never written. What is left, and the message,
 * have anything shaped like an address, a phone number, an email address,
 * a receipt or a long number or token masked.
 *
 * An exception is written as its class, a cleaned message, where it was
 * thrown and the file and line of each frame, without the arguments PHP
 * would otherwise print in a stack trace. A database error is written
 * with its SQL and placeholders, without the values bound to them, and
 * with the first line of the server's message only, as PostgreSQL's
 * DETAIL line repeats the values of a key.
 */
final class LogScrubber
{
    public const SCRUBBED = '[scrubbed]';

    /** Fields that may be written as they are, after masking. */
    public const ALLOWED = ['exception', 'request_id', 'job', 'job_id', 'queue', 'attempts', 'count', 'status', 'duration_ms'];

    private const PREVIOUS_DEPTH = 3;

    private const TRACE_FRAMES = 40;

    /**
     * Masks what may identify a person in free text.
     */
    public static function text(string $text): string
    {
        $text = (string) preg_replace('/[^\s@<>()"\',;]+@[^\s@<>()"\',;]+\.[A-Za-z]{2,}/u', '[email]', $text);
        $text = RecentErrors::maskAddresses($text);
        // Ethiopian numbers as people type them: +251 9.., 251-7.., 09.., 07..
        $text = (string) preg_replace('/(?<![\w+])(?:\+?251|0)[\s\-]?[79](?:[\s\-]?\d){8}(?!\d)/', '[phone]', $text);
        // A receipt, as typed with spaces or dashes, or not: one with a
        // digit in it, or one whose check character matches.
        $text = (string) preg_replace_callback(
            '/(?<![0-9A-Za-z])[0-9A-Za-z]{4}(?:[\s\-]?[0-9A-Za-z]{4}){3}[\s\-]?[0-9A-Za-z*~$=](?![0-9A-Za-z])/',
            fn (array $m): string => preg_match('/\d/', $m[0]) === 1 || ReceiptCode::fromInput($m[0]) !== null ? '[token]' : $m[0],
            $text,
        );
        // Any other run of 16 or more letters and digits with both in it:
        // a token, a hash, an id number spelt with letters.
        $text = (string) preg_replace('/(?<![0-9A-Za-z])(?=[0-9A-Za-z]*\d)(?=[0-9A-Za-z]*[A-Za-z])[0-9A-Za-z]{16,}(?![0-9A-Za-z])/', '[token]', $text);

        // Seven or more digits, perhaps in groups split by spaces: a phone
        // number in another form, a national id number (FIN, FAN), a card or
        // account number. Dates and times keep their dashes and colons.
        return (string) preg_replace('/(?<!\d)\d(?: ?\d){6,}(?!\d)/', '[number]', $text);
    }

    /**
     * @param  array<array-key, mixed>  $fields  a record's context or extra
     * @return array<array-key, mixed>
     */
    public static function fields(array $fields): array
    {
        $clean = [];
        foreach ($fields as $key => $value) {
            $clean[$key] = match (true) {
                ! in_array($key, self::ALLOWED, true) => self::SCRUBBED,
                $value instanceof Throwable => new ScrubbedException(self::exception($value)),
                $value instanceof ScrubbedException => $value,
                is_int($value), is_float($value), is_bool($value), $value === null => $value,
                is_string($value) => self::text($value),
                default => self::SCRUBBED,
            };
        }

        return $clean;
    }

    /**
     * The message as written: a database error's message, which holds the
     * values bound to its query, is replaced with the safe form of it.
     *
     * @param  array<array-key, mixed>  $context
     */
    public static function message(string $message, array $context): string
    {
        $exception = $context['exception'] ?? null;
        if ($exception instanceof Throwable && $exception->getMessage() !== '' && str_contains($message, $exception->getMessage())) {
            $message = str_replace($exception->getMessage(), self::exceptionMessage($exception), $message);
        }

        return self::text($message);
    }

    /**
     * @return array{class: class-string, message: string, code: int|string, at: string, trace: list<string>, previous?: array<string, mixed>}
     */
    public static function exception(Throwable $e, int $depth = 0): array
    {
        $trace = [];
        foreach (array_slice($e->getTrace(), 0, self::TRACE_FRAMES) as $frame) {
            $trace[] = (isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0).' ' : '')
                .($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
        }

        $written = [
            'class' => $e::class,
            'message' => self::text(self::exceptionMessage($e)),
            'code' => $e->getCode(),
            'at' => $e->getFile().':'.$e->getLine(),
            'trace' => $trace,
        ];

        $previous = $e->getPrevious();
        if ($previous !== null && $depth < self::PREVIOUS_DEPTH) {
            $written['previous'] = self::exception($previous, $depth + 1);
        }

        return $written;
    }

    private static function exceptionMessage(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $server = $e->getPrevious()?->getMessage() ?? '';

            return self::firstLine($server).' (Connection: '.$e->getConnectionName().', SQL: '.$e->getSql().')';
        }

        if ($e instanceof PDOException) {
            return self::firstLine($e->getMessage());
        }

        return $e->getMessage();
    }

    private static function firstLine(string $text): string
    {
        return strtok($text, "\r\n") ?: '';
    }
}
