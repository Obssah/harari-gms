<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Analytics\PublicStories;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/stories (operation listPublicStories; issue #331; Q126): the
 * published "You said, we did" stories of screen A28, newest first, in the
 * answer's language where a translation is approved. The same for everyone
 * who asks in one language, so caches may keep it for five minutes.
 */
final class StoryController
{
    public function __invoke(PublicStories $stories): JsonResponse
    {
        return ReferenceResponse::json(['stories' => $stories->published(app()->getLocale())]);
    }
}
