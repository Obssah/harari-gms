<?php

namespace App\Support\Text;

use Normalizer;

/**
 * The one cleaning every text input gets before the GMS reads it (issue
 * #1048; Q298; ASVS 5.0 V1.1.1, V1.3, V2.2).
 *
 * Text the GMS cannot read safely is refused: a value that is not UTF-8 is
 * the caller's to refuse with 400 (isUtf8). Text it can read is put into one
 * canonical form, once:
 *
 * 1. NUL, the other C0 controls except tab and line breaks, DEL and the C1
 *    controls are removed. PostgreSQL refuses NUL in text; the rest reach
 *    logs, CSV exports and terminals as instructions, not letters.
 * 2. Characters that change how text is shown without being seen are
 *    removed: the bidirectional controls (a name or a reference shown
 *    backwards, "Trojan Source"), zero-width space, word joiner, the byte
 *    order mark, soft hyphen and the invisible operators (a word slipped
 *    past the deny-list, duplicate checks or search), and the tag characters
 *    U+E0000 to U+E007F (text a person cannot see and a language model can
 *    read). No language of the GMS is written right to left. Zero-width
 *    joiner and non-joiner stay: emoji and some scripts need them.
 * 3. The result is normalised to NFC, so one text has one form for
 *    comparison, search and duplicate checks. Ethiopic has no decompositions,
 *    so Ge'ez text is unchanged by it.
 */
final class CleanText
{
    /** Removed: C0 controls except tab (09), LF (0A) and CR (0D, made LF by NormalizeLineBreaks), DEL and C1. */
    public const CONTROLS = '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u';

    /** Removed: bidirectional controls and invisible format characters (see 2 above). */
    public const INVISIBLE = '/[\x{00AD}\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    public static function isUtf8(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8');
    }

    /** Cleans a UTF-8 text; the caller has checked isUtf8 first. */
    public static function clean(string $value): string
    {
        if ($value === '' || (preg_match('/[^\x20-\x7E\t\n\r]/', $value) !== 1)) {
            return $value; // printable ASCII, tab and line breaks: nothing to remove or normalise
        }

        $value = (string) preg_replace([self::CONTROLS, self::INVISIBLE], '', $value);
        $normalised = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($normalised) ? $normalised : $value;
    }
}
