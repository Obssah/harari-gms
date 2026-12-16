<?php

namespace App\Domain\Messaging;

/** What the template linter refuses (notifications.md §5.2; issue #186). */
enum TemplateProblem: string
{
    /** A variable outside the template's allow-list (rule 1). */
    case UnknownVariable = 'unknown_variable';

    /** Longer than one segment with the longest variable values (rule 2). */
    case TooLong = 'too_long';

    /** A Latin text with a character outside GSM-7, so the whole message turns UCS-2 (rule 2). */
    case NotGsm = 'not_gsm';

    /** A word of the deny-list (rule 3). */
    case DeniedWord = 'denied_word';

    /** Not the same placeholders as the English source (rule 4). */
    case PlaceholdersDiffer = 'placeholders_differ';

    /** A keyword alias that is not one word of 2 to 20 letters (part d2; Q295). */
    case BadAlias = 'bad_alias';

    /** A keyword alias that is a Latin keyword, or another keyword's alias in some language (part d2; Q295). */
    case AliasTaken = 'alias_taken';

    /** A web address of its own, where only :site may give one (rule 5; issue #1052; Q299). */
    case WebAddress = 'web_address';
}
