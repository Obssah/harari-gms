<?php

namespace App\Domain\Sms;

/**
 * The keywords of the short code (ADR-0036 point 3; Q280): the first word
 * of a message, in Latin letters, without regard to case or spaces. Each
 * language's aliases come with the D08 reply templates later.
 */
enum SmsKeyword: string
{
    case Gms = 'GMS';
    case Status = 'STATUS';
    case Call = 'CALL';
    case Help = 'HELP';
    case Stop = 'STOP';

    /**
     * The keyword a message starts with, or null for any other text.
     */
    public static function of(#[\SensitiveParameter] string $text): ?self
    {
        $words = preg_split('/\s+/u', trim($text), 2, PREG_SPLIT_NO_EMPTY);
        $first = is_array($words) && $words !== [] ? $words[0] : '';

        return self::tryFrom(strtoupper($first));
    }
}
