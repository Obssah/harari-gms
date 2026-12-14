<?php

namespace App\Http\Support;

use App\Domain\Intake\Submission;
use Illuminate\Http\Request;

/**
 * The words a citizen typed in a form that could not be sent because their
 * time on the site ended: a filing draft gone with the session, a receipt
 * whose time to view ran out, a form that expired (A29 "no time-outs that
 * lose data"; issue #902; Q266). They are shown once on the next page, in
 * boxes to copy, and never stored: not in the database, not in a cookie,
 * and in the session only until that page is shown.
 *
 * Only free-text fields: never a PIN, code, phone, name, contact or
 * receipt, and never a questionnaire choice's key.
 */
final class KeptWords
{
    /** The session key that holds the words until the next page is shown. */
    public const SESSION = 'citizen_kept_words';

    /** The free-text fields; "answers" holds a questionnaire's answers. */
    public const FIELDS = ['description', 'body', 'comment', 'grounds', 'summary', 'answers'];

    /** At most this many texts. */
    public const MOST = 20;

    /**
     * Each text cut to the longest any citizen form takes, a grievance's
     * description, so a text that fitted its box comes back whole (issue
     * #920; Q268).
     */
    public const LENGTH = Submission::DESCRIPTION_MAX;

    /**
     * The typed words of a post, in the form's order.
     *
     * @return list<string>
     */
    public static function texts(Request $request): array
    {
        if (! $request->isMethod('POST')) {
            return [];
        }

        $posted = $request->request->all();
        $texts = [];
        foreach (self::FIELDS as $field) {
            $value = $posted[$field] ?? null;
            foreach (is_array($value) ? $value : [$value] as $text) {
                if (! is_string($text)) {
                    continue;
                }
                $text = trim($text);
                if ($text === '' || ($field === 'answers' && preg_match('/^[a-z0-9_-]+$/i', $text) === 1)) {
                    continue;
                }
                $texts[] = mb_substr($text, 0, self::LENGTH);
            }
        }

        return array_slice($texts, 0, self::MOST);
    }

    /** Keep a post's words for the next page, which shows them once. */
    public static function flash(Request $request): void
    {
        $texts = self::texts($request);
        if ($texts !== []) {
            $request->session()->flash(self::SESSION, $texts);
        }
    }

    /** Keep the words for one more page, when this one only sends the citizen on. */
    public static function keep(Request $request): void
    {
        $texts = self::shown($request);
        if ($texts !== []) {
            $request->session()->flash(self::SESSION, $texts);
        }
    }

    /**
     * The words kept for this page, if any.
     *
     * @return list<string>
     */
    public static function shown(Request $request): array
    {
        $texts = $request->hasSession() ? $request->session()->get(self::SESSION) : null;

        return is_array($texts) ? array_values(array_filter($texts, is_string(...))) : [];
    }

    /**
     * Whether the browser says a post came from a page of this site: by
     * Sec-Fetch-Site, or, from a browser that does not send it, by Origin.
     * A page elsewhere can then not make the site show words it chose.
     */
    public static function fromThisSite(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($site !== null) {
            return $site === 'same-origin';
        }

        return $request->headers->get('Origin') === $request->getSchemeAndHttpHost();
    }
}
