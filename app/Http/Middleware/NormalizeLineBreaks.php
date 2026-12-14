<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Every line break in a text field becomes LF (issue #916).
 *
 * A browser counts a line break in a text box as one character against the
 * box's maxlength, then sends it as CR LF (HTML Standard, the textarea
 * element). Checked as sent, a text that fitted the box could be refused as
 * too long. With LF only, the server counts as the browser did, and one kind
 * of line break is stored.
 */
final class NormalizeLineBreaks extends TransformsRequest
{
    /** Fields taken exactly as typed, as trimStrings takes the PIN. */
    public const EXCEPT = ['pin', 'password', 'password_confirmation', 'current_password'];

    /**
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function transform($key, $value)
    {
        if (! is_string($value) || in_array($key, self::EXCEPT, true)) {
            return $value;
        }

        return str_replace(["\r\n", "\r"], "\n", $value);
    }
}
