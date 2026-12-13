<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Config\CitizenPages;
use App\Support\Letters\LetterComposer;
use Illuminate\Http\Response;

/**
 * The site's own pages (screens A27 and A29; issue #854; Q242): the list
 * at /{locale}/rights and each page at /{locale}/pages/{page}. A page is
 * shown in the page's language where an approved translation of the
 * current English exists, else in English with its own language (Q131).
 * The body is plain text; a blank line starts a new paragraph. A page
 * with no approved English yet is a 404 that lists the pages there are.
 */
final class RightsPages
{
    public function index(CitizenPages $pages): Response
    {
        return response()->view('citizen.rights', ['pages' => $pages->list(app()->getLocale())]);
    }

    public function show(string $page, CitizenPages $pages, LetterComposer $composer): Response
    {
        $locale = app()->getLocale();
        $found = $pages->show($page, $locale);
        $list = $pages->list($locale);

        if ($found === null) {
            return response()->view('citizen.page', ['page' => null, 'pages' => $list], 404);
        }

        $paragraphs = array_values(array_filter(
            array_map(trim(...), preg_split('/\n\s*\n/', $found['body']) ?: []),
            fn (string $paragraph): bool => $paragraph !== '',
        ));

        return response()->view('citizen.page', [
            'page' => $found + [
                'paragraphs' => $paragraphs,
                'approved' => $composer->day($found['approved_on'], $locale),
            ],
            'pages' => array_values(array_filter($list, fn (array $other): bool => $other['page'] !== $page)),
        ]);
    }
}
