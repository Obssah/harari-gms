<?php

namespace App\Actions\Config;

use App\Support\Text\BuiltInPages;

/**
 * What the citizen site and the app show for the site's own pages
 * (screens A27 and A29; issue #1116; Q301): the approved version of a
 * page, as CitizenPages chooses its language, and for a page with no
 * approved English yet the English text that ships with the code
 * (BuiltInPages). An approved version always wins, and nothing here
 * writes: staff still save and approve as before.
 *
 * `gms.built_in_pages` turns the built-in texts off, for an installation
 * that shows only what its own staff approved.
 */
final class PublishedPages
{
    public function __construct(private readonly CitizenPages $pages) {}

    /**
     * The pages there are, in the site's order.
     *
     * @return list<array{page: string, title: string, lang: string, approved_on: string, built_in: bool}>
     */
    public function list(string $locale): array
    {
        $approved = [];
        foreach ($this->pages->list($locale) as $row) {
            $approved[$row['page']] = $row + ['built_in' => false];
        }

        $list = [];
        foreach (CitizenPages::PAGES as $page) {
            if (isset($approved[$page])) {
                $list[] = $approved[$page];

                continue;
            }
            $text = $this->builtIn($page);
            if ($text !== null) {
                $list[] = ['page' => $page, 'title' => $text['title'], 'lang' => 'en', 'approved_on' => BuiltInPages::CHECKED_ON, 'built_in' => true];
            }
        }

        return $list;
    }

    /**
     * One page, or null when it is unknown or has neither an approved
     * English nor a built-in text.
     *
     * @return array{page: string, title: string, body: string, lang: string, approved_on: string, built_in: bool}|null
     */
    public function show(string $page, string $locale): ?array
    {
        $found = $this->pages->show($page, $locale);
        if ($found !== null) {
            return $found + ['built_in' => false];
        }

        $text = in_array($page, CitizenPages::PAGES, true) ? $this->builtIn($page) : null;

        return $text === null ? null : [
            'page' => $page,
            'title' => $text['title'],
            'body' => $text['body'],
            'lang' => 'en',
            'approved_on' => BuiltInPages::CHECKED_ON,
            'built_in' => true,
        ];
    }

    /**
     * @return array{title: string, body: string}|null
     */
    private function builtIn(string $page): ?array
    {
        return config('gms.built_in_pages') === true ? BuiltInPages::text($page) : null;
    }
}
