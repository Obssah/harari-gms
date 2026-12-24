<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Config\PublishedPages;
use Illuminate\Http\JsonResponse;

/**
 * The citizen site's own pages of screens A27 and A29 (issue #342; Q131):
 * GET /api/v1/pages (listCitizenPages) and GET /api/v1/pages/{page}
 * (getCitizenPage). Each page comes in the answer's language where an
 * approved translation of the current English exists, else in English,
 * with its own language. A page with no approved English yet comes as
 * the English text that ships with the code, marked `built_in` (issue
 * #1116). The same for everyone who asks in one language, so caches may
 * keep it for five minutes.
 */
final class PageController
{
    public function index(PublishedPages $pages): JsonResponse
    {
        return ReferenceResponse::json(['pages' => $pages->list(app()->getLocale())]);
    }

    public function show(PublishedPages $pages, string $page): JsonResponse
    {
        $found = $pages->show($page, app()->getLocale());
        if ($found === null) {
            return NoStore::json(['message' => __('api.pages.not_found')], 404);
        }

        return ReferenceResponse::json($found);
    }
}
