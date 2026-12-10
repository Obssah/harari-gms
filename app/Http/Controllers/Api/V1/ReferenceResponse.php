<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

/**
 * Reference data is the same for everyone who asks in one language, and
 * changes rarely: the app and any cache in between may keep it for five
 * minutes, one copy per language.
 */
final class ReferenceResponse
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data): JsonResponse
    {
        return response()->json($data)
            ->setPublic()
            ->setMaxAge(300)
            ->setVary(['Accept-Language'], false);
    }
}
