<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Config\PublishedPages;
use App\Support\Letters\LetterComposer;
use App\Support\Text\PageBlocks;
use Illuminate\Http\Response;

/**
 * The site's own pages (screens A27 and A29; issue #854; Q242): the list
 * at /{locale}/rights and each page at /{locale}/pages/{page}. A page is
 * shown in the page's language where an approved translation of the
 * current English exists, else in English with its own language (Q131).
 * The body is plain text; a blank line starts a new block, and a block
 * may be a heading or a list (PageBlocks; issue #1112). A page with no
 * approved English yet shows the English text that ships with the code
 * (PublishedPages; issue #1116); with neither, it is a 404 that lists
 * the pages there are.
 */
final class RightsPages
{
    public function index(PublishedPages $pages): Response
    {
        return response()->view('citizen.rights', ['pages' => $pages->list(app()->getLocale())]);
    }

    public function show(string $page, PublishedPages $pages, LetterComposer $composer): Response
    {
        $locale = app()->getLocale();
        $found = $pages->show($page, $locale);
        $list = $pages->list($locale);

        if ($found === null) {
            return response()->view('citizen.page', ['page' => null, 'pages' => $list], 404);
        }

        return response()->view('citizen.page', [
            'page' => $found + [
                'blocks' => PageBlocks::parse($found['body']),
                'approved' => $composer->day($found['approved_on'], $locale),
            ],
            'pages' => array_values(array_filter($list, fn (array $other): bool => $other['page'] !== $page)),
        ]);
    }
}
