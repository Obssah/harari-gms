<?php

namespace App\Support\Text;

/**
 * The English texts of the citizen site's own pages that ship with the
 * code (issues #1112, #1116), in resources/content/citizen-pages/en: one
 * file a page, the title on the first line, a blank line, then the body.
 * The site shows one where no approved version exists yet
 * (PublishedPages), and gms:pages:draft saves them as drafts for staff.
 */
final class BuiltInPages
{
    /**
     * The day the texts were last checked against their sources
     * (docs/01-research/citizen-pages-sources.md). Change it with them.
     */
    public const CHECKED_ON = '2026-12-24';

    /**
     * The title and body of a page's English file, or null when there is none.
     *
     * @return array{title: string, body: string}|null
     */
    public static function text(string $page): ?array
    {
        if (preg_match('/^[a-z_]+$/', $page) !== 1) {
            return null;
        }
        $path = resource_path('content/citizen-pages/en/'.$page.'.txt');
        if (! is_file($path)) {
            return null;
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($path)), 2);

        return ['title' => trim($lines[0]), 'body' => trim($lines[1] ?? '')];
    }
}
